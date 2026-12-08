<?php

namespace App\Services\Cobranca;

use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * HTTP OAuth + mTLS — Bolepix da mensalidade (dono TRIGGER).
 * Isolado do Inter de vendas (ADR-021 · padrão 43 InterBillingClient).
 */
final class HttpLicencaInterCobrancaClient implements InterCobrancaClient
{
    public function __construct(
        private readonly LicencaInterIntegracaoService $cred,
    ) {}

    public function emitirBolepix(array $input): array
    {
        $this->assertConfigured();

        $valor = round((float) ($input['valor'] ?? 0), 2);
        if ($valor < 2.50) {
            throw ValidationException::withMessages([
                'cobranca' => 'Valor mínimo do Inter Bolepix é R$ 2,50 (atual R$ '.number_format($valor, 2, ',', '.').').',
            ]);
        }

        $doc = preg_replace('/\D/', '', (string) ($input['pagador']['cpf_cnpj'] ?? '')) ?? '';
        $cep = preg_replace('/\D/', '', (string) ($input['pagador']['cep'] ?? '')) ?: '30130000';
        $uf = strtoupper(substr((string) ($input['pagador']['uf'] ?? 'MG'), 0, 2));
        // Inter PROD exige endereço do pagador (padrão 43 InterBillingGateway).
        $body = [
            'seuNumero' => mb_substr((string) ($input['seu_numero'] ?? 'LICENCA'), 0, 15),
            'valorNominal' => $valor,
            'dataVencimento' => (string) ($input['vencimento'] ?? now()->toDateString()),
            'numDiasAgenda' => 0,
            'pagador' => [
                'cpfCnpj' => $doc,
                'nome' => mb_substr((string) ($input['pagador']['nome'] ?? 'Licenciado'), 0, 100),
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
                'linha1' => mb_substr((string) ($input['mensagem'] ?? 'LITERP mensalidade'), 0, 78),
            ],
            'formasRecebimento' => ['BOLETO', 'PIX'],
        ];

        $benef = is_array($input['beneficiario_final'] ?? null) ? $input['beneficiario_final'] : null;
        if ($benef === null) {
            $benef = $this->beneficiarioFinalPadrao();
        }
        if ($benef !== null) {
            $body['beneficiarioFinal'] = $benef;
        }

        $idemExplicit = trim((string) ($input['idempotency_key'] ?? ''));
        $idemSeed = $idemExplicit !== ''
            ? $idemExplicit
            : ('literp-licenca-bolepix|'
                .$body['seuNumero'].'|'
                .number_format($valor, 2, '.', '').'|'
                .$body['dataVencimento'].'|'
                .$doc);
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
                Log::warning('licenca.inter.emitir.falha', [
                    'status' => $response->status(),
                    'detail' => $detail,
                    'seuNumero' => $body['seuNumero'],
                ]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Inter (mensalidade) recusou Bolepix (HTTP '.$response->status()
                        .($detail !== '' ? ': '.$detail : '').').',
                ]);
            }

