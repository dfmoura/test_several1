<?php

namespace App\Services\Cobranca;

/**
 * Porta Inter Cobrança Bolepix (ADR-018) — emitir e consultar status.
 *
 * @see https://developers.inter.co/references/cobranca-bolepix
 * @see https://developers.inter.co/references/token
 */
interface InterCobrancaClient
{
    /**
     * @param  array{
     *   seu_numero: string,
     *   valor: string,
     *   vencimento: string,
     *   pagador: array{
     *     cpf_cnpj: string,
     *     nome: string,
     *     email?: ?string,
     *     endereco?: ?string,
     *     numero?: ?string,
     *     bairro?: ?string,
     *     cidade?: ?string,
     *     uf?: ?string,
     *     cep?: ?string
     *   },
     *   mensagem?: ?string
     * }  $input
     * @return array{
     *   codigo_solicitacao: string,
     *   txid: string,
     *   pix_copia_cola: string,
     *   linha_digitavel: string,
     *   qr_url: ?string,
     *   status: string,
     *   raw: array<string, mixed>
     * }
     */
    public function emitirBolepix(array $input): array;

    /**
     * @return array{status: string, pago: bool, raw: array<string, mixed>}
     */
    public function consultar(string $codigoSolicitacao): array;

    /**
     * Só sandbox/fake — marca cobrança como paga para lab.
     *
     * @return array{status: string, pago: bool, raw: array<string, mixed>}
     */
    public function simularPagamento(string $codigoSolicitacao): array;
}
