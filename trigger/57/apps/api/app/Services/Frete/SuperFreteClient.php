<?php

namespace App\Services\Frete;

/**
 * Porta SuperFrete (ADR-017) — cotar, criar, pagar e imprimir etiqueta.
 *
 * @phpstan-type QuoteOption array{
 *   id: int,
 *   name: string,
 *   price: float,
 *   delivery_time: int|null,
 *   company_name: string,
 *   packages: list<array{height: float, width: float, length: float, weight: float}>
 * }
 */
interface SuperFreteClient
{
    /**
     * @param  array{
     *   from_postal_code: string,
     *   to_postal_code: string,
     *   services?: string,
     *   products: list<array{quantity: int, height: float, width: float, length: float, weight: float}>,
     *   insurance_value?: float
     * }  $input
     * @return list<QuoteOption>
     */
    public function cotar(array $input): array;

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: string, price: float, status: string}
     */
    public function criarEtiqueta(array $payload): array;

    /**
     * @param  list<string>  $ids
     * @return array{ok: bool, status?: string, tracking?: ?string, print_url?: string, price?: ?float}
     */
    public function pagarEtiquetas(array $ids): array;

    /**
     * @param  list<string>  $ids
     * @return array{url: string}
     */
    public function imprimirEtiquetas(array $ids): array;

    /**
     * @return array{id: string, status: string, tracking: string|null, price: float|null}
     */
    public function consultarPedido(string $id): array;

    /**
     * Conta dona do token (saldo + limite de etiquetas aguardando postagem).
     *
     * @return array{
     *   id: string,
     *   balance: float|null,
     *   shipments: int|null,
     *   shipments_available: int|null
     * }
     */
    public function consultarConta(): array;

    /**
     * Lista pedidos/etiquetas da conta (GET /api/v0/me/orders).
     *
     * @param  array{
     *   status?: string|null,
     *   q?: string|null,
     *   page?: int,
     *   per_page?: int,
     *   sort_by?: string,
     *   order?: string
     * }  $filtros
     * @return array{
     *   data: list<array<string, mixed>>,
     *   meta: array{page: int, per_page: int, total: int, last_page: int}
     * }
     */
    public function listarPedidos(array $filtros = []): array;
}
