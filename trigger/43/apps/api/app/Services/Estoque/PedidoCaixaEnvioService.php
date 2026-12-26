<?php

namespace App\Services\Estoque;

use App\Models\Empresa;
use App\Models\PaEmbalagem;
use App\Models\Pedido;
use App\Models\PedidoCaixaEnvio;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Services\Producao\PaEmbalagemService;
use App\Support\CaixaMedida;
use App\Support\PadraoDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Caixas de envio do PED com identidade CX: (revenda e misto).
 * Só-etiqueta permanece em pa_embalagens. Confirmar/sincronizar não move saldo.
 */
final class PedidoCaixaEnvioService
{
    public function __construct(
        private readonly CaixaExpedicao $caixas,
        private readonly PedidoCaixasPedido $caixasPedido,
    ) {}

    /**
     * Recria as faces CX: a partir da quantidade já confirmada.
     * NF oficial com faces já gravadas: não reescreve.
     */
    public function sincronizar(Empresa $empresa, Pedido $pedido): void
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }

        $pedido->loadMissing(['itens.produtoPa']);
        $slots = $this->slotsEsperados($empresa, $pedido);
        $existentes = $this->doPedido($empresa, $pedido);
        $oficial = $this->caixas->notaOficial($empresa, (int) $pedido->id);

        if ($oficial && $existentes->isNotEmpty()) {
            return;
        }

        if ($slots === []) {
            if ($existentes->isNotEmpty() && ! $oficial) {
                PedidoCaixaEnvio::query()
                    ->where('empresa_id', $empresa->id)
                    ->where('pedido_id', $pedido->id)
                    ->delete();
            }

            return;
        }

        if ($this->iguais($existentes, $slots)) {
            return;
        }

        DB::transaction(function () use ($empresa, $pedido, $slots) {
            PedidoCaixaEnvio::query()
                ->where('empresa_id', $empresa->id)
                ->where('pedido_id', $pedido->id)
                ->delete();

            foreach ($slots as $slot) {
                PedidoCaixaEnvio::query()->create([
                    'empresa_id' => $empresa->id,
                    'pedido_id' => $pedido->id,
                    'pedido_item_id' => $slot['pedido_item_id'],
                    'caixa_produto_id' => $slot['caixa_produto_id'],
                    'sequencia' => $slot['sequencia'],
                    'codigo' => sprintf('%s-CX%02d', $pedido->codigo, $slot['sequencia']),
                    'origem' => $slot['origem'],
                ]);
            }
        });
    }

    /**
     * @return \Illuminate\Support\Collection<int, PedidoCaixaEnvio>
     */
    public function doPedido(Empresa $empresa, Pedido $pedido)
    {
        return PedidoCaixaEnvio::query()
            ->where('empresa_id', $empresa->id)
            ->where('pedido_id', $pedido->id)
            ->with(['pedidoItem.produtoPa', 'caixaProduto'])
            ->orderBy('sequencia')
            ->get();
    }

    public function imprimivel(Empresa $empresa, Pedido $pedido): bool
    {
        $this->sincronizar($empresa, $pedido);

        return $this->doPedido($empresa, $pedido)->isNotEmpty()
            || $this->soEtiquetaComEmbalagem($empresa, $pedido);
    }

    /**
     * @return array{imprimivel: bool, origem: string|null, qtde_caixas: int|null, resumo: string|null}
     */
    public function kitResumo(Empresa $empresa, Pedido $pedido): array
    {
        $pedido->loadMissing('itens');
        $this->sincronizar($empresa, $pedido);
        $envio = $this->doPedido($empresa, $pedido);
        $soEtiqueta = $this->soEtiquetaComEmbalagem($empresa, $pedido);

        if ($envio->isEmpty() && ! $soEtiqueta) {
            return [
                'imprimivel' => false,
                'origem' => null,
                'qtde_caixas' => null,
                'resumo' => null,
            ];
        }

        if ($envio->isNotEmpty()) {
            $n = $envio->count();
            $origem = (string) $envio->first()?->origem;

            return [
                'imprimivel' => true,
                'origem' => $origem,
                'qtde_caixas' => $n,
                'resumo' => $n.' caixa'.($n === 1 ? '' : 's').' de envio',
            ];
        }

        return [
            'imprimivel' => true,
            'origem' => 'EMBALAGEM',
            'qtde_caixas' => null,
            'resumo' => null,
        ];
    }

    /**
     * Faces CX: de envio para a Elgin 50×40.
     *
     * @return list<array<string, mixed>>
     */
    public function faces(Empresa $empresa, Pedido $pedido): array
    {
        $this->sincronizar($empresa, $pedido);
        $caixas = $this->doPedido($empresa, $pedido);
        if ($caixas->isEmpty()) {
            return [];
        }

        $pedido->loadMissing(['itens.produtoPa', 'parceiro']);
        $total = $caixas->count();
        $misto = $this->caixasPedido->ehMisto($pedido);
        $conteudoMisto = $misto ? $this->conteudoMisto($empresa, $pedido) : null;
        $heroMisto = $misto ? $this->heroMisto($conteudoMisto) : null;

        $out = [];
        foreach ($caixas as $cx) {
            $medida = $this->medidaCaixa($cx->caixaProduto);
            $item = $cx->pedidoItem;
            $produto = $item?->produtoPa;
            $hero = $misto
                ? $heroMisto
                : $this->heroRevenda($item, $produto);
            $qtdeRotulo = $misto
                ? $this->qtdeMistoFace($conteudoMisto, $total, $cx)
                : $this->qtdeRevendaFace($pedido, $item, $total, $cx);

            $out[] = [
                'id' => $cx->id,
                'tipo' => 'CAIXA',
                'familia' => 'ENVIO',
                'codigo' => $cx->codigo,
                'sequencia' => $cx->sequencia,
                'qtde_etiquetas' => '0',
                'qtde_bobinas' => $misto ? ($conteudoMisto['bobinas'] ?? null) : null,
                'qtde_rotulo' => $qtdeRotulo,
                'qr_payload' => $cx->qrPayload(),
                'pedido' => $pedido->codigo,
                'op' => null,
                'descricao' => $hero,
                'modelo' => null,
                'modelo_nome' => null,
                'produto' => $misto ? null : $hero,
                'tubete' => null,
                'caixa_medida' => $medida,
                'total_caixas' => $total,
                'total_bobinas' => $misto ? ($conteudoMisto['bobinas'] ?? null) : null,
                'conteudo' => [],
                'conteudo_envio' => $misto
                    ? ($conteudoMisto['linhas'] ?? [])
                    : $this->conteudoRevendaLinha($item, $produto),
                'mista' => $misto,
                'hero' => $hero,
                'item' => $item instanceof PedidoItem ? [
                    'ordem' => $item->ordem,
                    'descricao' => $item->descricao,
                    'total_itens' => $pedido->itens->count(),
                ] : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    public function sequencias(Empresa $empresa, Pedido $pedido): array
    {
        $this->sincronizar($empresa, $pedido);

        return $this->doPedido($empresa, $pedido)
            ->pluck('sequencia')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * @return list<array{sequencia: int, pedido_item_id: int|null, caixa_produto_id: int|null, origem: string}>
     */
    private function slotsEsperados(Empresa $empresa, Pedido $pedido): array
    {
        if ($this->soEtiqueta($pedido)) {
            return [];
        }

        if ($this->caixasPedido->ehMisto($pedido)) {
            $linha = $this->caixasPedido->linha($empresa, $pedido);
            if ($linha === null) {
                return [];
            }
            $slots = [];
            for ($i = 1; $i <= $linha['qtde']; $i++) {
                $slots[] = [
                    'sequencia' => $i,
                    'pedido_item_id' => null,
                    'caixa_produto_id' => $linha['caixa_produto_id'],
                    'origem' => PedidoCaixaEnvio::ORIGEM_MISTO,
                ];
            }

            return $slots;
        }

        if ($this->caixas->bloqueios($empresa, $pedido) !== []) {
            return [];
        }

        $porItem = [];
        foreach ($this->caixas->linhas($empresa, $pedido) as $linha) {
            $porItem[$linha['pedido_item_id']] = $linha;
        }

        $slots = [];
        $seq = 1;
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $linha = $porItem[(int) $item->id] ?? null;
            if ($linha === null) {
                continue;
            }
            for ($i = 0; $i < $linha['qtde']; $i++) {
                $slots[] = [
                    'sequencia' => $seq,
                    'pedido_item_id' => (int) $item->id,
                    'caixa_produto_id' => $linha['produto_id'],
                    'origem' => PedidoCaixaEnvio::ORIGEM_REVENDA,
                ];
                $seq++;
            }
        }

        return $slots;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PedidoCaixaEnvio>  $existentes
     * @param  list<array{sequencia: int, pedido_item_id: int|null, caixa_produto_id: int|null, origem: string}>  $slots
     */
    private function iguais($existentes, array $slots): bool
    {
        if ($existentes->count() !== count($slots)) {
            return false;
        }
        foreach ($slots as $i => $slot) {
            $row = $existentes[$i] ?? null;
            if (! $row instanceof PedidoCaixaEnvio) {
                return false;
            }
            if ((int) $row->sequencia !== $slot['sequencia']) {
                return false;
            }
            if ((int) ($row->pedido_item_id ?? 0) !== (int) ($slot['pedido_item_id'] ?? 0)) {
                return false;
            }
            if ((int) ($row->caixa_produto_id ?? 0) !== (int) ($slot['caixa_produto_id'] ?? 0)) {
                return false;
            }
            if ((string) $row->origem !== $slot['origem']) {
                return false;
            }
        }

        return true;
    }

    private function soEtiqueta(Pedido $pedido): bool
    {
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

        return $temPa && ! $temRev;
    }

    private function soEtiquetaComEmbalagem(Empresa $empresa, Pedido $pedido): bool
    {
        if (! $this->soEtiqueta($pedido)) {
            return false;
        }

        return PaEmbalagem::query()
            ->where('empresa_id', $empresa->id)
            ->where('pedido_id', $pedido->id)
            ->where('status', PaEmbalagem::STATUS_CONFIRMADA)
            ->exists();
    }

    private function heroRevenda(?PedidoItem $item, ?Produto $produto): ?string
    {
        if ($produto instanceof Produto) {
            $nome = trim((string) ($produto->descricao_comercial ?: $produto->descricao_fiscal));
            if ($nome !== '') {
                return $nome;
            }

            return $produto->codigo;
        }
        $desc = trim((string) ($item?->descricao ?? ''));

        return $desc !== '' ? $desc : null;
    }

    /**
     * @return list<array{tipo: string, nome: string, qtde: string|null, unidade: string|null}>
     */
    private function conteudoRevendaLinha(?PedidoItem $item, ?Produto $produto): array
    {
        if (! $item instanceof PedidoItem) {
            return [];
        }
        $nome = $produto instanceof Produto
            ? trim($produto->codigo.' · '.($produto->descricao_comercial ?: $produto->descricao_fiscal))
            : (string) $item->descricao;

        return [[
            'tipo' => 'REVENDA',
            'nome' => $nome,
            'qtde' => PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY),
            'unidade' => $item->unidade,
        ]];
    }

    private function qtdeRevendaFace(Pedido $pedido, ?PedidoItem $item, int $totalCaixas, PedidoCaixaEnvio $cx): ?string
    {
        if (! $item instanceof PedidoItem) {
            return null;
        }
        $caixasDaLinha = PedidoCaixaEnvio::query()
            ->where('pedido_id', $pedido->id)
            ->where('pedido_item_id', $item->id)
            ->count();
        if ($caixasDaLinha === 1) {
            $qtde = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);

            return rtrim(rtrim($qtde, '0'), '.').' '.($item->unidade ?: 'UN');
        }

        return 'caixa '.$cx->sequencia.'/'.$totalCaixas;
    }

    /**
     * @param  array{rotulo: string, bobinas: int, linhas: list<array{tipo: string, nome: string, qtde: string|null, unidade: string|null}>}|null  $conteudo
     */
    private function qtdeMistoFace(?array $conteudo, int $totalCaixas, PedidoCaixaEnvio $cx): string
    {
        $bobinas = is_array($conteudo) ? (int) ($conteudo['bobinas'] ?? 0) : 0;
        $rolos = $bobinas === 1 ? '1 rolo' : $bobinas.' rolos';
        if ($totalCaixas > 1) {
            return $rolos.' · caixa '.$cx->sequencia.'/'.$totalCaixas;
        }

        return $rolos;
    }

    /**
     * @return array{rotulo: string, bobinas: int, linhas: list<array{tipo: string, nome: string, qtde: string|null, unidade: string|null}>}
     */
    private function conteudoMisto(Empresa $empresa, Pedido $pedido): array
    {
        $linhas = [];
        $bobinas = 0;
        $embs = app(PaEmbalagemService::class)->confirmadasDoPedido($empresa, $pedido);
        foreach ($embs as $emb) {
            $bobinas += (int) $emb->qtde_bobinas;
            $nome = trim((string) ($emb->pedidoItem?->descricao ?? 'Etiqueta'));
            $linhas[] = [
                'tipo' => 'PA',
                'nome' => $nome,
                'qtde' => (string) $emb->qtde_bobinas,
                'unidade' => 'rolo',
            ];
        }
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $produto = $item->produtoPa;
            $nome = $produto instanceof Produto
                ? trim((string) ($produto->descricao_comercial ?: $produto->descricao_fiscal ?: $produto->codigo))
                : (string) $item->descricao;
            $linhas[] = [
                'tipo' => 'REVENDA',
                'nome' => $nome,
                'qtde' => PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY),
                'unidade' => $item->unidade,
            ];
        }

        $partes = [];
        foreach (array_slice($linhas, 0, 4) as $ln) {
            $q = $ln['qtde'] !== null ? rtrim(rtrim((string) $ln['qtde'], '0'), '.') : '';
            $partes[] = trim($ln['nome'].($q !== '' ? ' '.$q.($ln['unidade'] ? ' '.$ln['unidade'] : '') : ''));
        }
        $extra = count($linhas) - 4;
        if ($extra > 0) {
            $partes[] = '+'.$extra;
        }

        return [
            'rotulo' => implode(' · ', $partes),
            'bobinas' => $bobinas,
            'linhas' => $linhas,
        ];
    }

    /**
     * @param  array{rotulo: string, bobinas: int, linhas: list<array{tipo: string, nome: string, qtde: string|null, unidade: string|null}>}|null  $conteudo
     */
    private function heroMisto(?array $conteudo): string
    {
        $n = is_array($conteudo) ? count($conteudo['linhas']) : 0;

        return $n > 1 ? 'MISTA' : 'Envio';
    }

    private function medidaCaixa(?Produto $caixa): ?string
    {
        if (! $caixa instanceof Produto) {
            return null;
        }
        $rotulo = CaixaMedida::rotulo(is_array($caixa->atributos) ? $caixa->atributos : null);

        return is_string($rotulo) && $rotulo !== '' ? $rotulo : $caixa->codigo;
    }
}
