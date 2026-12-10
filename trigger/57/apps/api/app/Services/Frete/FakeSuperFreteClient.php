<?php

namespace App\Services\Frete;

/**
 * Driver lab/teste — sem rede (ADR-017).
 * print_url aponta para PDF local do LITERP (não para o SPA do SuperFrete).
 */
final class FakeSuperFreteClient implements SuperFreteClient
{
    public function cotar(array $input): array
    {
        $qty = 0;
        foreach ($input['products'] ?? [] as $p) {
            $qty += (int) ($p['quantity'] ?? 0);
        }
        $peso = max(0.3, $qty * 1.0);
        $caixa = [
            'height' => 15.0,
            'width' => 15.0,
            'length' => max(15.0, 15.0 * max(1, (int) ceil($qty / 2))),
            'weight' => $peso,
        ];

        $catalogo = [
            FreteServicos::PAC => [
                'id' => FreteServicos::PAC,
                'name' => 'PAC',
                'price' => 18.61,
                'delivery_time' => 5,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
            FreteServicos::SEDEX => [
                'id' => FreteServicos::SEDEX,
                'name' => 'SEDEX',
                'price' => 28.90,
                'delivery_time' => 1,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
            FreteServicos::MINI_ENVIOS => [
                'id' => FreteServicos::MINI_ENVIOS,
                'name' => 'Mini Envios',
                'price' => 13.00,
                'delivery_time' => 8,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
            FreteServicos::JADLOG => [
                'id' => FreteServicos::JADLOG,
                'name' => '.Package',
                'price' => 22.40,
                'delivery_time' => 3,
                'company_name' => 'Jadlog',
                'packages' => [$caixa],
            ],
            FreteServicos::LOGGI => [
                'id' => FreteServicos::LOGGI,
                'name' => 'Loggi Pontos',
                'price' => 19.90,
                'delivery_time' => 2,
                'company_name' => 'Loggi',
                'packages' => [$caixa],
            ],
            FreteServicos::JT => [
                'id' => FreteServicos::JT,
                'name' => 'J&T Express',
                'price' => 21.50,
                'delivery_time' => 4,
                'company_name' => 'J&T',
                'packages' => [$caixa],
            ],
        ];

        $wanted = array_values(array_filter(array_map(
            static fn ($v) => (int) trim((string) $v),
            explode(',', (string) ($input['services'] ?? FreteServicos::listaCotacao())),
        ), static fn (int $id) => $id > 0));

        if ($wanted === []) {
            $wanted = array_keys($catalogo);
        }

        $out = [];
        foreach ($wanted as $id) {
            if (isset($catalogo[$id])) {
                $out[] = $catalogo[$id];
            }
        }

        return $out !== [] ? $out : array_values($catalogo);
    }

    public function criarEtiqueta(array $payload): array
    {
        return [
            'id' => 'fake-'.substr(md5(json_encode($payload) ?: 'x'), 0, 12),
            'price' => (float) ($payload['_price'] ?? 18.61),
            'status' => 'pending',
        ];
    }

    public function pagarEtiquetas(array $ids): array
    {
        $id = $ids[0] ?? 'fake';

        return [
            'ok' => $ids !== [],
            'status' => 'paid',
            'tracking' => 'FAKE'.strtoupper(substr(md5($id), 0, 10)),
            'print_url' => $this->printUrl($id),
            'price' => 18.61,
        ];
    }

    public function imprimirEtiquetas(array $ids): array
    {
        $id = $ids[0] ?? 'fake';

        return ['url' => $this->printUrl($id)];
    }

    public function consultarPedido(string $id): array
    {
        return [
            'id' => $id,
            'status' => 'released',
            'tracking' => 'FAKE'.strtoupper(substr(md5($id), 0, 10)),
            'price' => 18.61,
        ];
    }

    public function consultarConta(): array
    {
        $available = (int) config('literp.frete.fake_shipments_available', 50);

        return [
            'id' => 'fake-user',
            'balance' => 9999.0,
            'shipments' => max(0, 50 - max(0, $available)),
            'shipments_available' => max(0, $available),
        ];
    }

    public function listarPedidos(array $filtros = []): array
    {
        $page = max(1, (int) ($filtros['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filtros['per_page'] ?? 20)));
        $statusFiltro = isset($filtros['status']) ? strtolower(trim((string) $filtros['status'])) : '';

        $todos = [
            [
                'order_id' => 'fake-ord-001',
                'status' => 'posted',
                'carrier' => 'correios',
                'tracking' => 'FAKEABC123BR',
                'price' => ['total' => 18.61, 'discount' => 2.0, 'without_discount' => 20.61],
                'delivery' => ['min' => 5, 'max' => 8],
                'from' => [
                    'name' => 'LITERP Lab',
                    'document' => '11222333000181',
                    'phone' => '34999990000',
                    'postal_code' => '38400000',
                    'address' => 'Rua Lab',
                    'number' => '100',
                    'complement' => null,
                    'district' => 'Centro',
                    'city' => 'Uberlandia',
                    'state' => 'MG',
                ],
                'to' => [
                    'name' => 'Cliente Fake',
                    'document' => '52998224725',
                    'email' => 'cliente.fake@example.com',
                    'phone' => '11988887777',
                    'postal_code' => '01310100',
                    'address' => 'Av Paulista',
                    'number' => '1000',
                    'complement' => 'Sala 1',
                    'district' => 'Bela Vista',
                    'city' => 'Sao Paulo',
                    'state' => 'SP',
                ],
                'created_at' => '2026-01-10T12:00:00.000Z',
                'updated_at' => '2026-01-11T09:00:00.000Z',
            ],
            [
                'order_id' => 'fake-ord-002',
                'status' => 'released',
                'carrier' => 'jadlog',
                'tracking' => null,
                'price' => ['total' => 22.40, 'discount' => 0, 'without_discount' => 22.40],
                'delivery' => ['min' => 3, 'max' => 5],
                'from' => [
                    'name' => 'LITERP Lab',
                    'document' => '11222333000181',
                    'phone' => '34999990000',
                    'postal_code' => '38400000',
                    'address' => 'Rua Lab',
                    'number' => '100',
                    'complement' => null,
                    'district' => 'Centro',
                    'city' => 'Uberlandia',
                    'state' => 'MG',
                ],
                'to' => [
                    'name' => 'Maria Destino',
                    'document' => '39053344705',
                    'email' => 'maria@example.com',
                    'phone' => '21977776666',
                    'postal_code' => '20040002',
                    'address' => 'Av Rio Branco',
                    'number' => '50',
                    'complement' => null,
                    'district' => 'Centro',
                    'city' => 'Rio de Janeiro',
                    'state' => 'RJ',
                ],
                'created_at' => '2026-02-01T15:30:00.000Z',
                'updated_at' => '2026-02-01T15:35:00.000Z',
            ],
        ];

        if ($statusFiltro !== '') {
            $todos = array_values(array_filter(
                $todos,
                static fn (array $row) => ($row['status'] ?? '') === $statusFiltro,
            ));
        }

        $total = count($todos);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = array_slice($todos, ($page - 1) * $perPage, $perPage);

        return [
            'data' => $slice,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * PDF servido pelo próprio ERP (rota pública lab) — evita abrir o calculador do SuperFrete.
     */
    private function printUrl(string $id): string
    {
        $base = rtrim((string) config('app.url', 'http://localhost'), '/');

        return $base.'/api/v1/public/frete/etiqueta-fake/'.$id.'.pdf';
    }
}
