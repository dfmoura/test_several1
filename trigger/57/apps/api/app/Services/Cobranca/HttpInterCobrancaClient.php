<?php

namespace App\Services\Cobranca;

use App\Services\Integracao\IntegracaoCredencialService;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * HTTP OAuth + mTLS — API Cobrança Bolepix Inter (VENDAS / checkout).
 * Contrato alinhado ao FLEXOERP (trigger/43) · developers.inter.co/references/cobranca-bolepix
 *
 * Credenciais: cofre Integrações (BL-043) com fallback .env (INTER_*).
 * Nunca usa o Inter da mensalidade TRIGGER (ADR-021).
 */
final class HttpInterCobrancaClient implements InterCobrancaClient
{
    public function __construct(
        private readonly IntegracaoCredencialService $integracoes,
        private readonly LicencaInterIntegracaoService $licencaInter,
        private readonly HttpLicencaInterCobrancaClient $licencaInterHttp,
    ) {}

    public function emitirBolepix(array $input): array
    {
        $this->assertConfigured();
        $this->assertSeparacaoDaPlataforma();

        $valor = round((float) ($input['valor'] ?? 0), 2);
        // Inter BolePix: valores muito baixos → HTTP 400 "Dados inválidos" (padrão 43).
        if ($valor < 2.50) {
            throw ValidationException::withMessages([
                'cobranca' => 'Valor mínimo do Inter Bolepix é R$ 2,50 (atual R$ '.number_format($valor, 2, ',', '.').').',
            ]);
        }

        $doc = preg_replace('/\D/', '', (string) ($input['pagador']['cpf_cnpj'] ?? '')) ?? '';
        $cep = preg_replace('/\D/', '', (string) ($input['pagador']['cep'] ?? '')) ?: '30130000';
        $uf = strtoupper(substr((string) ($input['pagador']['uf'] ?? 'MG'), 0, 2));
        // Inter PROD exige endereço do pagador (mesmo contrato da mensalidade / 43).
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
                'endereco' => mb_substr(trim((string) ($input['pagador']['endereco'] ?? 'Nao informado')), 0, 90) ?: 'Nao informado',
                'numero' => mb_substr(trim((string) ($input['pagador']['numero'] ?? 'S/N')), 0, 10) ?: 'S/N',
                'bairro' => mb_substr(trim((string) ($input['pagador']['bairro'] ?? 'Centro')), 0, 60) ?: 'Centro',
                'cidade' => mb_substr(trim((string) ($input['pagador']['cidade'] ?? 'Belo Horizonte')), 0, 60) ?: 'Belo Horizonte',
                'uf' => $uf !== '' ? $uf : 'MG',
                'cep' => strlen($cep) === 8 ? $cep : '30130000',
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

        // OAuth e emissão em withMtls separados — asForm() do token não pode
        // contaminar o Content-Type do POST JSON (Inter HTTP 415).
        $token = $this->oauthToken();
        $json = $this->withMtls(function (PendingRequest $http) use ($body, $idem, $token) {
            $response = $this->authed($http, $token)
                ->asJson()
                ->withHeaders([
                    'x-idempotency-key' => $idem,
                ])
                ->post($this->baseUrl().'/cobranca/v3/cobrancas', $body);
            if (! $response->successful()) {
                $detail = $this->resumoErro($response->json(), $response->body());
                Log::warning('inter.cobranca.emitir.falha', [
                    'status' => $response->status(),
                    'detail' => $detail,
                    'seuNumero' => $body['seuNumero'],
                ]);
                $msg = 'Inter recusou Bolepix (HTTP '.$response->status()
                    .($detail !== '' ? ': '.$detail : '').').';
                if (str_contains(mb_strtolower($detail), 'não está habilitada')
                    || str_contains(mb_strtolower($detail), 'gestão de cobranças')) {
                    $msg .= ' No Internet Banking PJ da Conta da empresa, habilite Gestão de Cobranças '
                        .'para o app cadastrado em Integrações (não use o Inter da mensalidade).';
                }
                throw ValidationException::withMessages([
                    'cobranca' => $msg,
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

        // ADR-021: apps OAuth distintos podem ser da mesma Conta PJ da plataforma.
        $this->assertNaoNaContaDaPlataforma($codigo);

        $detalhe = ['status' => 'A_RECEBER', 'pago' => false, 'raw' => []];
        $raw = [];
        $pix = '';
        $linha = '';
        $qr = '';
        // Inter às vezes devolve codigoSolicitacao antes do PIX/boleto estarem prontos.
        for ($tentativa = 1; $tentativa <= 5; $tentativa++) {
            $detalhe = $this->consultar($codigo);
            $raw = $detalhe['raw'];
            $pix = $this->extrairPixCopia($raw);
            $linha = $this->extrairLinhaDigitavel($raw);
            $qr = $this->extrairPixQr($raw);
            if ($pix !== '' || $linha !== '') {
                break;
            }
            usleep(500000);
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
        $this->assertSeparacaoDaPlataforma();

        $token = $this->oauthToken();
        $json = $this->withMtls(function (PendingRequest $http) use ($codigoSolicitacao, $token) {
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

    private function oauthToken(): string
    {
        $clientId = $this->integracoes->clientIdCobranca();
        $cacheKey = 'literp:inter:oauth:'.hash('sha256', $clientId);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tokenPayload = $this->withMtls(function (PendingRequest $http) use ($clientId) {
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

            return [
                'token' => $token,
                'expires' => max(60, (int) ($response->json('expires_in') ?? 3600) - 60),
            ];
        });

        Cache::put($cacheKey, $tokenPayload['token'], $tokenPayload['expires']);

        return $tokenPayload['token'];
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
     * Fail-closed ADR-021: Inter de vendas ≠ Inter da mensalidade TRIGGER.
     */
    private function assertSeparacaoDaPlataforma(): void
    {
        $vendas = trim($this->integracoes->clientIdCobranca());
        if ($vendas === '') {
            return;
        }

        $dono = trim((string) ($this->licencaInter->plainClientId() ?? ''));
        if ($dono === '' || ! hash_equals($dono, $vendas)) {
            return;
        }

        Log::error('inter.cobranca.mistura_plataforma', [
            'client_hint' => substr($vendas, 0, 8).'…',
        ]);

        throw ValidationException::withMessages([
            'cobranca' => 'Inter de vendas está igual ao Inter da plataforma (mensalidade). '
                .'Cadastre o Inter da empresa em Integrações — não misture com Licença (dono) (ADR-021).',
        ]);
    }

    /**
     * Fail-closed ADR-021 (Conta PJ): Client IDs diferentes ainda podem ser o mesmo
     * recebedor da mensalidade. Se a cobrança recém-emitida existir no Inter dono,
     * cancela e recusa — Vendas só na Conta da empresa (Integrações).
     */
    private function assertNaoNaContaDaPlataforma(string $codigoSolicitacao): void
    {
        $codigo = trim($codigoSolicitacao);
        if ($codigo === '' || trim((string) ($this->licencaInter->plainClientId() ?? '')) === '') {
            return;
        }

        try {
            $this->licencaInterHttp->consultar($codigo);
        } catch (ValidationException) {
            // 404 / falha de consulta no dono ⇒ não está na Conta da plataforma.
            return;
        } catch (\Throwable $e) {
            Log::warning('inter.cobranca.probe_conta_plataforma', [
                'ref' => $codigo,
                'err' => mb_substr($e->getMessage(), 0, 160),
            ]);

            return;
        }

        try {
            $this->licencaInterHttp->cancelar($codigo, 'APEDIDO_CLIENTE');
        } catch (\Throwable $e) {
            Log::warning('inter.cobranca.cancel_mesma_conta', [
                'ref' => $codigo,
                'err' => mb_substr($e->getMessage(), 0, 160),
            ]);
        }

        Log::error('inter.cobranca.mesma_conta_plataforma', [
            'ref' => $codigo,
            'vendas_hint' => substr(trim($this->integracoes->clientIdCobranca()), 0, 8).'…',
        ]);

        throw ValidationException::withMessages([
            'cobranca' => 'A cobrança caiu na Conta Inter da plataforma (mensalidade), não na da empresa. '
                .'Em Integrações use o Inter da Conta PJ da empresa, com Gestão de Cobranças habilitada (ADR-021).',
        ]);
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
