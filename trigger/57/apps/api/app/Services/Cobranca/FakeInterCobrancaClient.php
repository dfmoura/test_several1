<?php

namespace App\Services\Cobranca;

/**
 * Lab/testes sem rede — espelha forma Bolepix para o checkout.
 */
final class FakeInterCobrancaClient implements InterCobrancaClient
{
    /** @var array<string, array{status: string, input: array<string, mixed>, out: array<string, mixed>}> */
    private static array $store = [];

    public function emitirBolepix(array $input): array
    {
        $codigo = 'FAKE-'.strtoupper(bin2hex(random_bytes(8)));
        $txid = 'TX'.strtoupper(bin2hex(random_bytes(10)));
        $valor = (string) ($input['valor'] ?? '0.00');
        $linha = '23793.38128 60000.000003 00000.000400 1 '.str_pad(
            (string) ((int) round(((float) $valor) * 100)),
            10,
            '0',
            STR_PAD_LEFT
        );
        $pix = '00020126580014br.gov.bcb.pix0136'.strtolower($txid).'520400005303986540'
            .strlen(number_format((float) $valor, 2, '.', '')).number_format((float) $valor, 2, '.', '')
            .'5802BR5925LITERP FAKE COBRANCA6009SAO PAULO62070503***6304ABCD';

        $out = [
            'codigo_solicitacao' => $codigo,
            'txid' => $txid,
            'pix_copia_cola' => $pix,
            'linha_digitavel' => $linha,
            'qr_url' => null,
            'status' => 'A_RECEBER',
            'raw' => [
                'driver' => 'fake',
                'seu_numero' => $input['seu_numero'] ?? null,
                'valor' => $valor,
            ],
        ];

        self::$store[$codigo] = [
            'status' => 'A_RECEBER',
            'input' => $input,
            'out' => $out,
        ];

        return $out;
    }

    public function consultar(string $codigoSolicitacao): array
    {
        $row = self::$store[$codigoSolicitacao] ?? null;
        if (! $row) {
            return ['status' => 'NAO_ENCONTRADO', 'pago' => false, 'raw' => []];
        }

        $pago = $row['status'] === 'RECEBIDO';

        return [
            'status' => $row['status'],
            'pago' => $pago,
            'raw' => $row['out'],
        ];
    }

    public function simularPagamento(string $codigoSolicitacao): array
    {
        if (! isset(self::$store[$codigoSolicitacao])) {
            // Idempotente: cria stub pago se o código veio da venda.
            self::$store[$codigoSolicitacao] = [
                'status' => 'RECEBIDO',
                'input' => [],
                'out' => ['codigo_solicitacao' => $codigoSolicitacao],
            ];
        } else {
            self::$store[$codigoSolicitacao]['status'] = 'RECEBIDO';
        }

        return $this->consultar($codigoSolicitacao);
    }

    public static function reset(): void
    {
        self::$store = [];
    }
}
