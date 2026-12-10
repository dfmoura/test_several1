<?php

namespace App\Services\Frete;

use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Cliente HTTP SuperFrete (sandbox/production) — contrato developers.superfrete.com.
 */
final class HttpSuperFreteClient implements SuperFreteClient
{
    public function __construct(
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    public function cotar(array $input): array
    {
        $body = [
            'from' => ['postal_code' => $this->cep($input['from_postal_code'] ?? '')],
            'to' => ['postal_code' => $this->cep($input['to_postal_code'] ?? '')],
            'services' => $input['services'] ?? FreteServicos::listaCotacao(),
            'products' => array_values($input['products'] ?? []),
            'options' => [
                'own_hand' => false,
                'receipt' => false,
                'insurance_value' => (float) ($input['insurance_value'] ?? 0),
                'use_insurance_value' => ((float) ($input['insurance_value'] ?? 0)) > 0,
            ],
        ];

        $res = $this->request('cotar', fn (PendingRequest $http) => $http->post('/api/v0/calculator', $body));
        $this->assertOk($res->status(), $res->json(), 'cotar');

        $out = [];
        foreach ((array) $res->json() as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (! empty($row['has_error']) || ! empty($row['error']) || empty($row['price'])) {
                continue;
            }
            $packages = [];
            foreach ((array) ($row['packages'] ?? []) as $pkg) {
                if (! is_array($pkg)) {
                    continue;
                }
                $dim = (array) ($pkg['dimensions'] ?? []);
                $packages[] = [
                    'height' => (float) ($dim['height'] ?? $pkg['height'] ?? 0),
                    'width' => (float) ($dim['width'] ?? $pkg['width'] ?? 0),
                    'length' => (float) ($dim['length'] ?? $pkg['length'] ?? 0),
                    'weight' => (float) ($pkg['weight'] ?? 0),
                ];
            }
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'price' => (float) $row['price'],
                'delivery_time' => isset($row['delivery_time']) ? (int) $row['delivery_time'] : null,
                'company_name' => (string) ($row['company']['name'] ?? ''),
                'packages' => $packages,
            ];
        }

        if ($out === []) {
            throw ValidationException::withMessages([
                'frete' => 'Nenhuma opção de frete disponível para este CEP/volumes.',
            ]);
        }

        return $out;
    }

    public function criarEtiqueta(array $payload): array
    {
        $res = $this->request('criar etiqueta', fn (PendingRequest $http) => $http->asJson()->post('/api/v0/cart', $payload));
        $this->assertOk($res->status(), $res->json(), 'criar etiqueta');
        $json = (array) $res->json();

        return [
            'id' => (string) ($json['id'] ?? ''),
            'price' => (float) ($json['price'] ?? 0),
            'status' => (string) ($json['status'] ?? 'pending'),
        ];
    }

    public function pagarEtiquetas(array $ids): array
    {
        $res = $this->request('pagar etiqueta', fn (PendingRequest $http) => $http->asJson()->post('/api/v0/checkout', [
            'orders' => array_values($ids),
        ]));
        $this->assertOk($res->status(), $res->json(), 'pagar etiqueta');
        $json = (array) $res->json();
        $order = (array) (($json['purchase']['orders'][0] ?? null) ?: []);

        return [
            'ok' => (bool) ($json['success'] ?? true),
            'status' => (string) ($json['purchase']['status'] ?? 'paid'),
            'tracking' => ($order['tracking'] ?? $order['self_tracking'] ?? null) ?: null,
            'print_url' => (string) (($order['print']['url'] ?? '') ?: ''),
            'price' => isset($order['price']) ? (float) $order['price'] : null,
        ];
    }

    public function imprimirEtiquetas(array $ids): array
    {
        $res = $this->request('imprimir etiqueta', fn (PendingRequest $http) => $http->asJson()->post('/api/v0/tag/print', [
            'orders' => array_values($ids),
        ]));
        $this->assertOk($res->status(), $res->json(), 'imprimir etiqueta');
        $json = (array) $res->json();
        $url = (string) ($json['url'] ?? $json['link'] ?? '');
        if ($url === '') {
            throw ValidationException::withMessages([
                'frete' => 'SuperFrete não devolveu URL de impressão.',
            ]);
        }

        return ['url' => $url];
    }

    public function consultarPedido(string $id): array
    {
        $res = $this->request('consultar pedido', fn (PendingRequest $http) => $http->get('/api/v0/order/info/'.$id));
        $this->assertOk($res->status(), $res->json(), 'consultar pedido');
        $json = (array) $res->json();

        return [
            'id' => (string) ($json['id'] ?? $id),
            'status' => (string) ($json['status'] ?? ''),
            'tracking' => ($json['tracking'] ?? $json['self_tracking'] ?? null) ?: null,
            'price' => isset($json['price']) ? (float) $json['price'] : null,
        ];
    }

    public function consultarConta(): array
    {
        $res = $this->request('consultar conta', fn (PendingRequest $http) => $http->get('/api/v0/user'));
        $this->assertOk($res->status(), $res->json(), 'consultar conta');
        $json = (array) $res->json();
        $limits = (array) ($json['limits'] ?? []);

        return [
            'id' => (string) ($json['id'] ?? ''),
            'balance' => isset($json['balance']) ? (float) $json['balance'] : null,
            'shipments' => isset($limits['shipments']) ? (int) $limits['shipments'] : null,
            'shipments_available' => isset($limits['shipments_available'])
                ? (int) $limits['shipments_available']
                : null,
        ];
    }

