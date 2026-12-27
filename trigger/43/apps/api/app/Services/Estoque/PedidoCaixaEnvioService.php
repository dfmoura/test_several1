<?php

namespace App\Services\Estoque;

use App\Models\Empresa;
use App\Models\PaEmbalagem;
use App\Models\PaEmbalagemBobina;
use App\Models\Pedido;
use App\Models\PedidoCaixaEnvio;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Services\Producao\PaEmbalagemService;
use App\Support\CaixaMedida;
use App\Support\PadraoDecimal;
use App\Support\UnidadesMedida;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Caixas de envio do PED com identidade CX: (revenda e misto).
 * Só-etiqueta permanece em pa_embalagens. Confirmar/sincronizar não move saldo.
 * A face descreve o volume na mão — o conteúdo daquela caixa.
 */
final class PedidoCaixaEnvioService
{
    private const SNAP_PACKING = 'caixas_envio_packing';

    public function __construct(
        private readonly CaixaExpedicao $caixas,
        private readonly PedidoCaixasPedido $caixasPedido,
    ) {}

    /**
     * Recria as faces CX: a partir da quantidade já confirmada.
     * NF oficial com faces já gravadas: não reescreve a identidade.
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
            $this->garantirConteudo($empresa, $pedido, $existentes);
            $this->alinharConfirmacao($pedido, $existentes->count(), false);

            return;
        }

        if ($slots === []) {
            if ($existentes->isNotEmpty() && ! $oficial) {
                PedidoCaixaEnvio::query()
                    ->where('empresa_id', $empresa->id)
                    ->where('pedido_id', $pedido->id)
                    ->delete();
                $this->alinharConfirmacao($pedido, 0, true);
            }

            return;
        }

        if ($this->iguais($existentes, $slots)) {
            $this->garantirConteudo($empresa, $pedido, $existentes);
            $this->alinharConfirmacao($pedido, $existentes->count(), false);

            return;
        }

        $pacotes = $this->empacotar($empresa, $pedido, $slots);

        DB::transaction(function () use ($empresa, $pedido, $slots, $pacotes) {
            PedidoCaixaEnvio::query()
                ->where('empresa_id', $empresa->id)
                ->where('pedido_id', $pedido->id)
                ->delete();

            foreach ($slots as $i => $slot) {
                $pack = $pacotes[$i] ?? ['qtde' => null, 'unidade' => null, 'conteudo' => []];
                PedidoCaixaEnvio::query()->create([
                    'empresa_id' => $empresa->id,
                    'pedido_id' => $pedido->id,
                    'pedido_item_id' => $slot['pedido_item_id'],
                    'caixa_produto_id' => $slot['caixa_produto_id'],
                    'sequencia' => $slot['sequencia'],
                    'codigo' => sprintf('%s-CX%02d', $pedido->codigo, $slot['sequencia']),
                    'origem' => $slot['origem'],
                    'qtde' => $pack['qtde'],
                    'unidade' => $pack['unidade'],
                    'conteudo' => $pack['conteudo'],
                ]);
            }
        });

        $this->alinharConfirmacao($pedido, count($slots), true);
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
        $envio = $this->doPedido($empresa, $pedido);
        if ($envio->isNotEmpty()) {
            return true;
        }

        return $this->soEtiquetaComEmbalagem($empresa, $pedido);
    }

    /**
     * @return array{imprimivel: bool, origem: string|null, qtde_caixas: int|null, resumo: string|null, conteudo_confirmado: bool}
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
                'conteudo_confirmado' => false,
            ];
        }

        if ($envio->isNotEmpty()) {
            $n = $envio->count();
            $origem = (string) $envio->first()?->origem;
            $confirmado = $this->conteudoConfirmado($pedido, $n);

            return [
                'imprimivel' => true,
                'origem' => $origem,
                'qtde_caixas' => $n,
                'resumo' => $n.' caixa'.($n === 1 ? '' : 's').' de envio',
                'conteudo_confirmado' => $confirmado,
            ];
        }

        return [
            'imprimivel' => true,
            'origem' => 'EMBALAGEM',
            'qtde_caixas' => null,
            'resumo' => null,
            'conteudo_confirmado' => true,
        ];
    }

    public function temCaixasEnvio(Empresa $empresa, Pedido $pedido): bool
    {
        $this->sincronizar($empresa, $pedido);

        return $this->doPedido($empresa, $pedido)->isNotEmpty();
    }

    public function conteudoConfirmadoAgora(Empresa $empresa, Pedido $pedido): bool
    {
        $this->sincronizar($empresa, $pedido);
        $n = $this->doPedido($empresa, $pedido)->count();

        return $n > 0 && $this->conteudoConfirmado($pedido->fresh() ?? $pedido, $n);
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

        $out = [];
        foreach ($caixas as $cx) {
            $conteudo = is_array($cx->conteudo) ? $cx->conteudo : [];
            $mista = count($conteudo) > 1;
            $hero = $this->heroDoConteudo($conteudo, $cx);
            $medida = $this->medidaCaixa($cx->caixaProduto);
            $item = $cx->pedidoItem;
            $bobinas = $this->bobinasDoConteudo($conteudo);

            $out[] = [
                'id' => $cx->id,
                'tipo' => 'CAIXA',
                'familia' => 'ENVIO',
                'codigo' => $cx->codigo,
                'sequencia' => $cx->sequencia,
                'qtde_etiquetas' => $this->etiquetasDoConteudo($conteudo),
                'qtde_bobinas' => $bobinas > 0 ? $bobinas : null,
                'qtde_rotulo' => $this->qtdeFace($cx, $conteudo),
                'qr_payload' => $cx->qrPayload(),
                'pedido' => $pedido->codigo,
                'op' => null,
                'descricao' => $hero,
                'modelo' => null,
                'modelo_nome' => null,
                'produto' => $mista ? null : $hero,
                'tubete' => null,
                'caixa_medida' => $medida,
                'total_caixas' => $total,
                'total_bobinas' => $bobinas > 0 ? $bobinas : null,
                'conteudo' => [],
                'conteudo_envio' => $conteudo,
                'mista' => $mista,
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

    /**
     * Packing gravado + o que ainda falta conferir. A face lê só o gravado.
     *
     * @return array<string, mixed>|null
     */
    public function packingOut(Empresa $empresa, Pedido $pedido): ?array
    {
        $this->sincronizar($empresa, $pedido);
        $caixas = $this->doPedido($empresa, $pedido);
        if ($caixas->isEmpty()) {
            return null;
        }

        $pedido->loadMissing(['itens.produtoPa']);
        $oficial = $this->caixas->notaOficial($empresa, (int) $pedido->id);
        $misto = $this->caixasPedido->ehMisto($pedido);

        return [
            'pode_editar' => ! $oficial,
            'confirmado' => $this->conteudoConfirmado($pedido->fresh() ?? $pedido, $caixas->count()),
            'origem' => (string) $caixas->first()?->origem,
            'misto' => $misto,
            'caixas' => $caixas->map(function (PedidoCaixaEnvio $cx) {
                $conteudo = is_array($cx->conteudo) ? $cx->conteudo : [];

                return [
                    'id' => $cx->id,
                    'sequencia' => $cx->sequencia,
                    'codigo' => $cx->codigo,
                    'pedido_item_id' => $cx->pedido_item_id,
                    'qtde' => $cx->qtde !== null ? (string) $cx->qtde : null,
                    'unidade' => $cx->unidade,
                    'conteudo' => $conteudo,
                    'bobina_chaves' => $this->chavesDoConteudo($conteudo),
                    'revenda' => $this->revendaDoConteudo($conteudo),
                ];
            })->values()->all(),
            'bobinas' => $misto ? $this->bobinasOut($empresa, $pedido) : [],
            'revenda' => $this->revendaOut($pedido),
        ];
    }

