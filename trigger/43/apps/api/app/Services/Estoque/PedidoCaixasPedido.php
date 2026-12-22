<?php

namespace App\Services\Estoque;

use App\Models\Empresa;
use App\Models\OrdemProducao;
use App\Models\PaEmbalagem;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Caixas do envio no pedido misto (etiqueta + revenda).
 * Só etiqueta e só revenda continuam nos donos atuais.
 * Confirmar não move saldo — a baixa é o SAIDA_VENDA da NF-e oficial.
 */
final class PedidoCaixasPedido
{
    public const SNAP_KEY = 'caixas_expedicao_pedido';

    public function __construct(private readonly CaixaExpedicao $caixas) {}

    public function ehMisto(Pedido $pedido): bool
    {
        $pedido->loadMissing('itens');
        $temPa = false;
        $temRev = false;
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            if ($item->necessidade === PedidoItem::NEC_PRODUCAO) {
                $temPa = true;
            }
            if ($item->necessidade === PedidoItem::NEC_REVENDA) {
                $temRev = true;
            }
        }

        return $temPa && $temRev;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function registro(Pedido $pedido): ?array
    {
        $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
        $registro = $snap[self::SNAP_KEY] ?? null;

        return is_array($registro) ? $registro : null;
    }

    /**
     * @return array{produto_id: int, qtde: int, caixa_produto_id: int, qtde_caixas: int}|null
     */
    public function linha(Empresa $empresa, Pedido $pedido): ?array
    {
        if (! $this->ehMisto($pedido)) {
            return null;
        }
        $registro = $this->registro($pedido);
        $qtde = (int) ($registro['qtde_caixas'] ?? 0);
        $produtoId = (int) ($registro['caixa_produto_id'] ?? 0);
        if ($registro === null || $qtde < 1 || $produtoId < 1) {
            return null;
        }
        if (! $this->caixas->localizar($empresa, $produtoId) instanceof Produto) {
            return null;
        }

        return [
            'produto_id' => $produtoId,
            'qtde' => $qtde,
            'caixa_produto_id' => $produtoId,
            'qtde_caixas' => $qtde,
        ];
    }

    /**
     * @return list<string>
     */
    public function bloqueios(Empresa $empresa, Pedido $pedido): array
    {
        if (! $this->ehMisto($pedido)) {
            return [];
        }

        $msgs = [];
        foreach ($this->faltasEmbalagemPa($empresa, $pedido) as $falta) {
            $msgs[] = $falta;
        }

        $registro = $this->registro($pedido);
        $qtde = (int) ($registro['qtde_caixas'] ?? 0);
        $produtoId = (int) ($registro['caixa_produto_id'] ?? 0);
        if ($registro === null || $qtde < 1 || $produtoId < 1) {
            $msgs[] = 'Pedido misto: confirme as caixas do pedido (SKU e quantidade) antes de faturar.';

            return $msgs;
        }
        if (! $this->caixas->localizar($empresa, $produtoId) instanceof Produto) {
            $msgs[] = 'Pedido misto: a caixa escolhida não está ativa nesta empresa.';
        }

        return $msgs;
    }

