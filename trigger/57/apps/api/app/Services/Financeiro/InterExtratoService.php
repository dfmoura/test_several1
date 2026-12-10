<?php

namespace App\Services\Financeiro;

use App\Services\Integracao\IntegracaoCredencialService;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Extrato da conta Inter da empresa (vendas). Não usa o Inter da mensalidade.
 */
final class InterExtratoService
{
    public function __construct(
        private readonly IntegracaoCredencialService $integracoes,
        private readonly LicencaInterIntegracaoService $licencaInter,
    ) {}

    /**
     * @return list<array{data: string, valor: string, fitid: string, descricao: string}>
     */
    public function consultar(string $de, string $ate): array
    {
        $this->assertSeparacao();
        if ($this->integracoes->clientIdCobranca() === '' || $this->integracoes->clientSecretCobranca() === '') {
            throw ValidationException::withMessages([
                'inter' => 'Cadastre o Inter da empresa em Integrações para puxar o extrato.',
            ]);
        }

        $json = $this->withMtls(function (PendingRequest $http) use ($de, $ate) {
            $token = $this->token();
            $req = $http->withToken($token)->acceptJson();
            $conta = preg_replace('/\D+/', '', $this->integracoes->contaCorrenteCobranca()) ?? '';
            if ($conta !== '') {
                $req = $req->withHeaders(['x-conta-corrente' => $conta]);
            }
            $base = rtrim($this->integracoes->baseUrlInter(), '/');
            $response = $req->get($base.'/banking/v2/extrato', [
                'dataInicio' => $de,
                'dataFim' => $ate,
            ]);
            if (! $response->successful()) {
                throw ValidationException::withMessages([
                    'inter' => 'Inter não liberou o extrato (HTTP '.$response->status().'). Confira o escopo extrato.read ou importe o OFX.',
                ]);
            }

            return $response->json();
        });

        $lista = is_array($json) ? ($json['transacoes'] ?? $json['itens'] ?? []) : [];
        $out = [];
        foreach ($lista as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $data = substr((string) ($row['dataEntrada'] ?? $row['dataTransacao'] ?? ''), 0, 10);
            $valor = number_format((float) ($row['valor'] ?? 0), 2, '.', '');
            $tipo = strtoupper((string) ($row['tipoOperacao'] ?? 'C'));
            if ($tipo === 'D' && (float) $valor > 0) {
                $valor = number_format(-1 * (float) $valor, 2, '.', '');
            }
            if ($data === '' || $valor === '0.00') {
                continue;
            }
            $fitid = (string) ($row['idTransacao'] ?? $row['numeroDocumento'] ?? '');
            if ($fitid === '') {
                $fitid = 'INTER-'.$data.'-'.$valor.'-'.$i;
            }
            $desc = trim((string) ($row['descricao'] ?? $row['titulo'] ?? $row['tipoTransacao'] ?? 'Inter'));
            $out[] = [
                'data' => $data,
                'valor' => $valor,
                'fitid' => mb_substr($fitid, 0, 80),
                'descricao' => mb_substr($desc, 0, 180),
            ];
        }

        return $out;
    }

    private function token(): string
    {
        $clientId = $this->integracoes->clientIdCobranca();
        $cacheKey = 'literp:inter:extrato:'.hash('sha256', $clientId);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $payload = $this->withMtls(function (PendingRequest $http) use ($clientId) {
            $response = $http->asForm()->post($this->integracoes->tokenUrlInter(), [
                'client_id' => $clientId,
                'client_secret' => $this->integracoes->clientSecretCobranca(),
                'grant_type' => 'client_credentials',
                'scope' => 'extrato.read',
            ]);
            if (! $response->successful()) {
                throw ValidationException::withMessages([
                    'inter' => 'OAuth do extrato Inter falhou (HTTP '.$response->status().'). O app precisa do escopo extrato.read. Enquanto isso, importe OFX.',
                ]);
            }
            $token = (string) ($response->json('access_token') ?? '');
            if ($token === '') {
                throw ValidationException::withMessages(['inter' => 'Inter não devolveu token do extrato.']);
            }

            return [
                'token' => $token,
                'expires' => max(60, (int) ($response->json('expires_in') ?? 3600) - 60),
            ];
        });

        Cache::put($cacheKey, $payload['token'], $payload['expires']);

        return $payload['token'];
    }

    /**
     * @template T
     * @param  callable(PendingRequest): T  $fn
     * @return T
     */
    private function withMtls(callable $fn): mixed
    {
        $tls = $this->integracoes->materializarInterTls();
        try {
            $http = Http::withOptions([
                'verify' => true,
                'cert' => $tls['cert'],
                'ssl_key' => $tls['key'],
            ])->timeout(30);

            return $fn($http);
        } finally {
            foreach ($tls['cleanup'] as $path) {
                if (is_string($path) && $path !== '' && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private function assertSeparacao(): void
    {
        $vendas = trim($this->integracoes->clientIdCobranca());
        $dono = trim((string) ($this->licencaInter->plainClientId() ?? ''));
        if ($vendas !== '' && $dono !== '' && hash_equals($dono, $vendas)) {
            throw ValidationException::withMessages([
                'inter' => 'O extrato usa só o Inter da empresa, separado da mensalidade.',
            ]);
        }
    }
}
