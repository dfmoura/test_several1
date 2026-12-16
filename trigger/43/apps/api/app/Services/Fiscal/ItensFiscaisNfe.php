<?php

namespace App\Services\Fiscal;

use App\Models\FaturamentoItem;
use App\Support\PadraoDecimal;
use InvalidArgumentException;

/**
 * NF-e descreve o PA/REV. Matriz/clichê, faca e arte ficam no FAT e entram no unitário do acabado.
 * Após consolidar, PA com N≥2 modelos vira N `det` — ADR_NFE_ITENS_POR_MODELO.
 */
final class ItensFiscaisNfe
{
    /**
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    public static function consolidar(array $linhas): array
    {
        $setup = '0.00';
        $mercadorias = [];
        $outros = [];
        foreach ($linhas as $linha) {
            if (! is_array($linha)) {
                continue;
            }
            $desc = (string) ($linha['descricao'] ?? '');
            $fam = isset($linha['familia_fiscal']) ? (string) $linha['familia_fiscal'] : null;
            $valor = PadraoDecimal::roundHalfUp((string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY);
            if (FaturamentoItem::eLinhaDeSetup($desc)) {
                $setup = PadraoDecimal::roundHalfUp(
                    bcadd($setup, $valor, PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );
                continue;
            }
            if (FaturamentoItem::eLinhaDeEstoque($desc, $fam)) {
                $mercadorias[] = self::comDescricaoDoPa($linha);
                continue;
            }
            $outros[] = $linha;
        }

        if ($mercadorias === []) {
            return $outros;
        }

        if (bccomp($setup, '0', PadraoDecimal::SCALE_MONEY) > 0) {
            $mercadorias = self::incorporarSetup($mercadorias, $setup);
        }

        return array_values(array_merge($mercadorias, $outros));
    }

    /**
     * Um `det` por modelo (mesmo cProd). Sem N≥2 artes → linha intacta.
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    public static function expandirPorModelo(array $linhas): array
    {
        $out = [];
        foreach ($linhas as $linha) {
            if (! is_array($linha)) {
                continue;
            }
            $fam = isset($linha['familia_fiscal']) ? (string) $linha['familia_fiscal'] : null;
            $modelos = $linha['modelos_fiscais'] ?? null;
            if (
                ! NfePaQtdeModalidade::ehFamiliaPa($fam)
                || ! is_array($modelos)
                || count($modelos) < 2
            ) {
                unset($linha['modelos_fiscais']);
                $out[] = $linha;
                continue;
            }

            $qtdeLinha = PadraoDecimal::roundHalfUp((string) ($linha['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
            $soma = '0';
            $validos = [];
            foreach ($modelos as $m) {
                if (! is_array($m)) {
                    continue;
                }
                $q = PadraoDecimal::roundHalfUp((string) ($m['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
                if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    continue;
                }
                $nome = trim((string) ($m['nome'] ?? ''));
                $ordem = (int) ($m['ordem'] ?? (count($validos) + 1));
                if ($nome === '') {
                    $nome = 'Modelo '.$ordem;
                }
                $validos[] = [
                    'ordem' => $ordem > 0 ? $ordem : count($validos) + 1,
                    'nome' => $nome,
                    'qtde' => $q,
                ];
                $soma = bcadd($soma, $q, PadraoDecimal::SCALE_QTY);
            }

            if (count($validos) < 2) {
                unset($linha['modelos_fiscais']);
                $out[] = $linha;
                continue;
            }

            $soma = PadraoDecimal::roundHalfUp($soma, PadraoDecimal::SCALE_QTY);
            if (bccomp($soma, $qtdeLinha, PadraoDecimal::SCALE_QTY) !== 0) {
                throw new InvalidArgumentException(
                    'Quantidades por modelo ('.$soma.') diferem da quantidade faturável ('.$qtdeLinha.'). Ajuste o fecho da OP ou a embalagem antes de emitir.'
                );
            }

            $valorTotal = PadraoDecimal::roundHalfUp((string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY);
            $restoValor = $valorTotal;
            $baseDesc = trim((string) ($linha['descricao_pedido'] ?? $linha['descricao'] ?? ''));
            $n = count($validos);
            foreach ($validos as $i => $m) {
                $ultimo = $i === $n - 1;
                if ($ultimo || bccomp($qtdeLinha, '0', PadraoDecimal::SCALE_QTY) === 0) {
                    $share = $restoValor;
                } else {
                    $share = PadraoDecimal::roundHalfUp(
                        bcmul(
                            $valorTotal,
                            bcdiv($m['qtde'], $qtdeLinha, 8),
                            PadraoDecimal::SCALE_MONEY + 4
                        ),
                        PadraoDecimal::SCALE_MONEY
                    );
                    if (bccomp($share, $restoValor, PadraoDecimal::SCALE_MONEY) > 0) {
                        $share = $restoValor;
                    }
                }
                $restoValor = PadraoDecimal::roundHalfUp(
                    bcsub($restoValor, $share, PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );

                // Nome do modelo primeiro: sobrevive ao truncamento de 120 chars do xProd.
                $descPedido = $baseDesc !== ''
                    ? $m['nome'].' · '.$baseDesc
                    : $m['nome'];
                $filho = $linha;
                unset($filho['modelos_fiscais']);
                $filho['modelo_ordem'] = $m['ordem'];
                $filho['modelo_nome'] = $m['nome'];
                $filho['qtde'] = $m['qtde'];
                $filho['valor'] = $share;
                $filho['descricao_pedido'] = $descPedido;
                $filho['descricao'] = NfeItemTexto::xProd(
                    is_object($linha['produto'] ?? null)
                        ? trim((string) ($linha['produto']->descricao_fiscal ?? ''))
                        : '',
                    $descPedido,
                    is_object($linha['produto'] ?? null)
                        ? (string) ($linha['produto']->codigo ?? '')
                        : null
                );
                if (bccomp($m['qtde'], '0', PadraoDecimal::SCALE_QTY) > 0) {
                    $filho['preco_unitario'] = PadraoDecimal::roundHalfUp(
                        bcdiv($share, $m['qtde'], PadraoDecimal::SCALE_NF_UNIT + 4),
                        PadraoDecimal::SCALE_NF_UNIT
                    );
                }
                $out[] = $filho;
            }
        }

        return $out;
    }

    public static function temSetup(array $linhas): bool
    {
        foreach ($linhas as $linha) {
            if (is_array($linha) && FaturamentoItem::eLinhaDeSetup((string) ($linha['descricao'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $linha
     * @return array<string, mixed>
     */
    private static function comDescricaoDoPa(array $linha): array
    {
        $produto = $linha['produto'] ?? null;
        $fiscal = is_object($produto) ? trim((string) ($produto->descricao_fiscal ?? '')) : '';
        $codigo = is_object($produto) ? (string) ($produto->codigo ?? '') : null;
        $linha['descricao_pedido'] = (string) ($linha['descricao'] ?? '');
        $xProd = NfeItemTexto::xProd($fiscal, $linha['descricao_pedido'], $codigo);
        if ($xProd !== '') {
            $linha['descricao'] = $xProd;
        }

        return $linha;
    }

