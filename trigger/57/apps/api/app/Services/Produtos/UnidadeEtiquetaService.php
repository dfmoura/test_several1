<?php

namespace App\Services\Produtos;

use App\Models\EstoqueVolume;
use App\Models\Faturamento;
use App\Models\Produto;
use App\Models\User;
use App\Models\VendaItem;
use App\Services\Auditoria\AuditoriaService;
use App\Support\UnidadeEtiqueta;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mantém o SKU de etiquetas em UN (ADR_015). Só troca o rótulo da unidade:
 * saldos, custos, fator e quantidades não são tocados.
 */
final class UnidadeEtiquetaService
{
    public function __construct(
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * Chamado quando a entrada declara rolos: o saldo passa a ser contado em etiquetas.
     *
     * @return bool true se a unidade foi ajustada
     */
    public function normalizar(Produto $produto, ?User $user, string $origem): bool
    {
        if (! UnidadeEtiqueta::precisaNormalizar($produto)) {
            return false;
        }

        DB::transaction(function () use ($produto, $user, $origem) {
            $antes = [
                'unidade_comercial' => (string) $produto->unidade_comercial,
                'unidade_interna' => (string) $produto->unidade_interna,
            ];

            $produto->forceFill([
                'unidade_comercial' => UnidadeEtiqueta::PADRAO,
                'unidade_interna' => UnidadeEtiqueta::PADRAO,
            ])->save();

            $rotulos = $this->ajustarRotulosVolumes($produto, $antes['unidade_interna']);

            $this->auditoria->registrar(
                'produto.unidade_etiqueta',
                $user,
                'produto',
                (int) $produto->id,
                before: $antes,
                after: [
                    'unidade_comercial' => UnidadeEtiqueta::PADRAO,
                    'unidade_interna' => UnidadeEtiqueta::PADRAO,
                ],
                meta: ['codigo' => $produto->codigo, 'origem' => $origem, 'rolos_rotulo' => $rotulos],
            );
        });

        return true;
    }

    /**
     * @return list<Produto>
     */
    public function pendentes(): array
    {
        return Produto::query()
            ->whereIn('id', EstoqueVolume::query()->select('produto_id'))
            ->orderBy('id')
            ->get()
            ->filter(fn (Produto $p) => UnidadeEtiqueta::precisaNormalizar($p))
            ->values()
            ->all();
    }

    public function temRolos(int $produtoId): bool
    {
        return EstoqueVolume::query()->where('produto_id', $produtoId)->exists();
    }

    /**
     * Bloqueia emissão que declararia etiquetas com unidade de rolo.
     */
    public function assertEmissao(Faturamento $fat): void
    {
        $fat->loadMissing('venda.itens.produto');
        foreach ($fat->venda?->itens ?? [] as $item) {
            /** @var VendaItem $item */
            $produto = $item->produto;
            if (! $produto || ! UnidadeEtiqueta::ehRolo(UnidadeEtiqueta::daNfe($produto))) {
                continue;
            }
            if (! $this->temRolos((int) $produto->id)) {
                continue;
            }

            throw ValidationException::withMessages([
                'unidade' => "Produto {$produto->codigo} está com unidade {$produto->unidade_comercial}, "
                    .'mas a venda é contada em etiquetas. Ajuste a unidade do produto para UN antes de emitir a NF-e.',
            ]);
        }
    }

    private function ajustarRotulosVolumes(Produto $produto, string $unidadeAnterior): int
    {
        if (! UnidadeEtiqueta::ehRolo($unidadeAnterior)) {
            return 0;
        }

        $n = 0;
        $sufixo = ' '.$unidadeAnterior;
        EstoqueVolume::query()
            ->where('produto_id', $produto->id)
            ->where('observacao', 'like', 'Rolo %'.$sufixo)
            ->orderBy('id')
            ->each(function (EstoqueVolume $v) use ($sufixo, &$n) {
                $obs = (string) $v->observacao;
                if (! preg_match('/^Rolo [0-9.]+'.preg_quote($sufixo, '/').'$/', $obs)) {
                    return;
                }
                $v->observacao = substr($obs, 0, -strlen($sufixo)).' '.UnidadeEtiqueta::PADRAO;
                $v->save();
                $n++;
            });

        return $n;
    }
}
