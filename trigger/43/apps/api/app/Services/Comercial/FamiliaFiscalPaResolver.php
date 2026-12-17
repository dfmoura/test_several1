<?php

namespace App\Services\Comercial;

use App\Models\Empresa;
use App\Models\Produto;

/**
 * Família fiscal de saída (PA-ETQ) a partir do substrato do ORC.
 * MP-FLM → PA-ETQ-001 (filme/BOPP) · MP-PAP → PA-ETQ-002 (papel).
 * Norma: ADR_PRODUCAO_PED_OP_ESTOQUE · estudo 32 CADASTRO_PRODUTOS_VENDA.
 */
final class FamiliaFiscalPaResolver
{
    public const CODIGO_FILME = 'PA-ETQ-001';

    public const CODIGO_PAPEL = 'PA-ETQ-002';

    public const GRUPO_MP_FILME = 'MP-FLM';

    public const GRUPO_MP_PAPEL = 'MP-PAP';

    /**
     * @param  array<string, mixed>  $input  Snapshot ORC / especificação do item (papel_produto_id)
     */
    public function resolver(Empresa $empresa, array $input = []): ?Produto
    {
        $alvo = $this->codigoAlvoPorSubstrato($empresa, $input);
        if ($alvo !== null) {
            $pa = $this->paAtivoPorCodigo($empresa, $alvo);
            if ($pa !== null) {
                return $pa;
            }
        }

        return $this->primeiroPaEtq($empresa);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function codigoAlvoPorSubstrato(Empresa $empresa, array $input): ?string
    {
        $papelId = (int) ($input['papel_produto_id'] ?? 0);
        if ($papelId < 1) {
            return null;
        }

        $mp = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->whereKey($papelId)
            ->where('familia', 'MP')
            ->where('situacao', 'ATIVO')
            ->first();

        if ($mp === null) {
            return null;
        }

        $grupo = strtoupper(trim((string) ($mp->grupoCatalogo?->codigo ?? $mp->grupo ?? '')));

        return match ($grupo) {
            self::GRUPO_MP_FILME => self::CODIGO_FILME,
            self::GRUPO_MP_PAPEL => self::CODIGO_PAPEL,
            default => null,
        };
    }

    private function paAtivoPorCodigo(Empresa $empresa, string $codigo): ?Produto
    {
        return Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('codigo', $codigo)
            ->where('situacao', 'ATIVO')
            ->first();
    }

    private function primeiroPaEtq(Empresa $empresa): ?Produto
    {
        return Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('codigo', 'like', 'PA-ETQ%')
            ->where('situacao', 'ATIVO')
            ->orderBy('codigo')
            ->first();
    }
}
