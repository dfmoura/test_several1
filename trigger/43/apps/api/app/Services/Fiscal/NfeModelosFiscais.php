<?php

namespace App\Services\Fiscal;

use App\Models\OrdemProducao;
use App\Models\PedidoItem;
use App\Support\ModelosComposicao;
use App\Support\PadraoDecimal;

/**
 * Quantidades por modelo para expandir a NF-e (não o FAT).
 *
 * Prioridade: resultado_modelos da OP concluída do item → composição do PED.
 * Sem fallback em snapshot.readequacao (grão do PED; sobrescrito por outro item/OS).
 *
 * @see docs/ADR_NFE_ITENS_POR_MODELO.md
 */
final class NfeModelosFiscais
{
    /**
     * @return list<array{ordem: int, nome: string, qtde: string}>
     */
    public static function doPedidoItem(?PedidoItem $item, string $qtdeLinha): array
    {
        if (! $item instanceof PedidoItem) {
            return [];
        }

        $qtdeLinha = PadraoDecimal::roundHalfUp($qtdeLinha, PadraoDecimal::SCALE_QTY);
        if (bccomp($qtdeLinha, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return [];
        }

        $item->loadMissing(['ordensProducao']);

        $resultadoOp = self::resultadoOpConcluida($item);
        if ($resultadoOp !== null) {
            // OP é canônica: 0/1/N modelos com boa > 0. Não reinventar pela composição.
            return self::deResultadoModelos($resultadoOp);
        }

        return self::daComposicao($item, $qtdeLinha);
    }

    public static function itemTemMultiplosModelos(?PedidoItem $item): bool
    {
        if (! $item instanceof PedidoItem) {
            return false;
        }
        $espec = is_array($item->especificacao) ? $item->especificacao : [];
        $comp = $espec['modelos_composicao'] ?? null;
        if (! is_array($comp)) {
            return false;
        }
        $n = 0;
        foreach ($comp as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (trim((string) ($row['nome'] ?? '')) !== '') {
                $n++;
            }
        }

        return $n >= 2;
    }

    /**
     * @return list<array<string, mixed>>|null  null = OP sem resultado_modelos
     */
    private static function resultadoOpConcluida(PedidoItem $item): ?array
    {
        $ops = $item->ordensProducao;
        if ($ops === null || $ops->isEmpty()) {
            return null;
        }
        $op = $ops
            ->filter(fn ($o) => $o instanceof OrdemProducao
                && $o->status === OrdemProducao::STATUS_CONCLUIDA)
            ->sortByDesc(fn (OrdemProducao $o) => (int) $o->id)
            ->first();

        if (! $op instanceof OrdemProducao) {
            return null;
        }
        if (! is_array($op->resultado_modelos) || $op->resultado_modelos === []) {
            return null;
        }

        return $op->resultado_modelos;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{ordem: int, nome: string, qtde: string}>
     */
    private static function deResultadoModelos(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $boa = PadraoDecimal::parseStrict(
                (string) ($row['qtde_boa'] ?? $row['qtde'] ?? ''),
                PadraoDecimal::SCALE_QTY
            );
            if ($boa === null || bccomp($boa, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                continue;
            }
            $ordem = (int) ($row['ordem'] ?? (count($out) + 1));
            $nome = trim((string) ($row['nome'] ?? ''));
            if ($nome === '') {
                $nome = 'Modelo '.$ordem;
            }
            $out[] = [
                'ordem' => $ordem > 0 ? $ordem : count($out) + 1,
                'nome' => $nome,
                'qtde' => PadraoDecimal::roundHalfUp($boa, PadraoDecimal::SCALE_QTY),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{ordem: int, nome: string, qtde: string}>
     */
    private static function daComposicao(PedidoItem $item, string $qtdeLinha): array
    {
        $espec = is_array($item->especificacao) ? $item->especificacao : [];
        $comp = $espec['modelos_composicao'] ?? null;
        if (! is_array($comp) || $comp === []) {
            return [];
        }

        $compNorm = [];
        foreach (array_values($comp) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $nome = trim((string) ($row['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $compNorm[] = [
                'ordem' => (int) ($row['ordem'] ?? $i + 1),
                'nome' => $nome,
                'percentual' => (float) ($row['percentual'] ?? 0),
                'valor_arte' => (float) ($row['valor_arte'] ?? 0),
            ];
        }
        if (count($compNorm) < 2) {
            return [];
        }

        $semPct = true;
        foreach ($compNorm as $row) {
            if (($row['percentual'] ?? 0) > 0) {
                $semPct = false;
                break;
            }
        }
        if ($semPct) {
            $n = count($compNorm);
            foreach ($compNorm as $i => $_) {
                $compNorm[$i]['percentual'] = round(100.0 / $n, 4);
            }
            $compNorm[$n - 1]['percentual'] = round(
                100.0 - array_sum(array_column(array_slice($compNorm, 0, $n - 1), 'percentual')),
                4
            );
        }

        $totalInt = (int) floor((float) $qtdeLinha);
        $faixaIdx = array_key_exists('faixa_index', $espec) && $espec['faixa_index'] !== null
            ? (int) $espec['faixa_index']
            : 0;
        $matriz = is_array($espec['modelos_composicao_quantidades'] ?? null)
            ? $espec['modelos_composicao_quantidades']
            : null;
        $aloc = ModelosComposicao::alocarQuantidadesFaixa($totalInt, $compNorm, $matriz, $faixaIdx);
        $out = [];
        foreach ($aloc as $row) {
            $q = PadraoDecimal::roundHalfUp((string) ($row['quantidade'] ?? 0), PadraoDecimal::SCALE_QTY);
            if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                continue;
            }
            $out[] = [
                'ordem' => (int) ($row['ordem'] ?? (count($out) + 1)),
                'nome' => (string) ($row['nome'] ?? 'Modelo'),
                'qtde' => $q,
            ];
        }

        return count($out) >= 2 ? $out : [];
    }
}