    /**
     * @param  list<array<string, mixed>>  $mercadorias
     * @return list<array<string, mixed>>
     */
    private static function incorporarSetup(array $mercadorias, string $setup): array
    {
        $base = '0.00';
        foreach ($mercadorias as $linha) {
            $base = bcadd($base, (string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY + 2);
        }
        $base = PadraoDecimal::roundHalfUp($base, PadraoDecimal::SCALE_MONEY);
        $resto = $setup;
        $n = count($mercadorias);
        foreach ($mercadorias as $i => $linha) {
            $ultimo = $i === $n - 1;
            if ($ultimo || bccomp($base, '0', PadraoDecimal::SCALE_MONEY) === 0) {
                $share = $resto;
            } else {
                $peso = (string) ($linha['valor'] ?? '0');
                $share = PadraoDecimal::roundHalfUp(
                    bcmul($setup, bcdiv($peso, $base, 8), PadraoDecimal::SCALE_MONEY + 4),
                    PadraoDecimal::SCALE_MONEY
                );
                if (bccomp($share, $resto, PadraoDecimal::SCALE_MONEY) > 0) {
                    $share = $resto;
                }
            }
            $resto = PadraoDecimal::roundHalfUp(
                bcsub($resto, $share, PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
            $valor = PadraoDecimal::roundHalfUp(
                bcadd((string) ($linha['valor'] ?? '0'), $share, PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
            $qtde = PadraoDecimal::roundHalfUp((string) ($linha['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
            $linha['valor'] = $valor;
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) > 0) {
                $linha['preco_unitario'] = PadraoDecimal::roundHalfUp(
                    bcdiv($valor, $qtde, PadraoDecimal::SCALE_NF_UNIT + 4),
                    PadraoDecimal::SCALE_NF_UNIT
                );
            }
            $mercadorias[$i] = $linha;
        }

        return $mercadorias;
    }

    /**
     * Rateia desconto incondicionado nas linhas fiscais (após consolidar).
     * Mantém `valor` = vProd; grava `valor_desconto` por linha (resto na última).
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    public static function aplicarDescontoDocumento(array $linhas, string $desconto): array
    {
        $desconto = PadraoDecimal::roundHalfUp($desconto, PadraoDecimal::SCALE_MONEY);
        if ($linhas === [] || bccomp($desconto, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            return array_map(static function (array $linha): array {
                $linha['valor_desconto'] = PadraoDecimal::roundHalfUp(
                    (string) ($linha['valor_desconto'] ?? '0'),
                    PadraoDecimal::SCALE_MONEY
                );

                return $linha;
            }, $linhas);
        }

        $base = '0.00';
        foreach ($linhas as $linha) {
            $base = bcadd($base, (string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY + 2);
        }
        $base = PadraoDecimal::roundHalfUp($base, PadraoDecimal::SCALE_MONEY);
        if (bccomp($desconto, $base, PadraoDecimal::SCALE_MONEY) > 0) {
            $desconto = $base;
        }

        $resto = $desconto;
        $n = count($linhas);
        foreach ($linhas as $i => $linha) {
            $ultimo = $i === $n - 1;
            if ($ultimo || bccomp($base, '0', PadraoDecimal::SCALE_MONEY) === 0) {
                $share = $resto;
            } else {
                $peso = (string) ($linha['valor'] ?? '0');
                $share = PadraoDecimal::roundHalfUp(
                    bcmul($desconto, bcdiv($peso, $base, 8), PadraoDecimal::SCALE_MONEY + 4),
                    PadraoDecimal::SCALE_MONEY
                );
                if (bccomp($share, $resto, PadraoDecimal::SCALE_MONEY) > 0) {
                    $share = $resto;
                }
            }
            $resto = PadraoDecimal::roundHalfUp(
                bcsub($resto, $share, PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
            $linha['valor_desconto'] = $share;
            $linhas[$i] = $linha;
        }

        return $linhas;
    }
}
