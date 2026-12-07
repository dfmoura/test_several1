<?php

namespace App\Services\Estoque;

use App\Models\EstoqueMovimento;
use App\Models\EstoqueSaldo;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Único escritor de saldo (ADR-006).
 */
final class EstoqueMovimentoService
{
    /**
     * @return array{movimento: EstoqueMovimento, saldo: EstoqueSaldo}
     */
    public function entradaCompra(
        Produto $produto,
        string $qtdeComercial,
        string $custoUnitarioComercial,
        ?int $documentoEntradaId,
        ?int $nItem,
        User $user,
        ?string $observacao = null,
    ): array {
        if (! $produto->estoqueavel) {
            throw ValidationException::withMessages([
                'produto' => 'Produto não estoqueável — não gera MOV.',
            ]);
        }

        $fator = (string) ($produto->fator_conversao ?: '1');
        $qtdeInterna = $this->mul($qtdeComercial, $fator);
        $custoInterno = $this->div($custoUnitarioComercial, $fator);

        if ($this->cmp($qtdeInterna, '0') <= 0) {
            throw ValidationException::withMessages(['qtde' => 'Quantidade deve ser positiva.']);
        }

        return DB::transaction(function () use (
            $produto, $qtdeInterna, $custoInterno, $documentoEntradaId, $nItem, $user, $observacao
        ) {
            if ($documentoEntradaId && $nItem !== null) {
                $dup = EstoqueMovimento::query()
                    ->where('documento_entrada_id', $documentoEntradaId)
                    ->where('n_item', $nItem)
                    ->lockForUpdate()
                    ->exists();
                if ($dup) {
                    throw ValidationException::withMessages([
                        'documento' => 'MOV já existe para este item do documento (idempotência).',
                    ]);
                }
            }

            $saldo = EstoqueSaldo::query()
                ->where('produto_id', $produto->id)
                ->lockForUpdate()
                ->first();

            if (! $saldo) {
                $saldo = EstoqueSaldo::query()->create([
                    'produto_id' => $produto->id,
                    'qtde' => '0',
                    'custo_medio' => '0',
                ]);
                $saldo = EstoqueSaldo::query()->where('id', $saldo->id)->lockForUpdate()->firstOrFail();
            }

            $qtdeAntes = (string) $saldo->qtde;
            $custoAntes = (string) $saldo->custo_medio;
            $qtdeDepois = $this->add($qtdeAntes, $qtdeInterna);
            $custoMedio = $this->cmp($qtdeDepois, '0') <= 0
                ? '0'
                : $this->div(
                    $this->add(
                        $this->mul($qtdeAntes, $custoAntes),
                        $this->mul($qtdeInterna, $custoInterno),
                    ),
                    $qtdeDepois,
                );

            $saldo->qtde = $qtdeDepois;
            $saldo->custo_medio = $custoMedio;
            $saldo->save();

            $mov = EstoqueMovimento::query()->create([
                'codigo' => $this->nextCodigo(),
                'tipo' => 'ENTRADA_COMPRA',
                'produto_id' => $produto->id,
                'qtde' => $qtdeInterna,
                'custo_unitario' => $custoInterno,
                'documento_entrada_id' => $documentoEntradaId,
                'n_item' => $nItem,
                'observacao' => $observacao,
                'created_by' => $user->id,
            ]);

            return ['movimento' => $mov, 'saldo' => $saldo->fresh()];
        });
    }

    /**
     * Baixa de estoque na autorização oficial da NF-e (ADR-009).
     *
     * @return array{movimento: EstoqueMovimento, saldo: EstoqueSaldo}
     */
    public function saidaVenda(
        Produto $produto,
        string $qtdeComercial,
        int $documentoFiscalSaidaId,
        int $nItem,
        User $user,
        ?string $observacao = null,
    ): array {
        if (! $produto->estoqueavel) {
            throw ValidationException::withMessages([
                'produto' => 'Produto não estoqueável — não gera MOV.',
            ]);
        }

        $fator = (string) ($produto->fator_conversao ?: '1');
        $qtdeInterna = $this->mul($qtdeComercial, $fator);

        if ($this->cmp($qtdeInterna, '0') <= 0) {
            throw ValidationException::withMessages(['qtde' => 'Quantidade deve ser positiva.']);
        }

        return DB::transaction(function () use (
            $produto, $qtdeInterna, $documentoFiscalSaidaId, $nItem, $user, $observacao
        ) {
            $dup = EstoqueMovimento::query()
                ->where('documento_fiscal_saida_id', $documentoFiscalSaidaId)
                ->where('n_item', $nItem)
                ->where('tipo', 'SAIDA_VENDA')
                ->lockForUpdate()
                ->first();
            if ($dup) {
                $saldo = EstoqueSaldo::query()->where('produto_id', $produto->id)->firstOrFail();

                return ['movimento' => $dup, 'saldo' => $saldo];
            }

            $saldo = EstoqueSaldo::query()
                ->where('produto_id', $produto->id)
                ->lockForUpdate()
                ->first();

            if (! $saldo) {
                throw ValidationException::withMessages([
                    'estoque' => 'Sem saldo para baixar o SKU '.$produto->codigo.'.',
                ]);
            }

            $qtdeAntes = (string) $saldo->qtde;
            if ($this->cmp($qtdeAntes, $qtdeInterna) < 0) {
                throw ValidationException::withMessages([
                    'estoque' => "Saldo insuficiente em {$produto->codigo} (tem {$qtdeAntes}, precisa {$qtdeInterna}).",
                ]);
            }

            $qtdeDepois = $this->add($qtdeAntes, $this->mul($qtdeInterna, '-1'));
            $custoUnit = (string) $saldo->custo_medio;
            $saldo->qtde = $qtdeDepois;
            if ($this->cmp($qtdeDepois, '0') <= 0) {
                $saldo->custo_medio = '0';
            }
            $saldo->save();

            $mov = EstoqueMovimento::query()->create([
                'codigo' => $this->nextCodigo(),
                'tipo' => 'SAIDA_VENDA',
                'produto_id' => $produto->id,
                'qtde' => $this->mul($qtdeInterna, '-1'),
                'custo_unitario' => $custoUnit,
                'documento_fiscal_saida_id' => $documentoFiscalSaidaId,
                'n_item' => $nItem,
                'observacao' => $observacao,
                'created_by' => $user->id,
            ]);

            return ['movimento' => $mov, 'saldo' => $saldo->fresh()];
        });
    }

