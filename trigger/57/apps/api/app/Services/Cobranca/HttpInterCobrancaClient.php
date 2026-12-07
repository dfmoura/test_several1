<?php

namespace App\Services\Cobranca;

use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * HTTP OAuth + mTLS — API Cobrança Bolepix Inter.
 * Contrato alinhado ao FLEXOERP (trigger/43) · developers.inter.co/references/cobranca-bolepix
 *
 * Credenciais: cofre (BL-043) com fallback .env (INTER_*). Driver fake permanece o lab padrão.
 */
final class HttpInterCobrancaClient implements InterCobrancaClient
{
    public function __construct(
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    public function emitirBolepix(array $input): array
    {
        $this->assertConfigured();

        $valor = round((float) ($input['valor'] ?? 0), 2);
        // Inter BolePix: valores muito baixos → HTTP 400 "Dados inválidos" (padrão 43).
        if ($valor < 2.50) {
            throw ValidationException::withMessages([
                'cobranca' => 'Valor mínimo do Inter Bolepix é R$ 2,50 (atual R$ '.number_format($valor, 2, ',', '.').').',
            ]);
        }

        $doc = preg_replace('/\D/', '', (string) ($input['pagador']['cpf_cnpj'] ?? '')) ?? '';
        $body = [
            'seuNumero' => mb_substr((string) ($input['seu_numero'] ?? 'LITERP'), 0, 15),
            'valorNominal' => $valor,
            'dataVencimento' => (string) ($input['vencimento'] ?? now()->toDateString()),
            'numDiasAgenda' => 0,
            'pagador' => [
                'cpfCnpj' => $doc,
                'nome' => mb_substr((string) ($input['pagador']['nome'] ?? 'Cliente'), 0, 100),
                'email' => $input['pagador']['email'] ?? null,
                'tipoPessoa' => strlen($doc) > 11 ? 'JURIDICA' : 'FISICA',
            ],
            'mensagem' => [
                'linha1' => mb_substr((string) ($input['mensagem'] ?? 'LITERP'), 0, 78),
            ],
            'formasRecebimento' => ['BOLETO', 'PIX'],
        ];

        // Idempotency estável por venda+valor+vencimento (retry não duplica Bolepix).
        $idemSeed = 'literp-bolepix|'
            .$body['seuNumero'].'|'
            .number_format($valor, 2, '.', '').'|'
            .$body['dataVencimento'].'|'
            .$doc;
        $idem = substr(hash('sha256', $idemSeed), 0, 48);
        $json = $this->withMtls(function (PendingRequest $http) use ($body, $idem) {
            $token = $this->oauthToken($http);
            $req = $this->authed($http, $token)
                ->withHeaders([
                    'x-idempotency-key' => $idem,
                    'Content-Type' => 'application/json',
                ]);

            $response = $req->post($this->baseUrl().'/cobranca/v3/cobrancas', $body);
            if (! $response->successful()) {
                $detail = $this->resumoErro($response->json(), $response->body());
                Log::warning('inter.cobranca.emitir.falha', [
                    'status' => $response->status(),
                    'detail' => $detail,
                    'seuNumero' => $body['seuNumero'],
                ]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Inter recusou Bolepix (HTTP '.$response->status()
                        .($detail !== '' ? ': '.$detail : '').').',
                ]);
            }

            return $response->json() ?? [];
        });

        $codigo = (string) ($json['codigoSolicitacao'] ?? $json['codigo_solicitacao'] ?? '');
        if ($codigo === '') {
            throw ValidationException::withMessages([
                'cobranca' => 'Inter não devolveu codigoSolicitacao.',
            ]);
        }

        $detalhe = $this->consultar($codigo);
        $raw = $detalhe['raw'];
        $pix = $this->extrairPixCopia($raw);
        $linha = $this->extrairLinhaDigitavel($raw);
        $qr = $this->extrairPixQr($raw);

        if ($pix === '' && $raw === []) {
            usleep(400000);
            $detalhe = $this->consultar($codigo);
            $raw = $detalhe['raw'];
            $pix = $this->extrairPixCopia($raw);
            $linha = $this->extrairLinhaDigitavel($raw);
            $qr = $this->extrairPixQr($raw);
        }

        return [
            'codigo_solicitacao' => $codigo,
            'txid' => (string) (data_get($raw, 'pix.txid') ?? $codigo),
            'pix_copia_cola' => $pix,
            'linha_digitavel' => $linha,
            'qr_url' => $qr !== '' ? $qr : null,
            'status' => (string) ($detalhe['status'] ?? 'A_RECEBER'),
            'raw' => array_merge(is_array($json) ? $json : [], ['consulta' => $raw]),
        ];
    }

    public function consultar(string $codigoSolicitacao): array
    {
        $this->assertConfigured();

        $json = $this->withMtls(function (PendingRequest $http) use ($codigoSolicitacao) {
            $token = $this->oauthToken($http);
            $response = $this->authed($http, $token)
                ->get($this->baseUrl().'/cobranca/v3/cobrancas/'.$codigoSolicitacao);

            if (! $response->successful()) {
                Log::warning('inter.cobranca.consultar.falha', [
                    'status' => $response->status(),
                    'ref' => $codigoSolicitacao,
                ]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Falha Inter ao consultar cobrança (HTTP '.$response->status().').',
                ]);
            }

            return $response->json() ?? [];
        });

        $status = strtoupper(trim((string) (
            data_get($json, 'cobranca.situacao')
            ?? data_get($json, 'situacao')
            ?? data_get($json, 'status')
            ?? ''
        )));
        $pago = in_array($status, ['RECEBIDO', 'PAGO', 'MARCADO_RECEBIDO', 'RECEBIDO_PIX'], true);

        return [
            'status' => $status !== '' ? $status : 'DESCONHECIDO',
            'pago' => $pago,
            'raw' => is_array($json) ? $json : [],
        ];
    }