            return $response->json() ?? [];
        });

        $codigo = (string) ($json['codigoSolicitacao'] ?? $json['codigo_solicitacao'] ?? '');
        if ($codigo === '') {
            throw ValidationException::withMessages([
                'cobranca' => 'Inter (mensalidade) não devolveu codigoSolicitacao.',
            ]);
        }

        $detalhe = ['status' => 'A_RECEBER', 'pago' => false, 'raw' => []];
        $pix = '';
        $linha = '';
        $qr = '';
        $raw = [];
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
            'qr_url' => null,
            'pix_qr_base64' => $qr !== '' ? $qr : null,
            'status' => (string) ($detalhe['status'] ?? 'A_RECEBER'),
            'raw' => array_merge(is_array($json) ? $json : [], ['consulta' => $raw, 'driver' => 'licenca_inter']),
        ];
    }

    public function consultar(string $codigoSolicitacao): array
    {
        $this->assertConfigured();

        $token = $this->oauthToken();
        $json = $this->withMtls(function (PendingRequest $http) use ($codigoSolicitacao, $token) {
            $response = $this->authed($http, $token)
                ->get($this->baseUrl().'/cobranca/v3/cobrancas/'.$codigoSolicitacao);

            if (! $response->successful()) {
                Log::warning('licenca.inter.consultar.falha', [
                    'status' => $response->status(),
                    'ref' => $codigoSolicitacao,
                ]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Falha Inter (mensalidade) ao consultar (HTTP '.$response->status().').',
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
            'cobranca' => 'Simular pagamento indisponível com cobrança oficial Inter. Pague o Pix e use “Já paguei — verificar”.',
        ]);
    }

    /**
     * Ensaio OAuth+mTLS com o cofre dono — sem emitir cobrança.
     *
     * @return array{ok: true, ambiente: string, conta_corrente: ?string}
     */
    public function testarConexao(): array
    {
        $this->assertConfigured();
        $this->oauthToken();
        $row = $this->cred->singleton();

        return [
            'ok' => true,
            'ambiente' => (string) $row->ambiente,
            'conta_corrente' => $row->conta_corrente,
        ];
    }

    /**
     * Cancela cobrança aberta na Inter (substituição / reemissão).
     * Falhas 400/404/409/422 são ignoradas (já paga/cancelada).
     */
    public function cancelar(string $codigoSolicitacao, string $motivo = 'SUBSTITUICAO'): void
    {
        $codigo = trim($codigoSolicitacao);
        if ($codigo === '' || str_starts_with(strtoupper($codigo), 'FAKE-')) {
            return;
        }

        $this->assertConfigured();
        $token = $this->oauthToken();

        $this->withMtls(function (PendingRequest $http) use ($codigo, $token, $motivo) {
            $response = $this->authed($http, $token)
                ->asJson()
                ->post($this->baseUrl().'/cobranca/v3/cobrancas/'.$codigo.'/cancelar', [
                    'motivoCancelamento' => $motivo,
                ]);

            if ($response->successful() || in_array($response->status(), [400, 404, 409, 422], true)) {
                return null;
            }

            Log::warning('licenca.inter.cancelar.falha', [
                'status' => $response->status(),
                'ref' => $codigo,
            ]);

            return null;
        });
    }

    /**
     * @return array<string, string>|null
     */
    private function beneficiarioFinalPadrao(): ?array
    {
        $cfg = config('literp.licenca.beneficiario', []);
        if (! is_array($cfg)) {
            return null;
        }
        $cnpj = preg_replace('/\D/', '', (string) ($cfg['cnpj'] ?? '')) ?? '';
        if (strlen($cnpj) !== 14) {
            return null;
        }
        // Pix EMV tag 59 costuma limitar a 25 chars — fantasia TRIGGER cabe exatamente.
        $nome = trim((string) ($cfg['nome_fantasia'] ?? ''));
        if ($nome === '') {
            $nome = trim((string) ($cfg['razao_social'] ?? 'TRIGGER'));
        }
        $cep = preg_replace('/\D/', '', (string) ($cfg['cep'] ?? '')) ?: '38400313';
        $endereco = trim((string) ($cfg['logradouro'] ?? 'ARAGUARI'));
        $numero = trim((string) ($cfg['numero'] ?? ''));
        $complemento = trim((string) ($cfg['complemento'] ?? ''));
        if ($numero !== '') {
            $endereco = trim($endereco.' '.$numero);
        }
        if ($complemento !== '') {
            $endereco = trim($endereco.' '.$complemento);
        }

        return [
            'nome' => mb_substr($nome, 0, 100),
            'cpfCnpj' => $cnpj,
            'tipoPessoa' => 'JURIDICA',
            'cep' => strlen($cep) === 8 ? $cep : '38400313',
            'endereco' => mb_substr($endereco !== '' ? $endereco : 'ARAGUARI 2815', 0, 100),
            'bairro' => mb_substr(trim((string) ($cfg['bairro'] ?? 'DANIEL FONSECA')) ?: 'DANIEL FONSECA', 0, 60),
            'cidade' => mb_substr(trim((string) ($cfg['cidade'] ?? 'Uberlandia')) ?: 'Uberlandia', 0, 60),
            'uf' => strtoupper(substr(trim((string) ($cfg['uf'] ?? 'MG')) ?: 'MG', 0, 2)),
        ];
    }

    /**
     * PDF do Bolepix (GET /cobranca/v3/cobrancas/{codigo}/pdf).
     * Inter devolve JSON { pdf: base64 } ou application/pdf binário.
     */
    public function obterPdf(string $codigoSolicitacao): string
    {
        $this->assertConfigured();
        $codigo = trim($codigoSolicitacao);
        if ($codigo === '' || str_starts_with(strtoupper($codigo), 'FAKE-')) {
            throw ValidationException::withMessages([
                'cobranca' => 'Cobrança sem código Inter válido para PDF.',
            ]);
        }

        $token = $this->oauthToken();

        return $this->withMtls(function (PendingRequest $http) use ($codigo, $token) {
            $response = $this->authed($http, $token)
                ->withHeaders(['Accept' => 'application/json, application/pdf'])
                ->get($this->baseUrl().'/cobranca/v3/cobrancas/'.$codigo.'/pdf');

            if (! $response->successful()) {
                Log::warning('licenca.inter.pdf.falha', [
                    'status' => $response->status(),
                    'ref' => $codigo,
                ]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Falha Inter ao obter PDF do boleto (HTTP '.$response->status().').',
                ]);
            }

            $contentType = strtolower((string) $response->header('Content-Type'));
            $body = $response->body();

            if (str_contains($contentType, 'application/pdf') || str_starts_with($body, '%PDF')) {
                return $body;
            }

            $json = $response->json();
            $b64 = is_array($json)
                ? (string) ($json['pdf'] ?? $json['Pdf'] ?? data_get($json, 'data.pdf') ?? '')
                : '';
            if ($b64 === '') {
                throw ValidationException::withMessages([
                    'cobranca' => 'Inter não devolveu o PDF do boleto.',
                ]);
            }
            if (str_starts_with($b64, 'data:')) {
                $parts = explode(',', $b64, 2);
                $b64 = $parts[1] ?? '';
            }
            $bin = base64_decode($b64, true);
            if ($bin === false || $bin === '') {
                throw ValidationException::withMessages([
                    'cobranca' => 'PDF do boleto Inter inválido.',
                ]);
            }

            return $bin;
        });
    }

    /**
     * @template T
     * @param  callable(PendingRequest): T  $fn
     * @return T
     */
    private function withMtls(callable $fn): mixed
    {
        $tls = $this->cred->materializarTls();
        $cert = $tls['cert'];
        $key = $tls['key'];
        if ($cert === '' || $key === '' || ! is_readable($cert) || ! is_readable($key)) {
            throw ValidationException::withMessages([
                'cobranca' => 'Certificado Inter (mensalidade) ausente. Cadastre em Licença (dono).',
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
        $clientId = (string) $this->cred->plainClientId();
        $cacheKey = 'literp:licenca:inter:oauth:'.hash('sha256', $clientId);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $tokenPayload = $this->withMtls(function (PendingRequest $http) use ($clientId) {
            $response = $http
                ->asForm()
                ->post($this->tokenUrl(), [
                    'client_id' => $clientId,
                    'client_secret' => (string) $this->cred->plainClientSecret(),
                    'grant_type' => 'client_credentials',
                    'scope' => 'boleto-cobranca.read boleto-cobranca.write',
                ]);

            if (! $response->successful()) {
                Log::warning('licenca.inter.oauth.falha', ['status' => $response->status()]);
                throw ValidationException::withMessages([
                    'cobranca' => 'Falha OAuth Inter (mensalidade) (HTTP '.$response->status().').',
                ]);
            }

            $token = (string) ($response->json('access_token') ?? '');
            if ($token === '') {
                throw ValidationException::withMessages([
                    'cobranca' => 'Inter (mensalidade) não devolveu access_token.',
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
        $conta = preg_replace('/\D+/', '', (string) ($this->cred->singleton()->conta_corrente ?? '')) ?? '';
        if ($conta !== '') {
            $req = $req->withHeaders(['x-conta-corrente' => $conta]);
        }

        return $req;
    }

    private function baseUrl(): string
    {
        $amb = strtoupper((string) $this->cred->singleton()->ambiente);
        $prod = in_array($amb, ['PROD', 'PRODUCTION'], true);

        return $prod
            ? 'https://cdpj.partners.bancointer.com.br'
            : 'https://cdpj-sandbox.partners.bancointer.com.br';
    }

    private function tokenUrl(): string
    {
        return $this->baseUrl().'/oauth/v2/token';
    }

    private function assertConfigured(): void
    {
        $st = $this->cred->status();
        if (! $st['configurado'] || ! $st['tem_cert'] || ! $st['ativo']) {
            throw ValidationException::withMessages([
                'cobranca' => 'Inter da mensalidade incompleto. Cadastre clientId/secret/cert/chave em Licença (dono).',
            ]);
        }
        if ($this->cred->plainClientId() === null || $this->cred->plainClientSecret() === null) {
            throw ValidationException::withMessages([
                'cobranca' => 'Não foi possível ler as credenciais Inter da mensalidade (APP_KEY?).',
            ]);
        }
    }

    /** @param  array<string, mixed>  $detail */
    private function extrairPixCopia(array $detail): string
    {
        $v = data_get($detail, 'pix.pixCopiaECola')
            ?? data_get($detail, 'pixCopiaECola')
            ?? data_get($detail, 'pix.emv')
            ?? data_get($detail, 'cobranca.pix.pixCopiaECola');

        return is_string($v) ? trim($v) : '';
    }

    /** @param  array<string, mixed>  $detail */
    private function extrairLinhaDigitavel(array $detail): string
    {
        $v = data_get($detail, 'boleto.linhaDigitavel')
            ?? data_get($detail, 'linhaDigitavel')
            ?? data_get($detail, 'cobranca.boleto.linhaDigitavel');

        return is_string($v) ? trim($v) : '';
    }

    /** @param  array<string, mixed>  $detail */
    private function extrairPixQr(array $detail): string
    {
        $v = data_get($detail, 'pix.qrCode')
            ?? data_get($detail, 'pix.imagemQrcode')
            ?? data_get($detail, 'qrCode');

        return is_string($v) ? trim($v) : '';
    }

    /** @param  array<string, mixed>|null  $json */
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