    /**
     * Sugestão de packing para N caixas, sem gravar identidade.
     * Misto: o pedido inteiro. Só-REV: as caixas desta linha.
     *
     * @return array<string, mixed>
     */
    public function sugerirPacking(Empresa $empresa, Pedido $pedido, int $qtdeCaixas, ?PedidoItem $item = null): array
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
        if ($qtdeCaixas < 1 || $qtdeCaixas > 9999) {
            throw ValidationException::withMessages([
                'qtde_caixas' => ['Informe quantas caixas saíram.'],
            ]);
        }

        $pedido->loadMissing(['itens.produtoPa']);
        $misto = $this->caixasPedido->ehMisto($pedido);

        if ($misto) {
            if ($item instanceof PedidoItem) {
                throw ValidationException::withMessages([
                    'pedido' => ['Pedido misto: as caixas do envio se confirmam no pedido.'],
                ]);
            }
            $slots = [];
            for ($i = 1; $i <= $qtdeCaixas; $i++) {
                $slots[] = [
                    'sequencia' => $i,
                    'pedido_item_id' => null,
                    'caixa_produto_id' => null,
                    'origem' => PedidoCaixaEnvio::ORIGEM_MISTO,
                ];
            }
        } else {
            if (! $item instanceof PedidoItem
                || (int) $item->pedido_id !== (int) $pedido->id
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                throw ValidationException::withMessages([
                    'pedido_item_id' => ['Só item de revenda leva caixa nesta separação.'],
                ]);
            }
            $slots = [];
            for ($i = 1; $i <= $qtdeCaixas; $i++) {
                $slots[] = [
                    'sequencia' => $i,
                    'pedido_item_id' => (int) $item->id,
                    'caixa_produto_id' => null,
                    'origem' => PedidoCaixaEnvio::ORIGEM_REVENDA,
                ];
            }
        }

        $pacotes = $this->empacotar($empresa, $pedido, $slots);
        $oficial = $this->caixas->notaOficial($empresa, (int) $pedido->id);