    public function listarPedidos(array $filtros = []): array
    {
        $query = array_filter([
            'status' => isset($filtros['status']) && $filtros['status'] !== ''
                ? (string) $filtros['status']
                : null,
            'q' => isset($filtros['q']) && $filtros['q'] !== ''
                ? (string) $filtros['q']
                : null,
            'page' => max(1, (int) ($filtros['page'] ?? 1)),
            'per_page' => min(100, max(1, (int) ($filtros['per_page'] ?? 20))),
            'sort_by' => in_array(($filtros['sort_by'] ?? 'created_at'), ['created_at', 'updated_at'], true)
                ? (string) ($filtros['sort_by'] ?? 'created_at')
                : 'created_at',
            'order' => in_array(($filtros['order'] ?? 'desc'), ['asc', 'desc'], true)
                ? (string) ($filtros['order'] ?? 'desc')
                : 'desc',
        ], static fn ($v) => $v !== null && $v !== '');

        $res = $this->request(
            'listar pedidos',
            fn (PendingRequest $http) => $http->get('/api/v0/me/orders', $query),
        );
        $this->assertOk($res->status(), $res->json(), 'listar pedidos');
        $json = (array) $res->json();
        $data = [];
        foreach ((array) ($json['data'] ?? []) as $row) {
            if (is_array($row)) {
                $data[] = $row;
            }
        }
        $meta = (array) ($json['meta'] ?? []);

        return [
            'data' => $data,
            'meta' => [
                'page' => max(1, (int) ($meta['page'] ?? $query['page'] ?? 1)),
                'per_page' => max(1, (int) ($meta['per_page'] ?? $query['per_page'] ?? 20)),
                'total' => max(0, (int) ($meta['total'] ?? count($data))),
                'last_page' => max(1, (int) ($meta['last_page'] ?? 1)),
            ],
        ];
    }

    /**
     * @param  callable(PendingRequest): \Illuminate\Http\Client\Response  $call
     */
    private function request(string $acao, callable $call): \Illuminate\Http\Client\Response
    {
        try {
            return $call($this->http());
        } catch (ConnectionException $e) {
            throw ValidationException::withMessages([
                'frete' => 'SuperFrete sandbox/API sem resposta ao '.$acao
                    .' (timeout). Tente de novo em 1–2 min; se persistir, verifique o status do sandbox ou use SUPERFRETE_DRIVER=fake no lab.',
            ]);
        }
    }

    private function http(): PendingRequest
    {
        $base = rtrim($this->integracoes->baseUrlSuperfrete(), '/');
        $token = trim($this->integracoes->tokenSuperfrete());
        $ua = (string) config('literp.frete.user_agent', 'LITERP/1.0 (ops@literp.local)');
        $timeout = (float) config('literp.frete.timeout_sec', 60);

        if ($token === '') {
            throw ValidationException::withMessages([
                'frete' => 'Token SuperFrete ausente. Cadastre em Empresa → Integrações ou SUPERFRETE_TOKEN no .env.',
            ]);
        }
        if ($base === '') {
            throw ValidationException::withMessages([
                'frete' => 'SUPERFRETE_BASE_URL ausente.',
            ]);
        }

        return Http::baseUrl($base)
            ->withToken($token)
            ->withHeaders([
                'Accept' => 'application/json',
                'User-Agent' => $ua,
            ])
            ->connectTimeout(min(20.0, max(8.0, $timeout / 4)))
            ->timeout($timeout)
            // 1 retentativa: sandbox costuma demorar; 2 retries × 90s = UX inviável.
            ->retry(1, 1200, function ($exception) {
                return $exception instanceof ConnectionException;
            })
            ->acceptJson();
    }

    private function cep(string $cep): string
    {
        return preg_replace('/\D/', '', $cep) ?? '';
    }

    /**
     * @param  mixed  $json
     */
    private function assertOk(int $status, $json, string $acao): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }
        $msg = 'Falha SuperFrete ('.$acao.', HTTP '.$status.').';
        if (is_array($json)) {
            if (! empty($json['message'])) {
                $msg = (string) $json['message'];
            } elseif (! empty($json['error'])) {
                $msg = (string) $json['error'];
            } elseif (! empty($json['errors']) && is_array($json['errors'])) {
                $parts = [];
                foreach ($json['errors'] as $field => $msgs) {
                    if (is_array($msgs) && isset($msgs[0])) {
                        $parts[] = $field.': '.$msgs[0];
                    }
                }
                if ($parts !== []) {
                    $msg = implode(' · ', $parts);
                }
            }
        } elseif (is_string($json) && trim($json) !== '') {
            $msg = mb_substr(trim($json), 0, 240);
        }
        $lower = mb_strtolower($msg);
        if ($status === 409 && str_contains($lower, 'limite de etiquetas')) {
            $msg = FreteEtiquetaService::mensagemLimiteEtiquetas();
        } elseif ($status === 409 && (str_contains($lower, 'saldo') || str_contains($msg, 'HTTP 409'))) {
            $msg .= ' (saldo sandbox? Perfil > Carteira > Pix simulado)';
        }

        throw ValidationException::withMessages(['frete' => $msg]);
    }
}
