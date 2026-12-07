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

        return [
            [
                'id' => 1,
                'name' => 'PAC',
                'price' => 18.61,
                'delivery_time' => 5,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
            [
                'id' => 2,
                'name' => 'SEDEX',
                'price' => 28.90,
                'delivery_time' => 1,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
            [
                'id' => 17,
                'name' => 'Mini Envios',
                'price' => 13.00,
                'delivery_time' => 8,
                'company_name' => 'Correios',
                'packages' => [$caixa],
            ],
        ];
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

    /**
     * PDF servido pelo próprio ERP (rota pública lab) — evita abrir o calculador do SuperFrete.
     */
    private function printUrl(string $id): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $id) ?: 'fake';
        $base = rtrim((string) config('app.url', 'http://localhost:8057'), '/');

        return $base.'/api/v1/public/frete/etiqueta-fake/'.$safe.'.pdf';
    }
}
