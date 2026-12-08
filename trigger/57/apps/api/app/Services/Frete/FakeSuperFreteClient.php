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

    /**
     * PDF servido pelo próprio ERP (rota pública lab) — evita abrir o calculador do SuperFrete.
     */
    private function printUrl(string $id): string
    {
        $base = rtrim((string) config('app.url', 'http://localhost'), '/');

        return $base.'/api/v1/public/frete/etiqueta-fake/'.$id.'.pdf';
    }
}