        return [
            'pode_editar' => ! $oficial,
            'confirmado' => false,
            'origem' => $misto ? PedidoCaixaEnvio::ORIGEM_MISTO : PedidoCaixaEnvio::ORIGEM_REVENDA,
            'misto' => $misto,
            'caixas' => array_map(function (array $slot, int $i) use ($pedido, $pacotes) {
                $pack = $pacotes[$i] ?? ['qtde' => null, 'unidade' => null, 'conteudo' => []];
                $conteudo = is_array($pack['conteudo'] ?? null) ? $pack['conteudo'] : [];

                return [
                    'id' => $slot['sequencia'],
                    'sequencia' => $slot['sequencia'],
                    'codigo' => sprintf('%s-CX%02d', $pedido->codigo, $slot['sequencia']),
                    'pedido_item_id' => $slot['pedido_item_id'],
                    'qtde' => $pack['qtde'],
                    'unidade' => $pack['unidade'],
                    'conteudo' => $conteudo,
                    'bobina_chaves' => $this->chavesDoConteudo($conteudo),
                    'revenda' => $this->revendaDoConteudo($conteudo),
                ];
            }, $slots, array_keys($slots)),
            'bobinas' => $misto ? $this->bobinasOut($empresa, $pedido) : [],
            'revenda' => $misto ? $this->revendaOut($pedido) : $this->revendaOutItem($item),
        ];
    }

    /**
     * Quantidades desta linha, uma por caixa. Fecha a quantidade pedida.
     *
     * @param  list<mixed>  $qtdes
     * @return list<string>
     */
    public function normalizarConteudoLinha(PedidoItem $item, int $n, array $qtdes): array
    {
        if ($n < 1) {
            throw ValidationException::withMessages([
                'qtde_caixas' => ['Informe quantas caixas saíram.'],
            ]);
        }
        if (count($qtdes) !== $n) {
            throw ValidationException::withMessages([
                'conteudo_caixas' => ['Informe a quantidade de cada caixa desta linha.'],
            ]);
        }

        $out = [];
        $soma = PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
        foreach ($qtdes as $raw) {
            $qtde = $this->qtdeInformada($raw, 'conteudo_caixas');
            $this->assertQtdeInteiraPacking($qtde, $item->unidade ?: 'UN', 'conteudo_caixas');
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'conteudo_caixas' => ['Cada caixa precisa de quantidade maior que zero.'],
                ]);
            }
            $out[] = $qtde;
            $soma = bcadd($soma, $qtde, PadraoDecimal::SCALE_QTY);
        }

        $pedidoQtde = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
        $this->assertPackingCabeNaLinha($item, $n, $pedidoQtde, $item->unidade ?: 'UN');
        if (bccomp($soma, $pedidoQtde, PadraoDecimal::SCALE_QTY) !== 0) {
            throw ValidationException::withMessages([
                'conteudo_caixas' => ['A soma das caixas precisa fechar '.$pedidoQtde.' '.($item->unidade ?: 'UN').'.'],
            ]);
        }

        return $out;
    }

    /**
     * Grava o conteúdo conferido de cada caixa. Não mexe em saldo.
     *
     * @param  list<array<string, mixed>>  $caixasIn
     */
    public function confirmarConteudo(Empresa $empresa, Pedido $pedido, array $caixasIn): array
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
        if ($this->caixas->notaOficial($empresa, (int) $pedido->id)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'caixas' => ['NF já autorizada — o conteúdo das caixas não pode ser alterado.'],
            ]);
        }

        $this->sincronizar($empresa, $pedido);
        $existentes = $this->doPedido($empresa, $pedido);
        if ($existentes->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'caixas' => ['Confirme as caixas do envio antes de declarar o conteúdo.'],
            ]);
        }

        $pedido->loadMissing(['itens.produtoPa']);
        $porSeq = [];
        foreach ($caixasIn as $row) {
            if (! is_array($row)) {
                continue;
            }
            $seq = (int) ($row['sequencia'] ?? 0);
            if ($seq > 0) {
                $porSeq[$seq] = $row;
            }
        }

        $misto = $this->caixasPedido->ehMisto($pedido);
        $pacotes = $misto
            ? $this->pacotesMistoConfirmados($empresa, $pedido, $existentes, $porSeq)
            : $this->pacotesRevendaConfirmados($pedido, $existentes, $porSeq);

        DB::transaction(function () use ($existentes, $pacotes) {
            foreach ($existentes as $i => $cx) {
                $pack = $pacotes[$i];
                $cx->qtde = $pack['qtde'];
                $cx->unidade = $pack['unidade'];
                $cx->conteudo = $pack['conteudo'];
                $cx->save();
            }
        });

        $this->alinharConfirmacao($pedido, $existentes->count(), false, true);

        return $this->packingOut($empresa, $pedido->fresh(['itens']) ?? $pedido) ?? [];
    }

    /**
     * Preenche só caixa ainda sem conteúdo. Packing conferido não se reescreve.
     *
     * @param  \Illuminate\Support\Collection<int, PedidoCaixaEnvio>  $existentes
     */
    private function garantirConteudo(Empresa $empresa, Pedido $pedido, $existentes): void
    {
        $slots = [];
        foreach ($existentes as $row) {
            $slots[] = [
                'sequencia' => (int) $row->sequencia,
                'pedido_item_id' => $row->pedido_item_id !== null ? (int) $row->pedido_item_id : null,
                'caixa_produto_id' => $row->caixa_produto_id !== null ? (int) $row->caixa_produto_id : null,
                'origem' => (string) $row->origem,
            ];
        }
        $pacotes = $this->empacotar($empresa, $pedido, $slots);
        $n = $existentes->count();
        $oficial = $this->caixas->notaOficial($empresa, (int) $pedido->id);
        $legadoEditavel = ! $oficial && ($n === 1 || ! $this->conteudoConfirmado($pedido, $n));
        foreach ($existentes as $i => $row) {
            $conteudo = is_array($row->conteudo) ? $row->conteudo : [];
            $faltando = $conteudo === [];
            $legado = $legadoEditavel && $this->conteudoSemIdentidade($conteudo);
            if (! $faltando && ! $legado) {
                continue;
            }
            $pack = $pacotes[$i] ?? ['qtde' => null, 'unidade' => null, 'conteudo' => []];
            $row->qtde = $pack['qtde'];
            $row->unidade = $pack['unidade'];
            $row->conteudo = $pack['conteudo'];
            $row->save();
        }
    }

    /**
     * Packing antigo sem chave de rolo / linha de revenda — ainda não conferido.
     *
     * @param  list<array<string, mixed>>  $conteudo
     */
    private function conteudoSemIdentidade(array $conteudo): bool
    {
        foreach ($conteudo as $linha) {
            $tipo = (string) ($linha['tipo'] ?? '');
            if ($tipo === 'PA' && ! is_array($linha['bobina_chaves'] ?? null)) {
                return true;
            }
            if ($tipo === 'REVENDA' && (int) ($linha['pedido_item_id'] ?? 0) < 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{sequencia: int, pedido_item_id: int|null, caixa_produto_id: int|null, origem: string}>  $slots
     * @return list<array{qtde: string|null, unidade: string|null, conteudo: list<array<string, mixed>>}>
     */
    private function empacotar(Empresa $empresa, Pedido $pedido, array $slots): array
    {
        if ($slots === []) {
            return [];
        }

        if (($slots[0]['origem'] ?? '') === PedidoCaixaEnvio::ORIGEM_MISTO) {
            return $this->empacotarMisto($empresa, $pedido, count($slots));
        }

        return $this->empacotarRevenda($pedido, $slots);
    }

    /**
     * @param  list<array{sequencia: int, pedido_item_id: int|null, caixa_produto_id: int|null, origem: string}>  $slots
     * @return list<array{qtde: string|null, unidade: string|null, conteudo: list<array<string, mixed>>}>
     */
    private function empacotarRevenda(Pedido $pedido, array $slots): array
    {
        $pedido->loadMissing(['itens.produtoPa']);
        $porItem = [];
        foreach ($slots as $i => $slot) {
            $itemId = (int) ($slot['pedido_item_id'] ?? 0);
            $porItem[$itemId][] = $i;
        }

        $out = array_fill(0, count($slots), [
            'qtde' => null,
            'unidade' => null,
            'conteudo' => [],
        ]);

        foreach ($porItem as $itemId => $indices) {
            $item = $pedido->itens->first(fn ($row) => (int) $row->id === (int) $itemId);
            if (! $item instanceof PedidoItem) {
                continue;
            }
            $n = count($indices);
            $total = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
            $unidade = $item->unidade ?: 'UN';
            $this->assertPackingCabeNaLinha($item, $n, $total, $unidade);
            $declaradas = $this->qtdesDeclaradas($pedido, $item, $n);
            foreach ($indices as $k => $slotIdx) {
                $qtde = $declaradas[$k] ?? $this->repartirQtde($total, $n, $k, $unidade);
                $linha = $this->linhaRevenda($item, $qtde, $unidade);
                $out[$slotIdx] = [
                    'qtde' => $qtde,
                    'unidade' => $unidade,
                    'conteudo' => [$linha],
                ];
            }
        }

        return $out;
    }

    /**
     * @return list<array{qtde: string|null, unidade: string|null, conteudo: list<array<string, mixed>>}>
     */
    private function empacotarMisto(Empresa $empresa, Pedido $pedido, int $n): array
    {
        $rolosPorCaixa = array_fill(0, $n, []);
        foreach ($this->rolosDoPedido($empresa, $pedido) as $i => $rolo) {
            $rolosPorCaixa[$i % $n][] = $rolo;
        }

        $revPorCaixa = array_fill(0, $n, []);
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $total = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
            $unidade = $item->unidade ?: 'UN';
            $this->assertQtdeInteiraPacking($total, $unidade, 'caixas');
            for ($i = 0; $i < $n; $i++) {
                $qtde = $this->repartirQtde($total, $n, $i, $unidade);
                if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    continue;
                }
                $revPorCaixa[$i][] = $this->linhaRevenda($item, $qtde, $unidade);
            }
        }

        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $conteudo = array_merge(
                $this->agruparRolos($rolosPorCaixa[$i]),
                $revPorCaixa[$i],
            );
            $out[] = [
                'qtde' => null,
                'unidade' => null,
                'conteudo' => $conteudo,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{chave: string, id: int|null, codigo: string|null, sequencia: int, embalagem_id: int, pedido_item_id: int|null, modelo: string, modelo_ordem: int|null, qtde_etiquetas: string, nome_item: string}>
     */
    private function rolosDoPedido(Empresa $empresa, Pedido $pedido): array
    {
        $rolos = [];
        $embs = app(PaEmbalagemService::class)->confirmadasDoPedido($empresa, $pedido)
            ->sortBy(fn (PaEmbalagem $e) => [
                (int) ($e->pedidoItem?->ordem ?? 9999),
                (int) $e->id,
            ])
            ->values();

        foreach ($embs as $emb) {
            $nomeItem = trim((string) ($emb->pedidoItem?->descricao ?? 'Etiqueta'));
            $itemId = $emb->pedido_item_id !== null ? (int) $emb->pedido_item_id : null;
            $bobinas = $emb->bobinas->sortBy('sequencia')->values();
            if ($bobinas->isEmpty()) {
                $n = max(0, (int) $emb->qtde_bobinas);
                for ($i = 0; $i < $n; $i++) {
                    $rolos[] = [
                        'chave' => 'e'.$emb->id.':r'.$i,
                        'id' => null,
                        'codigo' => null,
                        'sequencia' => $i + 1,
                        'embalagem_id' => (int) $emb->id,
                        'pedido_item_id' => $itemId,
                        'modelo' => $nomeItem,
                        'modelo_ordem' => null,
                        'qtde_etiquetas' => '0',
                        'nome_item' => $nomeItem,
                    ];
                }

                continue;
            }
            foreach ($bobinas as $b) {
                if (! $b instanceof PaEmbalagemBobina) {
                    continue;
                }
                $modelo = trim((string) ($b->modelo_nome ?? ''));
                $rolos[] = [
                    'chave' => 'b'.$b->id,
                    'id' => (int) $b->id,
                    'codigo' => $b->codigo,
                    'sequencia' => (int) $b->sequencia,
                    'embalagem_id' => (int) $emb->id,
                    'pedido_item_id' => $itemId,
                    'modelo' => $modelo !== '' ? $modelo : $nomeItem,
                    'modelo_ordem' => $b->modelo_ordem !== null ? (int) $b->modelo_ordem : null,
                    'qtde_etiquetas' => PadraoDecimal::roundHalfUp((string) $b->qtde_etiquetas, PadraoDecimal::SCALE_QTY),
                    'nome_item' => $nomeItem,
                ];
            }
        }

        return $rolos;
    }

    /**
     * @param  list<array{chave: string, modelo: string, modelo_ordem: int|null, qtde_etiquetas: string}>  $rolos
     * @return list<array<string, mixed>>
     */
    private function agruparRolos(array $rolos): array
    {
        $acc = [];
        foreach ($rolos as $rolo) {
            $ordem = $rolo['modelo_ordem'];
            $nome = $rolo['modelo'];
            $key = $ordem !== null ? 'o:'.$ordem : ('n:'.$nome);
            if (! isset($acc[$key])) {
                $acc[$key] = [
                    'tipo' => 'PA',
                    'nome' => $nome,
                    'modelo' => $nome,
                    'modelo_ordem' => $ordem,
                    'bobinas' => 0,
                    'etiquetas' => '0',
                    'qtde' => '0',
                    'unidade' => 'rolo',
                    'bobina_chaves' => [],
                ];
            }
            $acc[$key]['bobinas']++;
            $acc[$key]['qtde'] = (string) $acc[$key]['bobinas'];
            $acc[$key]['bobina_chaves'][] = $rolo['chave'];
            $acc[$key]['etiquetas'] = bcadd(
                (string) $acc[$key]['etiquetas'],
                (string) $rolo['qtde_etiquetas'],
                PadraoDecimal::SCALE_QTY,
            );
        }

        $out = array_values($acc);
        usort($out, static function (array $a, array $b) {
            $oa = $a['modelo_ordem'] ?? 9999;
            $ob = $b['modelo_ordem'] ?? 9999;
            if ($oa === $ob) {
                return strcmp((string) $a['nome'], (string) $b['nome']);
            }

            return $oa <=> $ob;
        });

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function linhaRevenda(PedidoItem $item, string $qtde, string $unidade): array
    {
        $produto = $item->produtoPa;
        $codigo = $produto instanceof Produto ? (string) $produto->codigo : null;
        $nome = $this->heroRevenda($item, $produto) ?? (string) $item->descricao;

        return [
            'tipo' => 'REVENDA',
            'pedido_item_id' => (int) $item->id,
            'codigo' => $codigo,
            'nome' => $nome,
            'qtde' => $qtde,
            'unidade' => $unidade,
        ];
    }

    /**
     * Reparte a quantidade. Peça e rolo saem inteiros; o resto vai nas primeiras caixas.
     */
    private function repartirQtde(string $total, int $n, int $indice, ?string $unidade = null): string
    {
        $total = PadraoDecimal::roundHalfUp($total, PadraoDecimal::SCALE_QTY);
        if ($n <= 1) {
            return $total;
        }
        if (UnidadesMedida::inteiraNoPacking($unidade)) {
            $this->assertQtdeInteiraPacking($total, (string) $unidade, 'caixas');
            $inteiro = (int) bcadd($total, '0', 0);
            $base = intdiv($inteiro, $n);
            $extra = $inteiro % $n;
            $parte = $indice < $extra ? $base + 1 : $base;

            return PadraoDecimal::roundHalfUp((string) $parte, PadraoDecimal::SCALE_QTY);
        }
        $parte = bcdiv($total, (string) $n, PadraoDecimal::SCALE_QTY);
        if ($indice < $n - 1) {
            return $parte;
        }
        $usado = bcmul($parte, (string) ($n - 1), PadraoDecimal::SCALE_QTY);

        return bcsub($total, $usado, PadraoDecimal::SCALE_QTY);
    }

    private function assertQtdeInteiraPacking(string $qtde, string $unidade, string $campo): void
    {
        if (! UnidadesMedida::inteiraNoPacking($unidade)) {
            return;
        }
        $trunc = bcadd($qtde, '0', 0);
        if (bccomp($qtde, $trunc, PadraoDecimal::SCALE_QTY) === 0) {
            return;
        }
        $un = strtoupper(trim($unidade));
        throw ValidationException::withMessages([
            $campo => [
                $un === 'RL'
                    ? 'O rolo sai inteiro. Informe quantidade inteira em RL.'
                    : 'A quantidade em '.$un.' sai inteira.',
            ],
        ]);
    }

    private function assertPackingCabeNaLinha(PedidoItem $item, int $n, string $total, string $unidade): void
    {
        $this->assertQtdeInteiraPacking($total, $unidade, 'qtde_caixas');
        if (! UnidadesMedida::inteiraNoPacking($unidade) || $n <= 1) {
            return;
        }
        $inteiro = (int) bcadd($total, '0', 0);
        if ($n <= $inteiro) {
            return;
        }
        $un = strtoupper(trim($unidade));
        throw ValidationException::withMessages([
            'qtde_caixas' => [
                $un === 'RL'
                    ? 'Com rolo inteiro, as caixas desta linha não passam de '.$inteiro.'.'
                    : 'As caixas desta linha não passam de '.$inteiro.' '.$un.'.',
            ],
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     */
    private function heroDoConteudo(array $conteudo, PedidoCaixaEnvio $cx): ?string
    {
        $nomes = [];
        $nomesPa = [];
        foreach ($conteudo as $linha) {
            $nome = trim((string) ($linha['nome'] ?? $linha['modelo'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $nomes[] = $nome;
            if (($linha['tipo'] ?? '') === 'PA') {
                $nomesPa[] = $nome;
            }
        }
        $nomes = array_values(array_unique($nomes));
        $nomesPa = array_values(array_unique($nomesPa));
        if ($nomes === []) {
            return $cx->pedidoItem?->descricao;
        }
        if (count($nomes) === 1) {
            return $nomes[0];
        }
        // Mista PA + revenda: o título é a etiqueta da caixa; a lista declara o interior.
        if ($nomesPa !== [] && count($nomesPa) < count($nomes)) {
            $heroPa = implode(' + ', $nomesPa);
            if (mb_strlen($heroPa) <= 42) {
                return $heroPa;
            }

            return count($nomesPa).' modelos';
        }
        $todos = implode(' + ', $nomes);
        if (mb_strlen($todos) <= 42) {
            return $todos;
        }
        $joined = implode(' + ', array_slice($nomes, 0, 2));
        if (count($nomes) > 2) {
            return $joined.' +'.(count($nomes) - 2);
        }
        if (mb_strlen($joined) <= 42) {
            return $joined;
        }

        return count($nomes).' itens';
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     */
    private function qtdeFace(PedidoCaixaEnvio $cx, array $conteudo): ?string
    {
        if ($cx->origem === PedidoCaixaEnvio::ORIGEM_REVENDA && $cx->qtde !== null) {
            $qtde = PadraoDecimal::roundHalfUp((string) $cx->qtde, PadraoDecimal::SCALE_QTY);

            return rtrim(rtrim($qtde, '0'), '.').' '.($cx->unidade ?: 'UN');
        }

        $partes = [];
        $bobinas = $this->bobinasDoConteudo($conteudo);
        if ($bobinas > 0) {
            $partes[] = $bobinas === 1 ? '1 rolo' : $bobinas.' rolos';
        }
        foreach ($conteudo as $linha) {
            if (($linha['tipo'] ?? '') !== 'REVENDA') {
                continue;
            }
            $q = rtrim(rtrim((string) ($linha['qtde'] ?? ''), '0'), '.');
            $un = trim((string) ($linha['unidade'] ?? ''));
            if ($q !== '') {
                $partes[] = trim($q.($un !== '' ? ' '.$un : ''));
            }
        }

        return $partes !== [] ? implode(' · ', $partes) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     */
    private function bobinasDoConteudo(array $conteudo): int
    {
        $n = 0;
        foreach ($conteudo as $linha) {
            if (($linha['tipo'] ?? '') === 'PA') {
                $n += (int) ($linha['bobinas'] ?? $linha['qtde'] ?? 0);
            }
        }

        return $n;
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     */
    private function etiquetasDoConteudo(array $conteudo): string
    {
        $soma = '0';
        foreach ($conteudo as $linha) {
            if (($linha['tipo'] ?? '') === 'PA') {
                $soma = bcadd($soma, (string) ($linha['etiquetas'] ?? '0'), PadraoDecimal::SCALE_QTY);
            }
        }

        return $soma;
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

    private function medidaCaixa(?Produto $caixa): ?string
    {
        if (! $caixa instanceof Produto) {
            return null;
        }
        $rotulo = CaixaMedida::rotulo(is_array($caixa->atributos) ? $caixa->atributos : null);

        return is_string($rotulo) && $rotulo !== '' ? $rotulo : $caixa->codigo;
    }

    /**
     * @return list<string>|null
     */
    private function qtdesDeclaradas(Pedido $pedido, PedidoItem $item, int $n): ?array
    {
        $reg = $this->caixas->registro($pedido, $item);
        $raw = is_array($reg) ? ($reg['conteudo_caixas'] ?? null) : null;
        if (! is_array($raw) || count($raw) !== $n) {
            return null;
        }

        try {
            return $this->normalizarConteudoLinha($item, $n, array_values($raw));
        } catch (ValidationException) {
            return null;
        }
    }

    private function packingDeclaradoNasLinhas(Pedido $pedido): bool
    {
        if ($this->caixasPedido->ehMisto($pedido)) {
            return false;
        }
        $pedido->loadMissing('itens');
        $viu = false;
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $viu = true;
            $reg = $this->caixas->registro($pedido, $item);
            $n = (int) ($reg['qtde_caixas'] ?? 0);
            if ($n < 1) {
                return false;
            }
            if ($n === 1) {
                continue;
            }
            if ($this->qtdesDeclaradas($pedido, $item, $n) === null) {
                return false;
            }
        }

        return $viu;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function revendaOutItem(?PedidoItem $item): array
    {
        if (! $item instanceof PedidoItem) {
            return [];
        }
        $produto = $item->produtoPa;

        return [[
            'pedido_item_id' => (int) $item->id,
            'codigo' => $produto instanceof Produto ? $produto->codigo : null,
            'nome' => $this->heroRevenda($item, $produto) ?? (string) $item->descricao,
            'qtde_pedida' => PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY),
            'unidade' => $item->unidade ?: 'UN',
            'qtde_inteira' => UnidadesMedida::inteiraNoPacking($item->unidade ?: 'UN'),
        ]];
    }

    private function conteudoConfirmado(Pedido $pedido, int $n): bool
    {
        if ($n < 1) {
            return false;
        }
        if ($n === 1) {
            return true;
        }
        $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
        $reg = $snap[self::SNAP_PACKING] ?? null;

        return is_array($reg) && (bool) ($reg['confirmado'] ?? false);
    }

    private function alinharConfirmacao(Pedido $pedido, int $n, bool $recriou, bool $confirmar = false): void
    {
        $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
        if ($n < 1) {
            unset($snap[self::SNAP_PACKING]);
            $pedido->snapshot = $snap;
            $pedido->save();

            return;
        }
        $declarado = $n === 1 || $confirmar || $this->packingDeclaradoNasLinhas($pedido);
        if ($declarado) {
            $snap[self::SNAP_PACKING] = [
                'confirmado' => true,
                'em' => now()->toIso8601String(),
            ];
        } elseif ($recriou) {
            $snap[self::SNAP_PACKING] = [
                'confirmado' => false,
                'em' => null,
            ];
        } elseif (! isset($snap[self::SNAP_PACKING])) {
            $snap[self::SNAP_PACKING] = [
                'confirmado' => false,
                'em' => null,
            ];
        }
        $pedido->snapshot = $snap;
        $pedido->save();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bobinasOut(Empresa $empresa, Pedido $pedido): array
    {
        $out = [];
        foreach ($this->rolosDoPedido($empresa, $pedido) as $rolo) {
            $out[] = [
                'chave' => $rolo['chave'],
                'id' => $rolo['id'],
                'codigo' => $rolo['codigo'],
                'sequencia' => $rolo['sequencia'],
                'embalagem_id' => $rolo['embalagem_id'],
                'pedido_item_id' => $rolo['pedido_item_id'],
                'modelo_nome' => $rolo['modelo'],
                'modelo_ordem' => $rolo['modelo_ordem'],
                'qtde_etiquetas' => $rolo['qtde_etiquetas'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function revendaOut(Pedido $pedido): array
    {
        $out = [];
        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $produto = $item->produtoPa;
            $out[] = [
                'pedido_item_id' => (int) $item->id,
                'codigo' => $produto instanceof Produto ? $produto->codigo : null,
                'nome' => $this->heroRevenda($item, $produto) ?? (string) $item->descricao,
                'qtde_pedida' => PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY),
                'unidade' => $item->unidade ?: 'UN',
                'qtde_inteira' => UnidadesMedida::inteiraNoPacking($item->unidade ?: 'UN'),
            ];
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PedidoCaixaEnvio>  $existentes
     * @param  array<int, array<string, mixed>>  $porSeq
     * @return list<array{qtde: string|null, unidade: string|null, conteudo: list<array<string, mixed>>}>
     */
    private function pacotesRevendaConfirmados(Pedido $pedido, $existentes, array $porSeq): array
    {
        $somas = [];
        $out = [];
        foreach ($existentes as $cx) {
            $seq = (int) $cx->sequencia;
            $in = $porSeq[$seq] ?? null;
            if (! is_array($in)) {
                throw ValidationException::withMessages([
                    'caixas' => ['Informe o conteúdo de cada caixa.'],
                ]);
            }
            $itemId = (int) ($cx->pedido_item_id ?? 0);
            $item = $pedido->itens->first(fn ($row) => (int) $row->id === $itemId);
            if (! $item instanceof PedidoItem) {
                throw ValidationException::withMessages([
                    'caixas' => ['Caixa '.$seq.' sem linha de revenda.'],
                ]);
            }
            $qtde = $this->qtdeInformada($in['qtde'] ?? null, 'caixas');
            $unidade = $item->unidade ?: 'UN';
            $this->assertQtdeInteiraPacking($qtde, $unidade, 'caixas');
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'caixas' => ['Cada caixa precisa de quantidade maior que zero.'],
                ]);
            }
            $somas[$itemId] = bcadd($somas[$itemId] ?? '0', $qtde, PadraoDecimal::SCALE_QTY);
            $out[] = [
                'qtde' => $qtde,
                'unidade' => $unidade,
                'conteudo' => [$this->linhaRevenda($item, $qtde, $unidade)],
            ];
        }

        foreach ($somas as $itemId => $soma) {
            $item = $pedido->itens->first(fn ($row) => (int) $row->id === (int) $itemId);
            if (! $item instanceof PedidoItem) {
                continue;
            }
            $pedidoQtde = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
            if (bccomp($soma, $pedidoQtde, PadraoDecimal::SCALE_QTY) !== 0) {
                throw ValidationException::withMessages([
                    'caixas' => ['A soma das caixas de '.$this->heroRevenda($item, $item->produtoPa).' precisa fechar '.$pedidoQtde.' '.($item->unidade ?: 'UN').'.'],
                ]);
            }
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, PedidoCaixaEnvio>  $existentes
     * @param  array<int, array<string, mixed>>  $porSeq
     * @return list<array{qtde: string|null, unidade: string|null, conteudo: list<array<string, mixed>>}>
     */
    private function pacotesMistoConfirmados(Empresa $empresa, Pedido $pedido, $existentes, array $porSeq): array
    {
        $rolos = $this->rolosDoPedido($empresa, $pedido);
        $porChave = [];
        foreach ($rolos as $rolo) {
            $porChave[$rolo['chave']] = $rolo;
        }
        $vistos = [];
        $somasRev = [];
        $out = [];

        foreach ($existentes as $cx) {
            $seq = (int) $cx->sequencia;
            $in = $porSeq[$seq] ?? null;
            if (! is_array($in)) {
                throw ValidationException::withMessages([
                    'caixas' => ['Informe o conteúdo de cada caixa.'],
                ]);
            }

            $rolosCaixa = [];
            $chaves = is_array($in['bobina_chaves'] ?? null) ? $in['bobina_chaves'] : [];
            foreach ($chaves as $chaveRaw) {
                $chave = trim((string) $chaveRaw);
                if ($chave === '' || ! isset($porChave[$chave])) {
                    throw ValidationException::withMessages([
                        'caixas' => ['Rolo inválido na caixa '.$seq.'.'],
                    ]);
                }
                if (isset($vistos[$chave])) {
                    throw ValidationException::withMessages([
                        'caixas' => ['Cada rolo entra em uma caixa só.'],
                    ]);
                }
                $vistos[$chave] = true;
                $rolosCaixa[] = $porChave[$chave];
            }

            $revLinhas = [];
            $revIn = is_array($in['revenda'] ?? null) ? $in['revenda'] : [];
            foreach ($revIn as $rev) {
                if (! is_array($rev)) {
                    continue;
                }
                $itemId = (int) ($rev['pedido_item_id'] ?? 0);
                $item = $pedido->itens->first(fn ($row) => (int) $row->id === $itemId);
                if (! $item instanceof PedidoItem
                    || $item->necessidade !== PedidoItem::NEC_REVENDA
                    || $item->status === PedidoItem::STATUS_CANCELADO) {
                    throw ValidationException::withMessages([
                        'caixas' => ['Linha de revenda inválida na caixa '.$seq.'.'],
                    ]);
                }
                $qtde = $this->qtdeInformada($rev['qtde'] ?? '0', 'caixas');
                if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) < 0) {
                    throw ValidationException::withMessages([
                        'caixas' => ['Quantidade de revenda inválida.'],
                    ]);
                }
                $unidade = $item->unidade ?: 'UN';
                $this->assertQtdeInteiraPacking($qtde, $unidade, 'caixas');
                if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) === 0) {
                    continue;
                }
                $somasRev[$itemId] = bcadd($somasRev[$itemId] ?? '0', $qtde, PadraoDecimal::SCALE_QTY);
                $revLinhas[] = $this->linhaRevenda($item, $qtde, $unidade);
            }

            $conteudo = array_merge($this->agruparRolos($rolosCaixa), $revLinhas);
            if ($conteudo === []) {
                throw ValidationException::withMessages([
                    'caixas' => ['A caixa '.$seq.' está vazia. Cada caixa do envio leva conteúdo.'],
                ]);
            }
            $out[] = [
                'qtde' => null,
                'unidade' => null,
                'conteudo' => $conteudo,
            ];
        }

        foreach ($porChave as $chave => $rolo) {
            if (! isset($vistos[$chave])) {
                throw ValidationException::withMessages([
                    'caixas' => ['Falta atribuir o rolo '.($rolo['codigo'] ?: $rolo['modelo']).' a uma caixa.'],
                ]);
            }
        }

        foreach ($pedido->itens as $item) {
            if (! $item instanceof PedidoItem
                || $item->necessidade !== PedidoItem::NEC_REVENDA
                || $item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            $pedidoQtde = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
            $soma = $somasRev[(int) $item->id] ?? PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
            if (bccomp($soma, $pedidoQtde, PadraoDecimal::SCALE_QTY) !== 0) {
                throw ValidationException::withMessages([
                    'caixas' => ['A soma das caixas de '.$this->heroRevenda($item, $item->produtoPa).' precisa fechar '.$pedidoQtde.' '.($item->unidade ?: 'UN').'.'],
                ]);
            }
        }

        return $out;
    }

    private function qtdeInformada(mixed $raw, string $campo): string
    {
        $parsed = PadraoDecimal::parse($raw);
        if ($parsed === null) {
            throw ValidationException::withMessages([
                $campo => ['Informe a quantidade desta caixa.'],
            ]);
        }

        return PadraoDecimal::roundHalfUp($parsed, PadraoDecimal::SCALE_QTY);
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     * @return list<string>
     */
    private function chavesDoConteudo(array $conteudo): array
    {
        $out = [];
        foreach ($conteudo as $linha) {
            if (($linha['tipo'] ?? '') !== 'PA' || ! is_array($linha['bobina_chaves'] ?? null)) {
                continue;
            }
            foreach ($linha['bobina_chaves'] as $chave) {
                $c = trim((string) $chave);
                if ($c !== '') {
                    $out[] = $c;
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $conteudo
     * @return list<array{pedido_item_id: int, qtde: string}>
     */
    private function revendaDoConteudo(array $conteudo): array
    {
        $out = [];
        foreach ($conteudo as $linha) {
            if (($linha['tipo'] ?? '') !== 'REVENDA') {
                continue;
            }
            $itemId = (int) ($linha['pedido_item_id'] ?? 0);
            if ($itemId < 1) {
                continue;
            }
            $out[] = [
                'pedido_item_id' => $itemId,
                'qtde' => PadraoDecimal::roundHalfUp((string) ($linha['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY),
            ];
        }

        return $out;
    }
}