    /**
     * @return list<string>
     */
    public function avisos(Empresa $empresa, Pedido $pedido): array
    {
        $linha = $this->linha($empresa, $pedido);
        if ($linha === null) {
            return [];
        }
        $produto = $this->caixas->localizar($empresa, $linha['produto_id']);
        if (! $produto instanceof Produto) {
            return [];
        }
        $n = $linha['qtde'];

        return [
            'Pedido misto: '.$produto->codigo.' · '.$n.' caixa'.($n === 1 ? '' : 's')
            .' do envio. A caixa sai na NF-e oficial, pelo custo médio.',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function toOut(Empresa $empresa, Pedido $pedido): ?array
    {
        if (! $this->ehMisto($pedido)) {
            return null;
        }

        $registro = $this->registro($pedido);
        $produtoId = (int) ($registro['caixa_produto_id'] ?? 0);
        $produto = $produtoId > 0 ? $this->caixas->localizar($empresa, $produtoId) : null;
        $faltas = $this->faltasParaConfirmar($empresa, $pedido);
        $notaOficial = $this->caixas->notaOficial($empresa, (int) $pedido->id);

        return [
            'misto' => true,
            'pode_confirmar' => $faltas === [] && ! $notaOficial && $pedido->status !== Pedido::STATUS_CANCELADO,
            'faltas' => $faltas,
            'confirmada' => $this->linha($empresa, $pedido) !== null,
            'caixa_produto_id' => $produto instanceof Produto ? $produto->id : null,
            'caixa_produto_codigo' => $produto instanceof Produto ? $produto->codigo : null,
            'caixa_produto_descricao' => $produto instanceof Produto
                ? trim((string) ($produto->descricao_comercial ?: $produto->descricao_fiscal))
                : null,
            'qtde_caixas' => (int) ($registro['qtde_caixas'] ?? 0) > 0 ? (int) $registro['qtde_caixas'] : null,
            'em' => $registro['em'] ?? null,
        ];
    }

    public function confirmar(Empresa $empresa, Pedido $pedido, int $caixaProdutoId, int $qtdeCaixas): Pedido
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
        if (! $this->ehMisto($pedido)) {
            throw ValidationException::withMessages([
                'pedido' => ['Caixas do pedido valem só quando o PED tem etiqueta e revenda.'],
            ]);
        }
        if ($pedido->status === Pedido::STATUS_CANCELADO) {
            throw ValidationException::withMessages([
                'pedido' => ['Pedido cancelado não recebe caixa.'],
            ]);
        }
        if ($this->caixas->notaOficial($empresa, (int) $pedido->id)) {
            throw ValidationException::withMessages([
                'caixa_produto_id' => ['NF já autorizada — a caixa não pode ser alterada.'],
            ]);
        }

        $faltas = $this->faltasParaConfirmar($empresa, $pedido);
        if ($faltas !== []) {
            throw ValidationException::withMessages([
                'pedido' => $faltas,
            ]);
        }

        if ($qtdeCaixas < 1 || $qtdeCaixas > 9999) {
            throw ValidationException::withMessages([
                'qtde_caixas' => ['Informe quantas caixas saíram.'],
            ]);
        }
        $caixa = $this->caixas->exigir($empresa, $caixaProdutoId);

        $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
        $snap[self::SNAP_KEY] = [
            'caixa_produto_id' => $caixa->id,
            'qtde_caixas' => $qtdeCaixas,
            'em' => now()->toIso8601String(),
            'por' => Auth::id(),
        ];
        $pedido->snapshot = $snap;
        $pedido->save();

        return $pedido->fresh() ?? $pedido;
    }

    /**
     * @return list<string>
     */
    public function faltasParaConfirmar(Empresa $empresa, Pedido $pedido): array
    {
        $pedido->loadMissing('itens');
        $faltas = [];
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            if ($item->status !== PedidoItem::STATUS_PRODUZIDO) {
                $nome = trim((string) $item->descricao) !== '' ? $item->descricao : 'item';
                $faltas[] = 'Ainda falta concluir: '.$nome.'.';
            }
        }

        return array_values(array_unique(array_merge($faltas, $this->faltasEmbalagemPa($empresa, $pedido))));
    }

    /**
     * @return list<string>
     */
    private function faltasEmbalagemPa(Empresa $empresa, Pedido $pedido): array
    {
        $pedido->loadMissing('itens');
        $faltas = [];
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_PRODUCAO
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            if ($item->status !== PedidoItem::STATUS_PRODUZIDO) {
                continue;
            }
            $op = OrdemProducao::query()
                ->where('empresa_id', $empresa->id)
                ->where('pedido_id', $pedido->id)
                ->where('pedido_item_id', $item->id)
                ->where('status', OrdemProducao::STATUS_CONCLUIDA)
                ->orderByDesc('id')
                ->first();
            if (! $op instanceof OrdemProducao) {
                $faltas[] = 'Embalagem PA: conclua a ordem da etiqueta antes de fechar as caixas do pedido.';

                continue;
            }
            $emb = PaEmbalagem::query()
                ->where('empresa_id', $empresa->id)
                ->where('ordem_producao_id', $op->id)
                ->where('status', PaEmbalagem::STATUS_CONFIRMADA)
                ->exists();
            if (! $emb) {
                $faltas[] = 'Embalagem PA: confirme os rolos da '.$op->codigo.' antes de fechar as caixas do pedido.';
            }
        }

        return $faltas;
    }
}