    /**
     * Entrada/saída manual via MOV AJUSTE (padrão 43 lite — sem SoD/bobina).
     * Nunca atualiza saldo fora deste writer (ADR-006).
     *
     * @param  'entrada'|'saida'  $sentido
     * @return array{movimento: EstoqueMovimento, saldo: EstoqueSaldo}
     */
    public function ajusteManual(
        Produto $produto,
        string $sentido,
        string $qtdeComercial,
        User $user,
        ?string $custoUnitarioComercial = null,
        ?string $motivo = null,
        ?string $observacao = null,
    ): array {
        if (! $produto->estoqueavel) {
            throw ValidationException::withMessages([
                'produto' => 'Produto não estoqueável — não gera MOV.',
            ]);
        }
        if (! $produto->ativo) {
            throw ValidationException::withMessages([
                'produto' => 'Produto inativo.',
            ]);
        }

        $sentido = strtolower(trim($sentido));
        if (! in_array($sentido, ['entrada', 'saida'], true)) {
            throw ValidationException::withMessages([
                'sentido' => 'Use entrada ou saida.',
            ]);
        }

        $fator = (string) ($produto->fator_conversao ?: '1');
        $qtdeInterna = $this->mul($qtdeComercial, $fator);
        if ($this->cmp($qtdeInterna, '0') <= 0) {
            throw ValidationException::withMessages(['qtde' => 'Quantidade deve ser positiva.']);
        }

        $motivo = trim((string) ($motivo ?: 'MANUAL'));
        $obsParts = ['AJUSTE '.$sentido, $motivo];
        if ($observacao !== null && trim($observacao) !== '') {
            $obsParts[] = trim($observacao);
        }
        $obs = substr(implode(' · ', $obsParts), 0, 255);

        return DB::transaction(function () use (
            $produto, $sentido, $qtdeInterna, $fator, $custoUnitarioComercial, $user, $obs
        ) {
            $saldo = EstoqueSaldo::query()
                ->where('produto_id', $produto->id)
                ->lockForUpdate()
                ->first();

            if (! $saldo) {
                $saldo = EstoqueSaldo::query()->create([
                    'produto_id' => $produto->id,
                    'qtde' => '0',
                    'custo_medio' => '0',
                ]);
                $saldo = EstoqueSaldo::query()->where('id', $saldo->id)->lockForUpdate()->firstOrFail();
            }

            $qtdeAntes = (string) $saldo->qtde;
            $custoAntes = (string) $saldo->custo_medio;

            if ($sentido === 'entrada') {
                $custoInformado = $custoUnitarioComercial !== null && $custoUnitarioComercial !== ''
                    ? (string) $custoUnitarioComercial
                    : '0';
                $custoInterno = $this->div($custoInformado, $fator);
                if ($this->cmp($custoInterno, '0') < 0) {
                    throw ValidationException::withMessages(['custo_unitario' => 'Custo não pode ser negativo.']);
                }

                $qtdeDepois = $this->add($qtdeAntes, $qtdeInterna);
                $custoMedio = $this->cmp($qtdeDepois, '0') <= 0
                    ? '0'
                    : $this->div(
                        $this->add(
                            $this->mul($qtdeAntes, $custoAntes),
                            $this->mul($qtdeInterna, $custoInterno),
                        ),
                        $qtdeDepois,
                    );

                $saldo->qtde = $qtdeDepois;
                $saldo->custo_medio = $custoMedio;
                $saldo->save();

                $mov = EstoqueMovimento::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'tipo' => 'AJUSTE',
                    'produto_id' => $produto->id,
                    'qtde' => $qtdeInterna,
                    'custo_unitario' => $custoInterno,
                    'observacao' => $obs,
                    'created_by' => $user->id,
                ]);

                return ['movimento' => $mov, 'saldo' => $saldo->fresh()];
            }

            // saida
            if ($this->cmp($qtdeAntes, $qtdeInterna) < 0) {
                throw ValidationException::withMessages([
                    'estoque' => "Saldo insuficiente em {$produto->codigo} (tem {$qtdeAntes}, precisa {$qtdeInterna}).",
                ]);
            }

            $qtdeDepois = $this->add($qtdeAntes, $this->mul($qtdeInterna, '-1'));
            $custoUnit = $custoAntes;
            $saldo->qtde = $qtdeDepois;
            if ($this->cmp($qtdeDepois, '0') <= 0) {
                $saldo->custo_medio = '0';
            }
            $saldo->save();

            $mov = EstoqueMovimento::query()->create([
                'codigo' => $this->nextCodigo(),
                'tipo' => 'AJUSTE',
                'produto_id' => $produto->id,
                'qtde' => $this->mul($qtdeInterna, '-1'),
                'custo_unitario' => $custoUnit,
                'observacao' => $obs,
                'created_by' => $user->id,
            ]);

            return ['movimento' => $mov, 'saldo' => $saldo->fresh()];
        });
    }

    /**
     * Devolve estoque após cancelamento da NF-e (ADR_014). Idempotente por DFS+item.
     *
     * @return list<array{codigo: string, produto_id: int, qtde: string, saldo: string}>
     */
    public function estornaSaidaVendaSeHouver(int $documentoFiscalSaidaId, User $user, ?string $observacao = null): array
    {
        return DB::transaction(function () use ($documentoFiscalSaidaId, $user, $observacao) {
            $saidas = EstoqueMovimento::query()
                ->where('documento_fiscal_saida_id', $documentoFiscalSaidaId)
                ->where('tipo', 'SAIDA_VENDA')
                ->orderBy('n_item')
                ->lockForUpdate()
                ->get();

            $out = [];
            foreach ($saidas as $saida) {
                $ja = EstoqueMovimento::query()
                    ->where('documento_fiscal_saida_id', $documentoFiscalSaidaId)
                    ->where('n_item', $saida->n_item)
                    ->where('tipo', 'ESTORNO_SAIDA_VENDA')
                    ->lockForUpdate()
                    ->exists();
                if ($ja) {
                    continue;
                }

                $qtdeAbs = ltrim((string) $saida->qtde, '-');
                if ($this->cmp($qtdeAbs, '0') <= 0) {
                    continue;
                }

                $saldo = EstoqueSaldo::query()
                    ->where('produto_id', $saida->produto_id)
                    ->lockForUpdate()
                    ->first();
                if (! $saldo) {
                    $saldo = EstoqueSaldo::query()->create([
                        'produto_id' => $saida->produto_id,
                        'qtde' => '0',
                        'custo_medio' => '0',
                    ]);
                    $saldo = EstoqueSaldo::query()->where('id', $saldo->id)->lockForUpdate()->firstOrFail();
                }

                $qtdeAntes = (string) $saldo->qtde;
                $custoAntes = (string) $saldo->custo_medio;
                $custoUnit = (string) ($saida->custo_unitario ?: $custoAntes);
                $qtdeDepois = $this->add($qtdeAntes, $qtdeAbs);
                $custoMedio = $this->cmp($qtdeDepois, '0') <= 0
                    ? '0'
                    : $this->div(
                        $this->add(
                            $this->mul($qtdeAntes, $custoAntes),
                            $this->mul($qtdeAbs, $custoUnit),
                        ),
                        $qtdeDepois,
                    );

                $saldo->qtde = $qtdeDepois;
                $saldo->custo_medio = $custoMedio;
                $saldo->save();

                $mov = EstoqueMovimento::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'tipo' => 'ESTORNO_SAIDA_VENDA',
                    'produto_id' => $saida->produto_id,
                    'qtde' => $qtdeAbs,
                    'custo_unitario' => $custoUnit,
                    'documento_fiscal_saida_id' => $documentoFiscalSaidaId,
                    'n_item' => $saida->n_item,
                    'observacao' => $observacao ?: ('Estorno SAIDA_VENDA — NF-e cancelada'),
                    'created_by' => $user->id,
                ]);

                $out[] = [
                    'codigo' => $mov->codigo,
                    'produto_id' => (int) $saida->produto_id,
                    'qtde' => (string) $mov->qtde,
                    'saldo' => (string) $saldo->fresh()->qtde,
                ];
            }

            return $out;
        });
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'movimento',
            'MOV-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('estoque_movimentos'),
        );
    }

    private function add(string $a, string $b): string
    {
        return bcadd($a, $b, 6);
    }

    private function mul(string $a, string $b): string
    {
        return bcmul($a, $b, 6);
    }

    private function div(string $a, string $b): string
    {
        if ($this->cmp($b, '0') === 0) {
            return '0';
        }

        return bcdiv($a, $b, 6);
    }

    private function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, 6);
    }
}
