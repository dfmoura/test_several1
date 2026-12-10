<?php

namespace App\Services\Frete;

/**
 * Exportação sob demanda dos pedidos SuperFrete → TXT (ADR-017).
 * Fonte: GET /api/v0/me/orders (conta do token ativo). Não grava dump no banco.
 */
final class SuperFretePedidosExportService
{
    private const PER_PAGE = 100;

    private const MAX_PAGES = 200;

    public function __construct(
        private readonly SuperFreteClient $client,
    ) {}

    /**
     * @param  array{status?: string|null, q?: string|null}  $filtros
     * @return array{conteudo: string, total: int, filename: string}
     */
    public function exportarTxt(array $filtros = []): array
    {
        $pedidos = $this->coletarTodos($filtros);
        $linhas = [$this->cabecalho()];
        foreach ($pedidos as $pedido) {
            $linhas[] = $this->linha($pedido);
        }

        $stamp = now()->format('Ymd-His');
        $status = isset($filtros['status']) && trim((string) $filtros['status']) !== ''
            ? preg_replace('/[^a-z]/', '', strtolower((string) $filtros['status']))
            : 'todos';

        return [
            'conteudo' => implode("\n", $linhas)."\n",
            'total' => count($pedidos),
            'filename' => 'superfrete-pedidos-'.$status.'-'.$stamp.'.txt',
        ];
    }

    /**
     * @param  array{status?: string|null, q?: string|null}  $filtros
     * @return list<array<string, mixed>>
     */
    public function coletarTodos(array $filtros = []): array
    {
        $out = [];
        $page = 1;
        $lastPage = 1;

        do {
            $res = $this->client->listarPedidos([
                'status' => $filtros['status'] ?? null,
                'q' => $filtros['q'] ?? null,
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'sort_by' => 'created_at',
                'order' => 'desc',
            ]);
            foreach ($res['data'] as $row) {
                $out[] = $row;
            }
            $lastPage = max(1, (int) ($res['meta']['last_page'] ?? 1));
            $page++;
        } while ($page <= $lastPage && $page <= self::MAX_PAGES);

        return $out;
    }

    private function cabecalho(): string
    {
        return implode("\t", [
            'order_id',
            'status',
            'carrier',
            'tracking',
            'price_total',
            'price_discount',
            'price_without_discount',
            'delivery_min',
            'delivery_max',
            'created_at',
            'updated_at',
            'from_name',
            'from_document',
            'from_phone',
            'from_postal_code',
            'from_address',
            'from_number',
            'from_complement',
            'from_district',
            'from_city',
            'from_state',
            'to_name',
            'to_document',
            'to_email',
            'to_phone',
            'to_postal_code',
            'to_address',
            'to_number',
            'to_complement',
            'to_district',
            'to_city',
            'to_state',
        ]);
    }

    /**
     * @param  array<string, mixed>  $pedido
     */
    private function linha(array $pedido): string
    {
        $from = is_array($pedido['from'] ?? null) ? $pedido['from'] : [];
        $to = is_array($pedido['to'] ?? null) ? $pedido['to'] : [];
        $price = is_array($pedido['price'] ?? null) ? $pedido['price'] : [];
        $delivery = is_array($pedido['delivery'] ?? null) ? $pedido['delivery'] : [];

        return implode("\t", [
            $this->cell($pedido['order_id'] ?? $pedido['id'] ?? ''),
            $this->cell($pedido['status'] ?? ''),
            $this->cell($pedido['carrier'] ?? ''),
            $this->cell($pedido['tracking'] ?? ''),
            $this->cell($price['total'] ?? $pedido['price'] ?? ''),
            $this->cell($price['discount'] ?? ''),
            $this->cell($price['without_discount'] ?? ''),
            $this->cell($delivery['min'] ?? ''),
            $this->cell($delivery['max'] ?? ''),
            $this->cell($pedido['created_at'] ?? ''),
            $this->cell($pedido['updated_at'] ?? ''),
            $this->cell($from['name'] ?? ''),
            $this->cell($from['document'] ?? ''),
            $this->cell($from['phone'] ?? ''),
            $this->cell($from['postal_code'] ?? ''),
            $this->cell($from['address'] ?? ''),
            $this->cell($from['number'] ?? ''),
            $this->cell($from['complement'] ?? ''),
            $this->cell($from['district'] ?? ''),
            $this->cell($from['city'] ?? ''),
            $this->cell($from['state'] ?? ''),
            $this->cell($to['name'] ?? ''),
            $this->cell($to['document'] ?? ''),
            $this->cell($to['email'] ?? ''),
            $this->cell($to['phone'] ?? ''),
            $this->cell($to['postal_code'] ?? ''),
            $this->cell($to['address'] ?? ''),
            $this->cell($to['number'] ?? ''),
            $this->cell($to['complement'] ?? ''),
            $this->cell($to['district'] ?? ''),
            $this->cell($to['city'] ?? ''),
            $this->cell($to['state'] ?? ''),
        ]);
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $s = is_scalar($value) ? (string) $value : '';
        $s = str_replace(["\t", "\r", "\n"], ' ', $s);

        return trim($s);
    }
}
