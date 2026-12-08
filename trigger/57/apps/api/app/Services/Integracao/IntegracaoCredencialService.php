<?php

namespace App\Services\Integracao;

use App\Models\IntegracaoCredencial;
use App\Models\User;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cofre de integrações (BL-043) — padrão A1: cifra em repouso, API só metadados.
 */
final class IntegracaoCredencialService
{
    public const DRIVERS = ['fake', 'sandbox', 'production'];

    /**
     * @return array{superfrete: array<string, mixed>, cobranca: array<string, mixed>}
     */
    public function statusPublico(): array
    {
        return [
            'superfrete' => $this->metadadosSuperfrete(),
            'cobranca' => $this->metadadosCobranca(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function metadadosSuperfrete(): array
    {
        $row = $this->find(IntegracaoCredencial::PROVEDOR_SUPERFRETE);
        $payload = $this->decryptPayload($row);
        $envToken = trim((string) config('literp.frete.token', ''));
        $driver = $this->normalizeDriver(
            $row?->driver,
            (string) config('literp.frete.driver', 'sandbox'),
            'sandbox'
        );
        $tokenAtivo = $this->tokenSuperfreteParaDriver($payload, $driver) ?: $envToken;

        return [
            'provedor' => IntegracaoCredencial::PROVEDOR_SUPERFRETE,
            'driver' => $driver,
            'implantado' => (bool) ($row?->implantado ?? false),
            'fonte' => $this->tokenSuperfreteParaDriver($payload, $driver) !== '' ? 'cofre' : ($envToken !== '' ? 'env' : 'nenhuma'),
            'configurado' => $driver === 'fake' || $tokenAtivo !== '',
            'has_token_sandbox' => $this->filled($payload['token_sandbox'] ?? null) || ($driver === 'sandbox' && $envToken !== ''),
            'has_token_production' => $this->filled($payload['token_production'] ?? null) || ($driver === 'production' && $envToken !== ''),
            'token_sandbox_hint' => $this->hint($payload['token_sandbox'] ?? null),
            'token_production_hint' => $this->hint($payload['token_production'] ?? null),
            'base_url' => $this->baseUrlSuperfrete($driver),
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function metadadosCobranca(): array
    {
        $row = $this->find(IntegracaoCredencial::PROVEDOR_INTER);
        $payload = $this->decryptPayload($row);
        $driver = $this->normalizeDriver(
            $row?->driver,
            (string) config('literp.cobranca.driver', 'fake'),
            'fake'
        );

        $clientId = $this->prefer(
            $payload['client_id'] ?? null,
            (string) config('literp.cobranca.client_id', '')
        );
        $clientSecret = $this->prefer(
            $payload['client_secret'] ?? null,
            (string) config('literp.cobranca.client_secret', '')
        );
        $hasCert = $this->filled($payload['cert_pem'] ?? null)
            || $this->pathReadable((string) config('literp.cobranca.cert_path', ''));
        $hasKey = $this->filled($payload['key_pem'] ?? null)
            || $this->pathReadable((string) config('literp.cobranca.key_path', ''));

        $configurado = $driver === 'fake' || (
            $clientId !== '' && $clientSecret !== '' && $hasCert && $hasKey
        );

        $fonte = 'nenhuma';
        if ($this->filled($payload['client_id'] ?? null) || $this->filled($payload['client_secret'] ?? null)
            || $this->filled($payload['cert_pem'] ?? null) || $this->filled($payload['key_pem'] ?? null)) {
            $fonte = 'cofre';
        } elseif (trim((string) config('literp.cobranca.client_id', '')) !== ''
            || $this->pathReadable((string) config('literp.cobranca.cert_path', ''))) {
            $fonte = 'env';
        }

        // ADR-021: metadado operacional — Inter vendas ≠ Inter mensalidade TRIGGER.
        $donoId = trim((string) (app(LicencaInterIntegracaoService::class)->plainClientId() ?? ''));
        $separado = $clientId === '' || $donoId === '' || ! hash_equals($donoId, $clientId);

        return [
            'provedor' => IntegracaoCredencial::PROVEDOR_INTER,
            'driver' => $driver,
            'implantado' => (bool) ($row?->implantado ?? false),
            'fonte' => $fonte,
            'configurado' => $configurado,
            'separado_da_plataforma' => $separado,
            'has_client_id' => $clientId !== '',
            'has_client_secret' => $clientSecret !== '',
            'has_conta_corrente' => $this->prefer(
                $payload['conta_corrente'] ?? null,
                (string) config('literp.cobranca.conta_corrente', '')
            ) !== '',
            'has_cert' => $hasCert,
            'has_key' => $hasKey,
            'client_id_hint' => $clientId !== '' ? $this->hint($clientId) : null,
            'conta_corrente_hint' => $this->hintConta($this->prefer(
                $payload['conta_corrente'] ?? null,
                (string) config('literp.cobranca.conta_corrente', '')
            )),
            'base_url' => $this->baseUrlInter($driver),
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function salvarSuperfrete(array $input, User $user): array
    {
        $driver = $this->normalizeDriver(
            $input['driver'] ?? null,
            (string) config('literp.frete.driver', 'sandbox'),
            'sandbox'
        );
        if (! in_array($driver, self::DRIVERS, true)) {
            throw ValidationException::withMessages(['driver' => 'Driver inválido.']);
        }

        return DB::transaction(function () use ($input, $user, $driver) {
            $row = IntegracaoCredencial::query()
                ->where('provedor', IntegracaoCredencial::PROVEDOR_SUPERFRETE)
                ->lockForUpdate()
                ->first();

            $payload = $this->decryptPayload($row);
            $payload = $this->mergeSecret($payload, 'token_sandbox', $input['token_sandbox'] ?? null);
            $payload = $this->mergeSecret($payload, 'token_production', $input['token_production'] ?? null);

            if ($driver !== 'fake') {
                $token = $this->tokenSuperfreteParaDriver($payload, $driver);
                $envFallback = trim((string) config('literp.frete.token', ''));
                if ($token === '' && $envFallback === '') {
                    throw ValidationException::withMessages([
                        'token_'.$driver => 'Informe o token '.$driver.' (ou mantenha SUPERFRETE_TOKEN no .env).',
                    ]);
                }
            }

            $meta = [
                'has_token_sandbox' => $this->filled($payload['token_sandbox'] ?? null),
                'has_token_production' => $this->filled($payload['token_production'] ?? null),
            ];

            $data = [
                'driver' => $driver,
                'implantado' => array_key_exists('implantado', $input)
                    ? (bool) $input['implantado']
                    : (bool) ($row?->implantado ?? false),
                'payload_cipher' => $this->encryptPayload($payload),
                'meta' => $meta,
                'updated_by' => $user->id,
            ];

            if ($row) {
                $row->fill($data)->save();
            } else {
                IntegracaoCredencial::query()->create([
                    'provedor' => IntegracaoCredencial::PROVEDOR_SUPERFRETE,
                    ...$data,
                ]);
            }

            return $this->metadadosSuperfrete();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function salvarCobranca(array $input, User $user): array
    {
        $driver = $this->normalizeDriver(
            $input['driver'] ?? null,
            (string) config('literp.cobranca.driver', 'fake'),
            'fake'
        );
        if (! in_array($driver, self::DRIVERS, true)) {
            throw ValidationException::withMessages(['driver' => 'Driver inválido.']);
        }

        return DB::transaction(function () use ($input, $user, $driver) {
            $row = IntegracaoCredencial::query()
                ->where('provedor', IntegracaoCredencial::PROVEDOR_INTER)
                ->lockForUpdate()
                ->first();

            $payload = $this->decryptPayload($row);
            $payload = $this->mergeSecret($payload, 'client_id', $input['client_id'] ?? null);
            $payload = $this->mergeSecret($payload, 'client_secret', $input['client_secret'] ?? null);
            $payload = $this->mergeSecret($payload, 'conta_corrente', $input['conta_corrente'] ?? null);
            $payload = $this->mergeSecret($payload, 'cert_pem', $input['cert_pem'] ?? null);
            $payload = $this->mergeSecret($payload, 'key_pem', $input['key_pem'] ?? null);

            if ($driver !== 'fake') {
                $id = $this->prefer($payload['client_id'] ?? null, (string) config('literp.cobranca.client_id', ''));
                $secret = $this->prefer($payload['client_secret'] ?? null, (string) config('literp.cobranca.client_secret', ''));
                $hasCert = $this->filled($payload['cert_pem'] ?? null)
                    || $this->pathReadable((string) config('literp.cobranca.cert_path', ''));
                $hasKey = $this->filled($payload['key_pem'] ?? null)
                    || $this->pathReadable((string) config('literp.cobranca.key_path', ''));
                if ($id === '' || $secret === '') {
                    throw ValidationException::withMessages([
                        'client_id' => 'Client ID e Secret são obrigatórios fora do lab (fake).',
                    ]);
                }
                if (! $hasCert || ! $hasKey) {
                    throw ValidationException::withMessages([
                        'cert_pem' => 'Certificado e chave PEM (ou INTER_CERT_PATH/KEY_PATH) são obrigatórios no sandbox/produção.',
                    ]);
                }
                // ADR-021: Inter de vendas (empresa) ≠ Inter da mensalidade TRIGGER.
                $donoId = trim((string) (app(LicencaInterIntegracaoService::class)->plainClientId() ?? ''));
                if ($donoId !== '' && hash_equals($donoId, $id)) {
                    throw ValidationException::withMessages([
                        'client_id' => 'Este Client ID é o Inter da plataforma (mensalidade). '
                            .'Use o Inter da empresa em Integrações — trilhos separados (ADR-021).',
                    ]);
                }
            }

            $meta = [
                'has_client_id' => $this->filled($payload['client_id'] ?? null),
                'has_client_secret' => $this->filled($payload['client_secret'] ?? null),
                'has_cert' => $this->filled($payload['cert_pem'] ?? null),
                'has_key' => $this->filled($payload['key_pem'] ?? null),
            ];

            $data = [
                'driver' => $driver,
                'implantado' => array_key_exists('implantado', $input)
                    ? (bool) $input['implantado']
                    : (bool) ($row?->implantado ?? false),
                'payload_cipher' => $this->encryptPayload($payload),
                'meta' => $meta,
                'updated_by' => $user->id,
            ];

            if ($row) {
                $row->fill($data)->save();
            } else {
                IntegracaoCredencial::query()->create([
                    'provedor' => IntegracaoCredencial::PROVEDOR_INTER,
                    ...$data,
                ]);
            }

            return $this->metadadosCobranca();
        });
    }

    /**
     * @return array<string, string>
     */
    public function payloadSuperfrete(): array
    {
        return $this->decryptPayload($this->find(IntegracaoCredencial::PROVEDOR_SUPERFRETE));
    }

    /**
     * @return array<string, string>
     */
    public function payloadCobranca(): array
    {
        return $this->decryptPayload($this->find(IntegracaoCredencial::PROVEDOR_INTER));
    }

    public function driverSuperfrete(): string
    {
        $row = $this->find(IntegracaoCredencial::PROVEDOR_SUPERFRETE);

        return $this->normalizeDriver(
            $row?->driver,
            (string) config('literp.frete.driver', 'sandbox'),
            'sandbox'
        );
    }

    public function driverCobranca(): string
    {
        $row = $this->find(IntegracaoCredencial::PROVEDOR_INTER);

        return $this->normalizeDriver(
            $row?->driver,
            (string) config('literp.cobranca.driver', 'fake'),
            'fake'
        );
    }

    public function tokenSuperfrete(): string
    {
        $driver = $this->driverSuperfrete();
        $fromVault = $this->tokenSuperfreteParaDriver($this->payloadSuperfrete(), $driver);
        if ($fromVault !== '') {
            return $fromVault;
        }

        return trim((string) config('literp.frete.token', ''));
    }

    public function clientIdCobranca(): string
    {
        return $this->prefer(
            $this->payloadCobranca()['client_id'] ?? null,
            (string) config('literp.cobranca.client_id', '')
        );
    }

    public function clientSecretCobranca(): string
    {
        return $this->prefer(
            $this->payloadCobranca()['client_secret'] ?? null,
            (string) config('literp.cobranca.client_secret', '')
        );
    }

    public function contaCorrenteCobranca(): string
    {
        return $this->prefer(
            $this->payloadCobranca()['conta_corrente'] ?? null,
            (string) config('literp.cobranca.conta_corrente', '')
        );
    }

    /**
     * Materializa cert/key do cofre (ou devolve paths do .env).
     *
     * @return array{cert: string, key: string, cleanup: list<string>}
     */
    public function materializarInterTls(): array
    {
        $payload = $this->payloadCobranca();
        $certPem = trim((string) ($payload['cert_pem'] ?? ''));
        $keyPem = trim((string) ($payload['key_pem'] ?? ''));

        if ($certPem !== '' && $keyPem !== '') {
            $cert = tempnam(sys_get_temp_dir(), 'literp_inter_cert_');
            $key = tempnam(sys_get_temp_dir(), 'literp_inter_key_');
            if ($cert === false || $key === false) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Não foi possível materializar o certificado Inter.',
                ]);
            }
            file_put_contents($cert, $certPem);
            file_put_contents($key, $keyPem);
            @chmod($cert, 0600);
            @chmod($key, 0600);

            return ['cert' => $cert, 'key' => $key, 'cleanup' => [$cert, $key]];
        }

        $cert = (string) config('literp.cobranca.cert_path', '');
        $key = (string) config('literp.cobranca.key_path', '');

        return ['cert' => $cert, 'key' => $key, 'cleanup' => []];
    }

    public function baseUrlSuperfrete(?string $driver = null): string
    {
        $driver ??= $this->driverSuperfrete();
        $configured = trim((string) config('literp.frete.base_url', ''));
        // Se o .env fixou a URL, respeita — mas se o driver do cofre divergir do env default, recalcula.
        $envDriver = strtolower((string) config('literp.frete.driver', 'sandbox'));
        if ($configured !== '' && $driver === $envDriver) {
            return rtrim($configured, '/');
        }

        return $driver === 'production'
            ? 'https://api.superfrete.com'
            : 'https://sandbox.superfrete.com';
    }

    public function baseUrlInter(?string $driver = null): string
    {
        $driver ??= $this->driverCobranca();
        $configured = trim((string) config('literp.cobranca.base_url', ''));
        $envDriver = strtolower((string) config('literp.cobranca.driver', 'fake'));
        if ($configured !== '' && $driver === $envDriver) {
            return rtrim($configured, '/');
        }

        return $driver === 'production'
            ? 'https://cdpj.partners.bancointer.com.br'
            : 'https://cdpj-sandbox.partners.bancointer.com.br';
    }

    public function tokenUrlInter(?string $driver = null): string
    {
        $driver ??= $this->driverCobranca();
        $configured = trim((string) config('literp.cobranca.token_url', ''));
        $envDriver = strtolower((string) config('literp.cobranca.driver', 'fake'));
        if ($configured !== '' && $driver === $envDriver) {
            return $configured;
        }

        return $this->baseUrlInter($driver).'/oauth/v2/token';
    }

    private function find(string $provedor): ?IntegracaoCredencial
    {
        return IntegracaoCredencial::query()->where('provedor', $provedor)->first();
    }

    /**
     * @return array<string, string>
     */
    private function decryptPayload(?IntegracaoCredencial $row): array
    {
        if (! $row || ! $row->payload_cipher) {
            return [];
        }
        try {
            $json = Crypt::decryptString($row->payload_cipher);
            $data = json_decode($json, true);

            return is_array($data) ? array_map(static fn ($v) => is_string($v) ? $v : '', $data) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function encryptPayload(array $payload): ?string
    {
        $clean = [];
        foreach ($payload as $k => $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                $clean[$k] = $v;
            }
        }
        if ($clean === []) {
            return null;
        }

        return Crypt::encryptString(json_encode($clean, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, string>  $payload
     * @return array<string, string>
     */
    private function mergeSecret(array $payload, string $key, mixed $incoming): array
    {
        if ($incoming === null) {
            return $payload;
        }
        if (! is_string($incoming)) {
            return $payload;
        }
        // Write-only: string vazia = manter.
        if (trim($incoming) === '') {
            return $payload;
        }
        $payload[$key] = trim($incoming);

        return $payload;
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function tokenSuperfreteParaDriver(array $payload, string $driver): string
    {
        if ($driver === 'production') {
            return trim((string) ($payload['token_production'] ?? ''));
        }
        if ($driver === 'sandbox') {
            return trim((string) ($payload['token_sandbox'] ?? ''));
        }

        return '';
    }

    private function normalizeDriver(?string $fromRow, string $fromEnv, string $default): string
    {
        $v = strtolower(trim((string) ($fromRow ?: $fromEnv ?: $default)));

        return in_array($v, self::DRIVERS, true) ? $v : $default;
    }

    private function prefer(?string $vault, string $env): string
    {
        $vault = trim((string) $vault);

        return $vault !== '' ? $vault : trim($env);
    }

    private function filled(mixed $v): bool
    {
        return is_string($v) && trim($v) !== '';
    }

    private function hint(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $len = mb_strlen($value);
        if ($len <= 4) {
            return '••••';
        }

        return '…'.mb_substr($value, -4);
    }

    private function hintConta(string $conta): ?string
    {
        $digits = preg_replace('/\D+/', '', $conta) ?? '';
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) <= 4) {
            return '••••';
        }

        return '…'.substr($digits, -4);
    }

    private function pathReadable(string $path): bool
    {
        return $path !== '' && is_readable($path);
    }
}