    public function simularPagamento(string $codigoSolicitacao): array
    {
        throw ValidationException::withMessages([
            'cobranca' => 'Simular pagamento só com INTER_COBRANCA_DRIVER=fake. No sandbox use pagamento real ou webhook.',
        ]);
    }

    /**
     * @template T
     * @param  callable(PendingRequest): T  $fn
     * @return T
     */
    private function withMtls(callable $fn): mixed
    {
        $tls = $this->integracoes->materializarInterTls();
        $cert = $tls['cert'];
        $key = $tls['key'];
        if ($cert === '' || $key === '' || ! is_readable($cert) || ! is_readable($key)) {
            throw ValidationException::withMessages([
                'cobranca' => 'Certificado Inter ausente. Cadastre em Integrações ou INTER_CERT_PATH/KEY_PATH no .env.',
            ]);
        }

        try {
            $http = Http::withOptions([
                'verify' => true,
                'cert' => $cert,
                'ssl_key' => $key,
            ])->timeout((float) config('literp.cobranca.timeout_sec', 30));

            return $fn($http);
        } finally {
            foreach ($tls['cleanup'] as $path) {
                if (is_string($path) && $path !== '' && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private function oauthToken(PendingRequest $http): string
    {
        $clientId = $this->integracoes->clientIdCobranca();
        $cacheKey = 'literp:inter:oauth:'.hash('sha256', $clientId);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $http
            ->asForm()
            ->post($this->tokenUrl(), [
                'client_id' => $clientId,
                'client_secret' => $this->integracoes->clientSecretCobranca(),
                'grant_type' => 'client_credentials',
                'scope' => 'boleto-cobranca.read boleto-cobranca.write',
            ]);

        if (! $response->successful()) {
            Log::warning('inter.cobranca.oauth.falha', ['status' => $response->status()]);
            throw ValidationException::withMessages([
                'cobranca' => 'Falha OAuth Inter (HTTP '.$response->status().').',
            ]);
        }

        $token = (string) ($response->json('access_token') ?? '');
        if ($token === '') {
            throw ValidationException::withMessages([
                'cobranca' => 'Inter não devolveu access_token.',
            ]);
        }

        $expires = max(60, (int) ($response->json('expires_in') ?? 3600) - 60);
        Cache::put($cacheKey, $token, $expires);

        return $token;
    }

    private function authed(PendingRequest $http, string $token): PendingRequest
    {
        $req = $http->withToken($token)->acceptJson();
        $conta = preg_replace('/\D+/', '', $this->integracoes->contaCorrenteCobranca()) ?? '';
        if ($conta !== '') {
            $req = $req->withHeaders(['x-conta-corrente' => $conta]);
        }

        return $req;
    }

    private function baseUrl(): string
    {
        return rtrim($this->integracoes->baseUrlInter(), '/');
    }

    private function tokenUrl(): string
    {
        return $this->integracoes->tokenUrlInter();
    }

    private function assertConfigured(): void
    {
        if ($this->integracoes->clientIdCobranca() === ''
            || $this->integracoes->clientSecretCobranca() === '') {
            throw ValidationException::withMessages([
                'cobranca' => 'Credenciais Inter ausentes. Cadastre em Integrações ou use INTER_COBRANCA_DRIVER=fake.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function extrairPixCopia(array $detail): string
    {
        $v = data_get($detail, 'pix.pixCopiaECola')
            ?? data_get($detail, 'pixCopiaECola')
            ?? data_get($detail, 'pix.emv')
            ?? data_get($detail, 'cobranca.pix.pixCopiaECola');

        return is_string($v) ? trim($v) : '';
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function extrairLinhaDigitavel(array $detail): string
    {
        $v = data_get($detail, 'boleto.linhaDigitavel')
            ?? data_get($detail, 'linhaDigitavel')
            ?? data_get($detail, 'cobranca.boleto.linhaDigitavel');

        return is_string($v) ? trim($v) : '';
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function extrairPixQr(array $detail): string
    {
        $v = data_get($detail, 'pix.qrCode')
            ?? data_get($detail, 'pix.imagemQrcode')
            ?? data_get($detail, 'qrCode');

        return is_string($v) ? trim($v) : '';
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function resumoErro(?array $json, string $rawBody): string
    {
        if (is_array($json)) {
            $violacoes = $json['violacoes'] ?? $json['violations'] ?? null;
            if (is_array($violacoes) && $violacoes !== []) {
                $partes = [];
                foreach (array_slice($violacoes, 0, 3) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $razao = trim((string) ($item['razao'] ?? $item['mensagem'] ?? ''));
                    $prop = trim((string) ($item['propriedade'] ?? ''));
                    if ($razao !== '' && $prop !== '') {
                        $partes[] = $prop.': '.$razao;
                    } elseif ($razao !== '') {
                        $partes[] = $razao;
                    }
                }
                if ($partes !== []) {
                    return mb_substr(implode(' · ', $partes), 0, 280);
                }
            }
            foreach (['detail', 'message', 'mensagem', 'title'] as $key) {
                $v = $json[$key] ?? null;
                if (is_string($v) && trim($v) !== '') {
                    return mb_substr(trim($v), 0, 240);
                }
            }
        }

        $raw = trim($rawBody);

        return $raw !== '' ? mb_substr($raw, 0, 240) : '';
    }
}
