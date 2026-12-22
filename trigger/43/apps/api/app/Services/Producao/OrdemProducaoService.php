<?php

namespace App\Services\Producao;

use App\Models\Empresa;
use App\Models\EstoqueLote;
use App\Models\EstoqueMovimento;
use App\Models\EstoqueMovimentoItem;
use App\Models\EstoqueSaldo;
use App\Models\OrdemProducao;
use App\Models\OrdemProducaoMaterial;
use App\Models\OrdemServico;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Services\Codigo\CodigoGenerator;
use App\Services\Comercial\FamiliaFiscalPaResolver;
use App\Services\Estoque\EstoqueCongelamento;
use App\Services\Estoque\EstoqueSaldoWriter;
use App\Services\Producao\RastreioInsumosService;
use App\Support\ListPeriodo;
use App\Support\ModelosComposicao;
use App\Support\PadraoDecimal;
use App\Support\PartidaBobina;
use App\Support\UnidadesMedida;
use App\Support\VolumeGeometria;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OP + saída/retorno/PA (estudo 32 PRODUCAO / ESTOQUE_FLUXO / CONCLUSAO).
 */
class OrdemProducaoService
{
    public function __construct(
        private readonly CodigoGenerator $codigos,
        private readonly EstoqueSaldoWriter $saldos,
        private readonly EstoqueCongelamento $congelamento,
        private readonly OpBomDeriver $bom,
        private readonly RastreioInsumosService $rastreio,
        private readonly PaEmbalagemService $embalagem,
        private readonly ProducaoColetaService $coleta,
        private readonly FamiliaFiscalPaResolver $familiaFiscalPa,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(
        Empresa $empresa,
        ?string $q = null,
        ?string $status = null,
        ?string $de = null,
        ?string $ate = null,
    ): array {
        $query = OrdemProducao::query()
            ->where('empresa_id', $empresa->id)
            ->with(['pedido:id,codigo,status', 'pedidoItem:id,descricao,necessidade,especificacao'])
            ->orderByDesc('id');

        if ($status) {
            $query->where('status', $status);
        }
        if ($q) {
            $like = '%'.$q.'%';
            $query->where(function ($w) use ($like) {
                $w->where('codigo', 'like', $like)
                    ->orWhereHas('pedido', fn ($p) => $p->where('codigo', 'like', $like));
            });
        }

        ListPeriodo::apply($query, 'created_at', $de, $ate);

        return $query->limit(200)->get()->map(fn (OrdemProducao $o) => $this->toOut($o))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(OrdemProducao $op): array
    {
        // OPs abertas sem materiais: deriva BOM do PED (idempotente).
        if (in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)
            && ! $op->materiais()->exists()
        ) {
            $op->loadMissing(['pedido', 'pedidoItem']);
            if ($op->pedido && $op->pedidoItem) {
                $this->empenharMateriaisDoPedido(
                    Empresa::query()->findOrFail($op->empresa_id),
                    $op,
                    $op->pedido,
                    $op->pedidoItem,
                );
            }
        }

        $op->load([
            'pedido.parceiro:id,codigo,razao_social',
            'pedido.orcamento:id,codigo,tolerancia_qtd_pct',
            'pedidoItem.produtoPa:id,codigo,descricao_fiscal',
            'paMovimento:id,codigo,tipo',
        ]);

        $empresa = Empresa::query()->findOrFail($op->empresa_id);
        $this->sincronizarEscolhaGrupo($empresa, $op);

        $op->load([
            'materiais.produto:id,codigo,descricao_fiscal,descricao_comercial,unidade_interna,familia,grupo_id,controla_lote,atributos',
            'materiais.grupo:id,codigo,nome',
        ]);

        return $this->toOut($op, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function abrir(Empresa $empresa, Pedido $pedido, PedidoItem $item): array
    {
        if ($pedido->empresa_id !== $empresa->id || $item->pedido_id !== $pedido->id) {
            abort(404);
        }

        if (! in_array($pedido->status, Pedido::STATUSES_ABRE_ORDEM, true)) {
            throw ValidationException::withMessages([
                'pedido' => ['Pedido deve estar LIBERADO ou EM_PRODUCAO.'],
            ]);
        }

        if ($item->necessidade === PedidoItem::NEC_REVENDA) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Item de revenda não gera OP — confirme a separação no pedido.'],
            ]);
        }
        if ($item->necessidade !== PedidoItem::NEC_PRODUCAO) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Item não é de PRODUCAO — use OS.'],
            ]);
        }

        $ativa = OrdemProducao::query()
            ->where('pedido_item_id', $item->id)
            ->whereIn('status', OrdemProducao::STATUSES_ABERTOS)
            ->exists();
        if ($ativa) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Já existe OP aberta para este item.'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $pedido, $item) {
            $ano = (int) now()->year;
            $codigo = $this->codigos->nextCode($empresa->id, 'OP-'.$ano, 5);

            $op = OrdemProducao::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $codigo,
                'pedido_id' => $pedido->id,
                'pedido_item_id' => $item->id,
                'status' => OrdemProducao::STATUS_ABERTA,
                'qtde_planejada' => $item->qtde_pedida,
                'qtde_refugo' => '0',
            ]);

            $this->empenharMateriaisDoPedido($empresa, $op, $pedido, $item);

            $item->status = PedidoItem::STATUS_EM_PRODUCAO;
            $item->save();

            if ($pedido->status === Pedido::STATUS_LIBERADO) {
                $pedido->status = Pedido::STATUS_EM_PRODUCAO;
                $pedido->save();
            }

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Empenho leve: linhas planejadas sem baixar estoque (estudo 32 §2.2).
     */
    public function empenharMateriaisDoPedido(
        Empresa $empresa,
        OrdemProducao $op,
        Pedido $pedido,
        PedidoItem $item,
    ): void {
        $linhas = $this->bom->derivar($empresa, $pedido, $item);
        $ordem = (int) OrdemProducaoMaterial::query()
            ->where('ordem_producao_id', $op->id)
            ->max('ordem');

        foreach ($linhas as $linha) {
            $produtoId = isset($linha['produto_id']) ? (int) $linha['produto_id'] : 0;
            $grupoId = isset($linha['grupo_id']) ? (int) $linha['grupo_id'] : 0;
            $exists = OrdemProducaoMaterial::query()
                ->where('ordem_producao_id', $op->id)
                ->when(
                    $produtoId > 0,
                    fn ($q) => $q->where('produto_id', $produtoId),
                    fn ($q) => $q->where('componente', $linha['componente'])->whereNull('produto_id'),
                )
                ->exists();
            if ($exists) {
                continue;
            }

            $ordem++;
            OrdemProducaoMaterial::query()->create([
                'empresa_id' => $empresa->id,
                'ordem_producao_id' => $op->id,
                'produto_id' => $produtoId > 0 ? $produtoId : null,
                'grupo_id' => $grupoId > 0 ? $grupoId : null,
                'qtde_planejada' => $linha['qtde'],
                'qtde_requisitada' => '0',
                'qtde_consumida' => '0',
                'qtde_retorno' => '0',
                'qtde_perda' => '0',
                'unidade' => $linha['unidade'],
                'componente' => $linha['componente'],
                'origem_texto' => $linha['origem_texto'],
                'ordem' => $ordem,
            ]);
        }
    }

    /**
     * OP já aberta: o grupo marcado no catálogo entra na linha, sem trocar um SKU já retirado.
     */
    private function sincronizarEscolhaGrupo(Empresa $empresa, OrdemProducao $op): void
    {
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            return;
        }
        $op->loadMissing(['pedido', 'pedidoItem', 'materiais']);
        if (! $op->pedido || ! $op->pedidoItem) {
            return;
        }

        $linhas = $this->bom->diagnostico($empresa, $op->pedido, $op->pedidoItem)['linhas'];
        $ordem = (int) $op->materiais->max('ordem');
        foreach ($linhas as $linha) {
            $grupoId = (int) ($linha['grupo_id'] ?? 0);
            $comp = (string) $linha['componente'];
            if (! in_array($comp, ['PAPEL', 'ACABAMENTO'], true)) {
                continue;
            }
            $mat = $op->materiais->first(
                fn (OrdemProducaoMaterial $m) => strtoupper((string) $m->componente) === $comp
            );
            $produtoId = (int) ($linha['produto_id'] ?? 0);
            if (! $mat) {
                $ordem++;
                $criada = OrdemProducaoMaterial::query()->create([
                    'empresa_id' => $empresa->id,
                    'ordem_producao_id' => $op->id,
                    'produto_id' => $produtoId > 0 ? $produtoId : null,
                    'grupo_id' => $grupoId > 0 ? $grupoId : null,
                    'qtde_planejada' => $linha['qtde'],
                    'qtde_requisitada' => '0',
                    'qtde_consumida' => '0',
                    'qtde_retorno' => '0',
                    'qtde_perda' => '0',
                    'unidade' => $linha['unidade'],
                    'componente' => $comp,
                    'origem_texto' => $linha['origem_texto'],
                    'ordem' => $ordem,
                ]);
                $op->materiais->push($criada);

                continue;
            }
            if ($mat->saida_movimento_id) {
                continue;
            }
            if ((int) $mat->produto_id > 0) {
                continue;
            }
            if ($grupoId > 0 && (int) $mat->grupo_id !== $grupoId) {
                $mat->grupo_id = $grupoId;
                $mat->save();
            }
        }
    }

    /**
     * Grava o SKU escolhido no material. Sem movimento e sem baixa.
     *
     * @return array<string, mixed>
     */
    public function escolherProduto(Empresa $empresa, OrdemProducao $op, int $materialId, ?int $produtoId, ?string $grupoMotivo = null): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP deve estar ABERTA ou EM_ANDAMENTO.'],
            ]);
        }

        $mat = OrdemProducaoMaterial::query()
            ->where('empresa_id', $empresa->id)
            ->where('ordem_producao_id', $op->id)
            ->where('id', $materialId)
            ->first();
        if (! $mat) {
            throw ValidationException::withMessages([
                'material_id' => ['Material não pertence a esta ordem.'],
            ]);
        }
        if ($mat->saida_movimento_id) {
            throw ValidationException::withMessages([
                'material_id' => ['Este item já saiu do estoque.'],
            ]);
        }
        $comp = strtoupper((string) $mat->componente);
        if (! in_array($comp, ['PAPEL', 'ACABAMENTO'], true)) {
            throw ValidationException::withMessages([
                'material_id' => ['Só papel e acabamento escolhem o item antes da saída.'],
            ]);
        }

        $id = (int) ($produtoId ?? 0);
        if ($id <= 0) {
            $mat->produto_id = null;
            $mat->motivo_grupo = null;
            $mat->save();

            return $this->show($op->fresh() ?? $op);
        }
        $noGrupo = $this->coleta->produtoEscolhaPermitido($empresa, $mat, $id);
        $motivo = trim((string) $grupoMotivo);
        $excecao = ! $noGrupo && $this->coleta->excecaoDeGrupoPermitida($empresa, $mat, $id, $motivo);
        if (! $noGrupo && ! $excecao) {
            throw ValidationException::withMessages([
                'produto_id' => [(int) $mat->grupo_id > 0
                    ? 'Escolha uma bobina do grupo do orçamento, ou informe o motivo para usar outro grupo.'
                    : 'Item não permitido nesta linha.'],
            ]);
        }
        $jaNaOp = OrdemProducaoMaterial::query()
            ->where('ordem_producao_id', $op->id)
            ->where('produto_id', $id)
            ->where('id', '!=', $mat->id)
            ->exists();
        if ($jaNaOp) {
            throw ValidationException::withMessages([
                'produto_id' => ['Este item já está em outra linha desta ordem.'],
            ]);
        }
        $mat->produto_id = $id;
        $mat->motivo_grupo = $excecao ? $motivo : null;
        $mat->save();

        return $this->show($op->fresh() ?? $op);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function volumesParaEscolha(Empresa $empresa, OrdemProducao $op, int $materialId, ?int $produtoId = null): array
    {
        return $this->coleta->volumesParaEscolha($empresa, $op, $materialId, $produtoId);
    }

    /**
     * Requisição de MP/EMB → SAIDA_PRODUCAO.
     *
     * @param  array{produto_id?: int, material_id?: int, qtde?: string|number, complementar?: bool, volumes?: list<array{lote_id?: int, qtde?: string}>, volumes_motivo?: string, grupo_motivo?: string}  $data
     * @return array<string, mixed>
     */
    public function requisitarMaterial(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP deve estar ABERTA ou EM_ANDAMENTO.'],
            ]);
        }

        $materialId = isset($data['material_id']) ? (int) $data['material_id'] : 0;
        $produtoId = isset($data['produto_id']) ? (int) $data['produto_id'] : 0;
        $complementar = (bool) ($data['complementar'] ?? false);
        $volumesIn = is_array($data['volumes'] ?? null) ? array_values($data['volumes']) : [];
        $produtoDosVolumes = $volumesIn !== []
            ? $this->coleta->produtoIdDosVolumes($empresa, $volumesIn)
            : null;

        // Complementar (reposição após perda) não reabre o gate — a 1ª saída do kit crítico já ocorreu.
        if (! $complementar) {
            $liberando = [];
            if ($materialId > 0) {
                $matGate = OrdemProducaoMaterial::query()
                    ->where('ordem_producao_id', $op->id)
                    ->where('id', $materialId)
                    ->first(['id', 'componente', 'produto_id']);
                if ($matGate) {
                    $compGate = strtoupper((string) $matGate->componente);
                    if (in_array($compGate, ['PAPEL', 'ACABAMENTO'], true)) {
                        $temSku = (int) $matGate->produto_id > 0
                            || $produtoId > 0
                            || $produtoDosVolumes !== null;
                        if ($temSku) {
                            $liberando[] = (int) $matGate->id;
                        }
                    }
                }
            }
            $this->assertProntidaoCriticaKit($empresa, $op, $liberando);
        }

        /** @var OrdemProducaoMaterial|null $matPendente */
        $matPendente = null;
        if ($materialId > 0) {
            $matPendente = OrdemProducaoMaterial::query()
                ->where('ordem_producao_id', $op->id)
                ->where('id', $materialId)
                ->first();
            if (! $matPendente) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material não pertence a esta OP.'],
                ]);
            }
            if ($matPendente->saida_movimento_id && ! $complementar) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material já requisitado. Use requisição complementar para o mesmo SKU.'],
                ]);
            }
            if ($complementar && ! $matPendente->saida_movimento_id) {
                throw ValidationException::withMessages([
                    'complementar' => ['Requisite a saída planejada antes de complementar.'],
                ]);
            }
            if (OrdemProducaoMaterial::foraDoKit((string) $matPendente->componente)) {
                $comp = strtoupper(trim((string) $matPendente->componente));
                throw ValidationException::withMessages([
                    'material_id' => [
                        $comp === 'CAIXA'
                            ? 'Caixa não sai pelo kit da ordem. Confirme na embalagem após concluir.'
                            : 'Tubete não sai pelo kit da ordem. A baixa é manual, por pacote.',
                    ],
                ]);
            }
            $produtoId = (int) $matPendente->produto_id;
            $matPendente->loadMissing('produto:id,controla_lote,grupo_id');
            $compEscolha = strtoupper((string) $matPendente->componente);
            $escolhaGrupo = $matPendente->saida_movimento_id === null
                && (int) $matPendente->produto_id <= 0
                && in_array($compEscolha, ['PAPEL', 'ACABAMENTO'], true);
            if ($volumesIn !== [] && ! $escolhaGrupo && $matPendente->produto && ! $matPendente->produto->controla_lote) {
                throw ValidationException::withMessages([
                    'volumes' => ['Este item não usa volume. Informe a quantidade.'],
                ]);
            }
            if (! $matPendente->saida_movimento_id && $produtoDosVolumes && $produtoDosVolumes !== $produtoId) {
                $produtoId = $produtoDosVolumes;
            }
            $pedidoProduto = isset($data['produto_id']) ? (int) $data['produto_id'] : 0;
            if ($escolhaGrupo) {
                $alvo = $produtoDosVolumes ?: $pedidoProduto;
                if ($alvo <= 0) {
                    $gravado = (int) $matPendente->produto_id;
                    if ($gravado > 0 && $this->coleta->produtoEscolhaPermitido($empresa, $matPendente, $gravado)) {
                        $alvo = $gravado;
                    }
                }
                $motivoTentativa = trim((string) ($data['grupo_motivo'] ?? ''));
                $noGrupo = $alvo > 0 && $this->coleta->produtoEscolhaPermitido($empresa, $matPendente, $alvo);
                $excecao = ! $noGrupo && $alvo > 0 && $this->coleta->excecaoDeGrupoPermitida($empresa, $matPendente, $alvo, $motivoTentativa);
                if (! $noGrupo && ! $excecao) {
                    throw ValidationException::withMessages([
                        'produto_id' => ['Escolha uma bobina do grupo do orçamento, ou informe o motivo para usar outro grupo.'],
                    ]);
                }
                $produtoId = $alvo;
            } elseif (! $matPendente->saida_movimento_id
                && $produtoDosVolumes === null
                && $pedidoProduto > 0
                && $pedidoProduto !== $produtoId
            ) {
                if (! $this->coleta->produtoAlternativoPermitido($empresa, $matPendente, $pedidoProduto)) {
                    throw ValidationException::withMessages([
                        'produto_id' => ['Este produto não corresponde à polegada ou à medida aprovada.'],
                    ]);
                }
                $produtoId = $pedidoProduto;
            }
        }

        // UN/KG etc.: qtde do cliente (ou planejada se omitida). Bobina: ver após carregar o SKU.
        $qtdeRaw = $data['qtde'] ?? null;
        if (($qtdeRaw === null || $qtdeRaw === '') && $matPendente) {
            $qtdeRaw = (string) $matPendente->qtde_planejada;
        }

        $qtde = PadraoDecimal::parseStrict((string) ($qtdeRaw ?? ''), PadraoDecimal::SCALE_QTY);
        if ($produtoId <= 0 || $qtde === null || bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            throw ValidationException::withMessages([
                'qtde' => ['Informe produto e quantidade válidos.'],
            ]);
        }

        /** @var Produto|null $produto */
        $produto = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('id', $produtoId)
            ->first();
        if (! $produto) {
            throw ValidationException::withMessages([
                'produto_id' => ['Produto não encontrado nesta empresa.'],
            ]);
        }

        // Bobina na 1ª saída da linha: necessidade = qtde_planejada.
        // Soma dos volumes do cliente não redefine a cobertura (pode sobrar; não pode faltar).
        if ($matPendente && ! $complementar && $this->coleta->baixaVolumeInteiro($produto)) {
            $planejada = PadraoDecimal::parseStrict(
                (string) $matPendente->qtde_planejada,
                PadraoDecimal::SCALE_QTY
            );
            if ($planejada === null || bccomp($planejada, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'qtde' => ['Informe produto e quantidade válidos.'],
                ]);
            }
            $qtde = $planejada;
        }

        $this->congelamento->assertProdutoLivre($empresa, $produto->id, 'saída para produção');

        $motivoGrupo = trim((string) ($data['grupo_motivo'] ?? ''));
        if ($motivoGrupo === '' && $matPendente) {
            $motivoGrupo = trim((string) ($matPendente->motivo_grupo ?? ''));
        }
        $grupoLinha = $matPendente ? (int) $matPendente->grupo_id : 0;
        $foraDoGrupo = $grupoLinha > 0 && (int) ($produto->grupo_id ?? 0) !== $grupoLinha;
        if ($foraDoGrupo && mb_strlen($motivoGrupo) < 3) {
            throw ValidationException::withMessages([
                'grupo_motivo' => ['Informe o motivo para usar bobina de outro grupo (mínimo 3 caracteres).'],
            ]);
        }

        $volumes = $volumesIn;
        $necessidadeBobina = $qtde;
        if ($this->coleta->baixaVolumeInteiro($produto)) {
            if ($volumes !== []) {
                $this->coleta->assertVolumesInteiros($empresa, $produto, $volumes);
                $this->coleta->assertVolumesCobremNecessidade(
                    $empresa,
                    $op,
                    $produto,
                    $necessidadeBobina,
                    $volumes,
                );
                $qtde = $this->coleta->somarVolumes($volumes);
            } else {
                $plano = $this->coleta->planejarBobinaInteira($empresa, $op, $produto, $necessidadeBobina);
                if (! $plano['cobre'] || $plano['volumes'] === []) {
                    throw ValidationException::withMessages([
                        'qtde' => ['Não há bobinas suficientes para cobrir a metragem nesta largura. A baixa é do volume inteiro.'],
                    ]);
                }
                $volumes = $plano['volumes'];
                $qtde = $plano['qtde'];
            }
        }
        $this->assertQuantidadeInteira($produto, $qtde);
        $volumesMotivo = isset($data['volumes_motivo']) ? trim((string) $data['volumes_motivo']) : '';
        $produtoLinhaId = $matPendente ? (int) $matPendente->produto_id : $produtoId;
        if ($volumes !== [] && $produtoLinhaId === (int) $produto->id) {
            $this->coleta->validarOverride(
                $empresa,
                $op,
                $produto,
                $necessidadeBobina,
                $volumes,
                $volumesMotivo,
            );
        }
        $override = false;
        if ($volumes !== [] && $produto->controla_lote) {
            if ($this->coleta->baixaVolumeInteiro($produto)) {
                $planoSug = $this->coleta->planejarBobinaInteira($empresa, $op, $produto, $necessidadeBobina);
                $override = ! $this->saldos->alocacoesIguais($planoSug['volumes'], $volumes);
            } else {
                $override = ! $this->saldos->alocacoesIguais(
                    $this->saldos->sugerirAlocacaoSaida($empresa, $produto, $qtde),
                    $volumes
                );
            }
        }

        $op = DB::transaction(function () use (
            $empresa, $op, $produto, $qtde, $matPendente, $complementar, $volumes, $volumesMotivo, $override, $foraDoGrupo, $motivoGrupo, $necessidadeBobina
        ) {
            $op = OrdemProducao::query()->lockForUpdate()->findOrFail($op->id);

            $mat = $matPendente
                ? OrdemProducaoMaterial::query()->lockForUpdate()->findOrFail($matPendente->id)
                : OrdemProducaoMaterial::query()
                    ->where('ordem_producao_id', $op->id)
                    ->where('produto_id', $produto->id)
                    ->lockForUpdate()
                    ->first();

            $mesmoSkuJaBaixado = $mat && $mat->saida_movimento_id;
            if ($mesmoSkuJaBaixado && ! $complementar && $matPendente) {
                throw ValidationException::withMessages([
                    'produto_id' => ['Material já requisitado nesta OP. Use requisição complementar para o mesmo SKU.'],
                ]);
            }
            $fazerComplementar = $mesmoSkuJaBaixado && ($complementar || ! $matPendente);

            // Plano de partida ANTES da baixa — após SAIDA o comprimento do pai zera no writer.
            if ($matPendente) {
                $this->corrigirPlanejadaSeMetragemVazada($matPendente, $op);
                $necessidadeBobina = PadraoDecimal::roundHalfUp(
                    (string) $matPendente->qtde_planejada,
                    PadraoDecimal::SCALE_QTY
                );
            }
            $planosPartida = $this->planosPartidaDosVolumes(
                $empresa,
                $op,
                $produto,
                $volumes,
                $necessidadeBobina
            );

            $ano = (int) now()->year;
            $codigoMov = $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5);
            $aplicado = $this->saldos->aplicarSaida(
                $empresa,
                $produto,
                $qtde,
                null,
                $volumes !== [] ? $volumes : null
            );

            $obs = ($fazerComplementar ? 'Complemento para ' : 'Saída para ').$op->codigo;
            if ($override && $volumesMotivo !== '') {
                $obs .= ' · Volume fora da sugestão FEFO: '.$volumesMotivo;
            }
            if ($foraDoGrupo && $motivoGrupo !== '') {
                $obs .= ' · Bobina de outro grupo: '.$motivoGrupo;
            }

            $mov = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $codigoMov,
                'tipo' => EstoqueMovimento::TIPO_SAIDA_PRODUCAO,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => $obs,
            ]);

            $ordemItem = 1;
            foreach ($aplicado['alocacoes'] as $aloc) {
                $qtdeLinha = (string) $aloc['qtde'];
                $valorLinha = PadraoDecimal::roundHalfUp(
                    bcmul($qtdeLinha, $aplicado['valor_unitario'], PadraoDecimal::SCALE_UNIT_PRICE + 4),
                    PadraoDecimal::SCALE_MONEY
                );
                EstoqueMovimentoItem::query()->create([
                    'movimento_id' => $mov->id,
                    'produto_id' => $produto->id,
                    'lote_id' => $aloc['lote_id'] ?? null,
                    'qtde' => $qtdeLinha,
                    'unidade' => $produto->unidade_interna ?? 'UN',
                    'valor_unitario' => $aplicado['valor_unitario'],
                    'valor_total' => $valorLinha,
                    'custo_medio_apos' => $aplicado['custo_medio_apos'],
                    'ordem' => $ordemItem,
                ]);
                $ordemItem++;
            }

            if (! $mat) {
                $ordem = (int) OrdemProducaoMaterial::query()
                    ->where('ordem_producao_id', $op->id)
                    ->max('ordem') + 1;
                OrdemProducaoMaterial::query()->create([
                    'empresa_id' => $empresa->id,
                    'ordem_producao_id' => $op->id,
                    'produto_id' => $produto->id,
                    'qtde_planejada' => $qtde,
                    'qtde_requisitada' => $qtde,
                    'qtde_consumida' => '0',
                    'qtde_retorno' => '0',
                    'qtde_perda' => '0',
                    'unidade' => $produto->unidade_interna ?? 'UN',
                    'componente' => 'MANUAL',
                    'saida_movimento_id' => $mov->id,
                    'ordem' => max(1, $ordem),
                ]);
            } elseif ($fazerComplementar) {
                $mat->qtde_requisitada = PadraoDecimal::roundHalfUp(
                    bcadd((string) $mat->qtde_requisitada, $qtde, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
                $mat->unidade = $produto->unidade_interna ?? 'UN';
                if ($planosPartida !== []) {
                    $atuais = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
                    $mat->partida_prevista = array_values(array_merge($atuais, $planosPartida));
                }
                $mat->save();
            } else {
                if (bccomp((string) $mat->qtde_planejada, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    $mat->qtde_planejada = $qtde;
                }
                $mat->produto_id = $produto->id;
                $mat->motivo_grupo = $foraDoGrupo ? $motivoGrupo : null;
                $mat->qtde_requisitada = $qtde;
                $mat->saida_movimento_id = $mov->id;
                // BOM do papel é M2: não sobrescrever com unidade_interna M do SKU
                // (quebraria Precisa·Saiu·Passa e a alocação C_u).
                $unMat = strtoupper(str_replace('²', '2', (string) ($mat->unidade ?? '')));
                if ($unMat === '' || $unMat === 'UN') {
                    $mat->unidade = $produto->unidade_interna ?? 'UN';
                }
                $mat->partida_prevista = $planosPartida === [] ? null : $planosPartida;
                $mat->save();
            }

            if ($op->status === OrdemProducao::STATUS_ABERTA) {
                $op->status = OrdemProducao::STATUS_EM_ANDAMENTO;
                $op->iniciada_em = $op->iniciada_em ?? now();
            }
            if ($op->insumos_entregues_em !== null) {
                $op->insumos_entregues_em = null;
                $op->insumos_entregues_por = null;
                $op->insumos_recebidos_nome = null;
            }
            if ($op->isDirty()) {
                $op->save();
            }

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Requisita todas as linhas pendentes (qtde_planejada).
     * Pré-checa saldo de todas as linhas — não baixa parcialmente se alguma faltar.
     *
     * @return array<string, mixed>
     */
    public function requisitarPendentes(Empresa $empresa, OrdemProducao $op): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP deve estar ABERTA ou EM_ANDAMENTO.'],
            ]);
        }

        // Papel/acabamento do kit sem SKU ou sem saldo bloqueiam qualquer baixa em lote.
        $this->assertProntidaoCriticaKit($empresa, $op);

        $pendentes = OrdemProducaoMaterial::query()
            ->with('produto:id,codigo,controla_lote,grupo_id,unidade_interna')
            ->where('ordem_producao_id', $op->id)
            ->whereNull('saida_movimento_id')
            ->where('qtde_planejada', '>', 0)
            ->orderBy('ordem')
            ->get()
            ->reject(fn (OrdemProducaoMaterial $mat): bool => OrdemProducaoMaterial::foraDoKit((string) $mat->componente))
            ->values();

        if ($pendentes->isEmpty()) {
            throw ValidationException::withMessages([
                'materiais' => ['Não há materiais pendentes para requisitar.'],
            ]);
        }

        $this->assertSaldoSuficienteParaPendentes($empresa, $op, $pendentes);

        foreach ($pendentes as $mat) {
            $this->requisitarMaterial($empresa, $op->fresh(), [
                'material_id' => $mat->id,
                'qtde' => (string) $mat->qtde_planejada,
            ]);
        }

        return $this->show($op->fresh());
    }

    /**
     * Papel e acabamento do kit precisam de SKU + saldo antes de qualquer SAIDA_PRODUCAO.
     * Linhas desta requisição que já trazem SKU/volumes entram em $liberandoMaterialIds.
     *
     * @param  list<int>  $liberandoMaterialIds
     */
    private function assertProntidaoCriticaKit(Empresa $empresa, OrdemProducao $op, array $liberandoMaterialIds = []): void
    {
        $liberando = array_values(array_unique(array_map('intval', $liberandoMaterialIds)));

        $criticos = OrdemProducaoMaterial::query()
            ->with('produto:id,codigo,controla_lote,grupo_id,unidade_interna')
            ->where('ordem_producao_id', $op->id)
            ->whereNull('saida_movimento_id')
            ->where('qtde_planejada', '>', 0)
            ->orderBy('ordem')
            ->get()
            ->filter(function (OrdemProducaoMaterial $mat): bool {
                return in_array(strtoupper((string) $mat->componente), ['PAPEL', 'ACABAMENTO'], true);
            })
            ->values();

        if ($criticos->isEmpty()) {
            return;
        }

        $faltamEscolha = [];
        $faltamSaldo = [];

        foreach ($criticos as $mat) {
            $id = (int) $mat->id;
            if (in_array($id, $liberando, true)) {
                continue;
            }

            $rotulo = strtoupper((string) $mat->componente) === 'PAPEL' ? 'papel' : 'acabamento';
            $produtoId = (int) $mat->produto_id;
            if ($produtoId <= 0 || ! $mat->produto) {
                $faltamEscolha[$rotulo] = true;

                continue;
            }

            $planejada = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
            $produto = $mat->produto;
            if ($this->coleta->baixaVolumeInteiro($produto)) {
                $plano = $this->coleta->planejarBobinaInteira($empresa, $op, $produto, $planejada);
                if (! $plano['cobre']) {
                    $faltamSaldo[$rotulo] = true;
                }

                continue;
            }

            $disponivel = EstoqueSaldo::query()
                ->where('empresa_id', $empresa->id)
                ->where('produto_id', $produto->id)
                ->value('qtde');
            $disponivel = PadraoDecimal::roundHalfUp((string) ($disponivel ?? '0'), PadraoDecimal::SCALE_QTY);
            if (bccomp($disponivel, $planejada, PadraoDecimal::SCALE_QTY) < 0) {
                $faltamSaldo[$rotulo] = true;
            }
        }

        $msgs = [];
        if ($faltamEscolha !== []) {
            $quais = array_keys($faltamEscolha);
            $msgs[] = count($quais) === 2
                ? 'Escolha o papel e o acabamento antes de confirmar a saída.'
                : ($quais[0] === 'papel'
                    ? 'Escolha o papel antes de confirmar a saída.'
                    : 'Escolha o acabamento antes de confirmar a saída.');
        }
        if ($faltamSaldo !== []) {
            $quais = array_keys($faltamSaldo);
            $msgs[] = count($quais) === 2
                ? 'Sem estoque suficiente de papel e acabamento — não confirme a saída enquanto faltar material.'
                : ($quais[0] === 'papel'
                    ? 'Sem estoque suficiente de papel — não confirme a saída enquanto faltar material.'
                    : 'Sem estoque suficiente de acabamento — não confirme a saída enquanto faltar material.');
        }

        if ($msgs !== []) {
            throw ValidationException::withMessages([
                'materiais' => $msgs,
            ]);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, OrdemProducaoMaterial>  $pendentes
     */
    private function assertSaldoSuficienteParaPendentes(Empresa $empresa, OrdemProducao $op, $pendentes): void
    {
        $produtoIds = $pendentes->pluck('produto_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $saldos = EstoqueSaldo::query()
            ->where('empresa_id', $empresa->id)
            ->whereIn('produto_id', $produtoIds)
            ->get(['produto_id', 'qtde'])
            ->keyBy('produto_id');

        // Soma necessidade por SKU (várias linhas do mesmo produto).
        // Bobina: a saída é a soma dos volumes inteiros, não o m² planejado.
        $necessidadePorSku = [];
        $faltas = [];
        foreach ($pendentes as $mat) {
            $pid = (int) $mat->produto_id;
            $linha = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
            $produto = $mat->produto;
            if ($produto && $this->coleta->baixaVolumeInteiro($produto)) {
                $plano = $this->coleta->planejarBobinaInteira($empresa, $op, $produto, $linha);
                if (! $plano['cobre']) {
                    $codigo = $produto->codigo ?? (string) $pid;
                    $faltas[$pid] = "{$codigo}: não há bobinas inteiras suficientes nesta largura";

                    continue;
                }
                $linha = $plano['qtde'];
            }
            $necessidadePorSku[$pid] = isset($necessidadePorSku[$pid])
                ? bcadd($necessidadePorSku[$pid], $linha, PadraoDecimal::SCALE_QTY)
                : $linha;
        }

        foreach ($pendentes as $mat) {
            $pid = (int) $mat->produto_id;
            if (isset($faltas[$pid]) || ! isset($necessidadePorSku[$pid])) {
                continue;
            }
            $disponivel = $saldos->get($pid)
                ? PadraoDecimal::roundHalfUp((string) $saldos->get($pid)->qtde, PadraoDecimal::SCALE_QTY)
                : PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
            $necessidade = $necessidadePorSku[$pid];
            if (bccomp($disponivel, $necessidade, PadraoDecimal::SCALE_QTY) < 0) {
                $codigo = $mat->produto?->codigo ?? (string) $pid;
                $faltante = PadraoDecimal::roundHalfUp(
                    bcsub($necessidade, $disponivel, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
                $faltas[$pid] = "{$codigo}: precisa {$necessidade}, disponível {$disponivel} (falta {$faltante})";
            }
        }

        if ($faltas !== []) {
            throw ValidationException::withMessages([
                'materiais' => [
                    'Saldo insuficiente para requisitar todas as saídas — nenhuma baixa foi feita. '
                    .implode('; ', array_values($faltas))
                    .'. Abasteça o estoque (Compras) e tente de novo.',
                ],
            ]);
        }
    }

    /**
     * Avaria na separação: material já baixado, danificado antes da máquina.
     * Não escreve saldo (já saiu em SAIDA_PRODUCAO). Não é perda de processo.
     * Com volumes[]: amarra o lote físico (OP) e soma em qtde_avaria.
     *
     * @param  array{material_id?: int, qtde?: mixed, motivo?: string, volumes?: list<array{lote_id?: int, qtde?: mixed}>}  $data
     * @return array<string, mixed>
     */
    public function registrarAvaria(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP deve estar ABERTA ou EM_ANDAMENTO.'],
            ]);
        }

        $materialId = isset($data['material_id']) ? (int) $data['material_id'] : 0;
        $volumesIn = is_array($data['volumes'] ?? null) ? array_values($data['volumes']) : [];
        $motivo = trim((string) ($data['motivo'] ?? ''));
        $qtdeRaw = $data['qtde'] ?? null;
        $qtde = $qtdeRaw !== null && $qtdeRaw !== ''
            ? PadraoDecimal::parseStrict((string) $qtdeRaw, PadraoDecimal::SCALE_QTY)
            : null;

        if ($materialId <= 0) {
            throw ValidationException::withMessages([
                'material_id' => ['Informe a linha de material.'],
            ]);
        }
        if ($volumesIn === [] && ($qtde === null || bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) < 0)) {
            throw ValidationException::withMessages([
                'qtde' => ['Informe a quantidade de avaria (zero limpa o apontamento) ou o volume.'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $op, $materialId, $qtde, $motivo, $volumesIn) {
            $op = OrdemProducao::query()->lockForUpdate()->findOrFail($op->id);
            if ($op->empresa_id !== $empresa->id) {
                abort(404);
            }

            $mat = OrdemProducaoMaterial::query()
                ->where('ordem_producao_id', $op->id)
                ->where('id', $materialId)
                ->lockForUpdate()
                ->first();
            if (! $mat) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material não pertence a esta OP.'],
                ]);
            }
            if (! $mat->saida_movimento_id) {
                throw ValidationException::withMessages([
                    'material_id' => ['Requisite a saída antes de apontar avaria — o material precisa ter saído do estoque.'],
                ]);
            }

            $req = (string) $mat->qtde_requisitada;

            if ($volumesIn !== []) {
                if (mb_strlen($motivo) < 3) {
                    throw ValidationException::withMessages([
                        'motivo' => ['Informe o motivo da avaria (mínimo 3 caracteres).'],
                    ]);
                }
                if (! $mat->produto_id) {
                    throw ValidationException::withMessages([
                        'material_id' => ['Material sem SKU para amarrar volume.'],
                    ]);
                }

                // Teto = ainda fora no lote (não só Passa) — perda pode ferir produção.
                $foraPorLote = $this->coleta->qtdeAindaForaPorLote(
                    $empresa,
                    $op,
                    (int) $mat->produto_id,
                    $mat
                );

                /** @var array<int, array{lote_id: int, qtde: string, motivo: string}> $lotes */
                $lotes = [];
                foreach (is_array($mat->avaria_lotes) ? $mat->avaria_lotes : [] as $row) {
                    $lid = (int) ($row['lote_id'] ?? 0);
                    $q = PadraoDecimal::roundHalfUp((string) ($row['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
                    if ($lid > 0 && bccomp($q, '0', PadraoDecimal::SCALE_QTY) > 0) {
                        $lotes[$lid] = [
                            'lote_id' => $lid,
                            'qtde' => $q,
                            'motivo' => (string) ($row['motivo'] ?? $mat->motivo_avaria ?? ''),
                        ];
                    }
                }

                /** @var array<int, string> $qAddPorLote parcela nova desta chamada */
                $qAddPorLote = [];
                foreach ($volumesIn as $row) {
                    $lid = (int) ($row['lote_id'] ?? 0);
                    $qAdd = PadraoDecimal::parseStrict((string) ($row['qtde'] ?? ''), PadraoDecimal::SCALE_QTY);
                    if ($lid <= 0 || $qAdd === null || bccomp($qAdd, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                        throw ValidationException::withMessages([
                            'volumes' => ['Informe lote_id e quantidade positiva para cada volume avariado.'],
                        ]);
                    }
                    $disponivel = $foraPorLote[$lid] ?? '0';
                    if (bccomp($qAdd, $disponivel, PadraoDecimal::SCALE_QTY) > 0) {
                        throw ValidationException::withMessages([
                            'volumes' => ["Volume {$lid}: avaria ({$qAdd}) excede o que ainda está fora e sem perda ({$disponivel})."],
                        ]);
                    }
                    $prev = $lotes[$lid]['qtde'] ?? '0';
                    $lotes[$lid] = [
                        'lote_id' => $lid,
                        'qtde' => PadraoDecimal::roundHalfUp(
                            bcadd($prev, $qAdd, PadraoDecimal::SCALE_QTY + 4),
                            PadraoDecimal::SCALE_QTY
                        ),
                        'motivo' => $motivo,
                    ];
                    $foraPorLote[$lid] = PadraoDecimal::roundHalfUp(
                        bcsub($disponivel, $qAdd, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );
                    $qAddPorLote[$lid] = PadraoDecimal::roundHalfUp(
                        bcadd($qAddPorLote[$lid] ?? '0', $qAdd, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );
                }

                $soma = '0';
                $lista = [];
                foreach ($lotes as $row) {
                    $soma = bcadd($soma, $row['qtde'], PadraoDecimal::SCALE_QTY + 4);
                    $lista[] = $row;
                }
                $soma = PadraoDecimal::roundHalfUp($soma, PadraoDecimal::SCALE_QTY);
                if (bccomp($soma, $req, PadraoDecimal::SCALE_QTY) > 0) {
                    throw ValidationException::withMessages([
                        'qtde' => ["Avaria ({$soma}) não pode exceder o requisitado ({$req})."],
                    ]);
                }

                $mat->avaria_lotes = $lista === [] ? null : array_values($lista);
                $mat->qtde_avaria = $soma;
                $mat->motivo_avaria = $motivo;
                $mat->avaria_em = now();
                $mat->avaria_por = Auth::id();
                $this->aplicarAvariaNosPlanosPartida($mat, $qAddPorLote);
                $mat->save();

                return $op;
            }

            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) > 0 && mb_strlen($motivo) < 3) {
                throw ValidationException::withMessages([
                    'motivo' => ['Informe o motivo da avaria (mínimo 3 caracteres).'],
                ]);
            }
            if (bccomp($qtde, $req, PadraoDecimal::SCALE_QTY) > 0) {
                throw ValidationException::withMessages([
                    'qtde' => ["Avaria ({$qtde}) não pode exceder o requisitado ({$req})."],
                ]);
            }

            // SKU com volume: amarra a perda nos lotes ainda fora (FEFO do pool),
            // para não deixar qtde_avaria órfã de avaria_lotes (devolver/ficha).
            if (
                bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) > 0
                && $mat->produto
                && $mat->produto->controla_lote
            ) {
                $foraPorLote = $this->coleta->qtdeAindaForaPorLote(
                    $empresa,
                    $op,
                    (int) $mat->produto_id,
                    $mat
                );
                $restante = $qtde;
                /** @var list<array{lote_id: int, qtde: string, motivo: string}> $lista */
                $lista = [];
                foreach (is_array($mat->avaria_lotes) ? $mat->avaria_lotes : [] as $row) {
                    $lid = (int) ($row['lote_id'] ?? 0);
                    $qPrev = PadraoDecimal::roundHalfUp((string) ($row['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
                    if ($lid > 0 && bccomp($qPrev, '0', PadraoDecimal::SCALE_QTY) > 0) {
                        $lista[$lid] = [
                            'lote_id' => $lid,
                            'qtde' => $qPrev,
                            'motivo' => (string) ($row['motivo'] ?? $motivo),
                        ];
                    }
                }
                foreach ($foraPorLote as $lid => $disp) {
                    if (bccomp($restante, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                        break;
                    }
                    $lid = (int) $lid;
                    $disp = PadraoDecimal::roundHalfUp((string) $disp, PadraoDecimal::SCALE_QTY);
                    if ($lid <= 0 || bccomp($disp, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                        continue;
                    }
                    $take = bccomp($restante, $disp, PadraoDecimal::SCALE_QTY) <= 0 ? $restante : $disp;
                    $prev = $lista[$lid]['qtde'] ?? '0';
                    $lista[$lid] = [
                        'lote_id' => $lid,
                        'qtde' => PadraoDecimal::roundHalfUp(
                            bcadd($prev, $take, PadraoDecimal::SCALE_QTY + 4),
                            PadraoDecimal::SCALE_QTY
                        ),
                        'motivo' => $motivo,
                    ];
                    $restante = PadraoDecimal::roundHalfUp(
                        bcsub($restante, $take, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );
                }
                if (bccomp($restante, '0', PadraoDecimal::SCALE_QTY) > 0) {
                    throw ValidationException::withMessages([
                        'qtde' => ['Não há volume fora da prateleira suficiente para amarrar esta avaria.'],
                    ]);
                }
                /** @var array<int, string> $qAddPorLote */
                $qAddPorLote = [];
                foreach ($lista as $lid => $row) {
                    $prevHad = '0';
                    foreach (is_array($mat->avaria_lotes) ? $mat->avaria_lotes : [] as $old) {
                        if ((int) ($old['lote_id'] ?? 0) === (int) $lid) {
                            $prevHad = PadraoDecimal::roundHalfUp((string) ($old['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
                            break;
                        }
                    }
                    $delta = PadraoDecimal::roundHalfUp(
                        bcsub($row['qtde'], $prevHad, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );
                    if (bccomp($delta, '0', PadraoDecimal::SCALE_QTY) > 0) {
                        $qAddPorLote[(int) $lid] = $delta;
                    }
                }
                $mat->avaria_lotes = array_values($lista);
                $mat->qtde_avaria = $qtde;
                $mat->motivo_avaria = $motivo;
                $mat->avaria_em = now();
                $mat->avaria_por = Auth::id();
                $this->aplicarAvariaNosPlanosPartida($mat, $qAddPorLote);
                $mat->save();

                return $op;
            }

            $mat->qtde_avaria = $qtde;
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                $mat->motivo_avaria = null;
                $mat->avaria_em = null;
                $mat->avaria_por = null;
                $mat->avaria_lotes = null;
            } else {
                $mat->motivo_avaria = $motivo;
                $mat->avaria_em = now();
                $mat->avaria_por = Auth::id();
            }
            $mat->save();

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Rebuild partida_prevista pendente: perda Sobra → Refile → Produção.
     *
     * @param  array<int, string>  $qAddPorLote
     */
    private function aplicarAvariaNosPlanosPartida(OrdemProducaoMaterial $mat, array $qAddPorLote): void
    {
        if ($qAddPorLote === []) {
            return;
        }
        $planos = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
        if ($planos === []) {
            return;
        }
        $out = [];
        foreach ($planos as $plano) {
            if (! is_array($plano)) {
                continue;
            }
            $pai = (int) ($plano['lote_pai_id'] ?? 0);
            $st = (string) ($plano['status'] ?? '');
            $qAdd = $pai > 0 ? ($qAddPorLote[$pai] ?? null) : null;
            if ($st === 'pendente' && $qAdd !== null && bccomp($qAdd, '0', PadraoDecimal::SCALE_QTY) > 0) {
                $r = PartidaBobina::aplicarAvariaPrioridadeRetorno($plano, $qAdd);
                $out[] = $r['plano'];
            } else {
                $out[] = $plano;
            }
        }
        $mat->partida_prevista = $out === [] ? null : array_values($out);
    }

    /**
     * Após avaria: complementar só se a produção alocada (Σ area_consumida) ficou abaixo do Precisa.
     * Perda só em Sobra/Refile (audit) não pede complementar. Sem plano: qualquer avaria (legado).
     */
    private function materialPrecisaComplementar(OrdemProducaoMaterial $mat): bool
    {
        $avaria = PadraoDecimal::roundHalfUp((string) ($mat->qtde_avaria ?? '0'), PadraoDecimal::SCALE_QTY);
        if (bccomp($avaria, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return false;
        }
        $planos = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
        $somaProd = '0';
        $temPlano = false;
        $feriuProducao = false;
        $temAvariaNoPlano = false;
        foreach ($planos as $plano) {
            if (! is_array($plano)) {
                continue;
            }
            $st = (string) ($plano['status'] ?? '');
            if (! in_array($st, ['pendente', 'devolvido', 'consumido'], true)) {
                continue;
            }
            $temPlano = true;
            $somaProd = bcadd(
                $somaProd,
                (string) ($plano['area_consumida'] ?? '0'),
                PadraoDecimal::SCALE_QTY + 4
            );
            $audit = is_array($plano['avaria_aplicada'] ?? null) ? $plano['avaria_aplicada'] : null;
            if ($audit !== null
                && bccomp((string) ($audit['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                $temAvariaNoPlano = true;
                if (bccomp((string) ($audit['baldes']['producao'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                    $feriuProducao = true;
                }
            }
        }
        if (! $temPlano) {
            return true;
        }
        // Perda só no retorno (Passa/refile): produção intacta — não complementar.
        if ($temAvariaNoPlano && ! $feriuProducao) {
            return false;
        }
        $precisa = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
        $somaProd = PadraoDecimal::roundHalfUp($somaProd, PadraoDecimal::SCALE_QTY);
        // Tol. 0,05 m² — arredondamento L×C vs planejada.
        $faltando = PadraoDecimal::roundHalfUp(
            bcsub($precisa, $somaProd, PadraoDecimal::SCALE_QTY + 4),
            PadraoDecimal::SCALE_QTY
        );

        return bccomp($faltando, '0.0500', PadraoDecimal::SCALE_QTY) > 0;
    }

    /**
     * Devolve à prateleira material já baixado (antes de concluir a OP).
     * MOV ENTRADA_SOBRA + reduz qtde_requisitada. Sem segundo writer.
     *
     * @param  array{material_id?: int, qtde?: mixed, motivo?: string, volumes?: list<array{lote_id?: int, qtde?: mixed}>, locais?: list<array<string, mixed>>}  $data
     * @return array<string, mixed>
     */
    public function devolverMaterial(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível devolver material com a OP aberta ou em andamento.'],
            ]);
        }

        $materialId = isset($data['material_id']) ? (int) $data['material_id'] : 0;
        $motivo = trim((string) ($data['motivo'] ?? ''));
        $volumesIn = is_array($data['volumes'] ?? null) ? array_values($data['volumes']) : [];

        if ($materialId <= 0) {
            throw ValidationException::withMessages([
                'material_id' => ['Informe o material a devolver.'],
            ]);
        }
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages([
                'motivo' => ['Informe o motivo da devolução (mínimo 3 caracteres).'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $op, $materialId, $motivo, $volumesIn, $data) {
            $op = OrdemProducao::query()->lockForUpdate()->findOrFail($op->id);
            if ($op->empresa_id !== $empresa->id) {
                abort(404);
            }
            if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Só é possível devolver material com a OP aberta ou em andamento.'],
                ]);
            }

            $mat = OrdemProducaoMaterial::query()
                ->with('produto')
                ->where('ordem_producao_id', $op->id)
                ->where('id', $materialId)
                ->lockForUpdate()
                ->first();
            if (! $mat || ! $mat->produto) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material não pertence a esta OP.'],
                ]);
            }

            // Garante plano «Passa»/partida antes de materializar (OPs antigas / JSON vazio).
            $this->garantirPartidaPrevistaHidratada($empresa, $op, $mat);
            $mat->refresh();

            $req = PadraoDecimal::roundHalfUp((string) $mat->qtde_requisitada, PadraoDecimal::SCALE_QTY);
            if (bccomp($req, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'material_id' => ['Este material não tem quantidade fora do estoque para devolver.'],
                ]);
            }

            $produto = $mat->produto;
            $disponiveis = $this->coleta->volumesADevolver($empresa, $op, (int) $produto->id, $mat);
            $dispPorLote = [];
            foreach ($disponiveis as $v) {
                $lid = (int) ($v['lote_id'] ?? 0);
                $dispPorLote[$lid] = PadraoDecimal::roundHalfUp((string) $v['qtde_retirar'], PadraoDecimal::SCALE_QTY);
            }

            $alocacoes = [];
            if ($volumesIn !== []) {
                if (! $produto->controla_lote) {
                    throw ValidationException::withMessages([
                        'volumes' => ['Este SKU não controla volume — informe só a quantidade.'],
                    ]);
                }
                $vistos = [];
                $soma = '0';
                foreach ($volumesIn as $idx => $row) {
                    if (! is_array($row)) {
                        throw ValidationException::withMessages([
                            "volumes.{$idx}" => ['Volume inválido.'],
                        ]);
                    }
                    $loteId = (int) ($row['lote_id'] ?? 0);
                    $q = PadraoDecimal::parseStrict((string) ($row['qtde'] ?? ''), PadraoDecimal::SCALE_QTY);
                    if ($loteId <= 0 || isset($vistos[$loteId]) || $q === null || bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                        throw ValidationException::withMessages([
                            "volumes.{$idx}" => ['Informe cada volume uma vez, com quantidade > 0.'],
                        ]);
                    }
                    $max = $dispPorLote[$loteId] ?? '0';
                    if (bccomp($q, $max, PadraoDecimal::SCALE_QTY) > 0) {
                        throw ValidationException::withMessages([
                            "volumes.{$idx}.qtde" => ["Só há {$max} deste volume ainda fora do estoque nesta OP."],
                        ]);
                    }
                    $vistos[$loteId] = true;
                    $soma = bcadd($soma, $q, PadraoDecimal::SCALE_QTY + 4);
                    $alocacoes[] = ['lote_id' => $loteId, 'qtde' => PadraoDecimal::roundHalfUp($q, PadraoDecimal::SCALE_QTY)];
                }
                $qtde = PadraoDecimal::roundHalfUp($soma, PadraoDecimal::SCALE_QTY);
            } else {
                $qtde = PadraoDecimal::parseStrict((string) ($data['qtde'] ?? ''), PadraoDecimal::SCALE_QTY);
                if ($qtde === null || bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    throw ValidationException::withMessages([
                        'qtde' => ['Informe a quantidade a devolver ou marque os volumes.'],
                    ]);
                }
                if ($produto->controla_lote && $disponiveis !== []) {
                    throw ValidationException::withMessages([
                        'volumes' => ['Marque o volume que volta à prateleira.'],
                    ]);
                }
            }

            if (! $this->quantidadeTemFracao($req)) {
                $this->assertQuantidadeInteira($produto, $qtde);
            }

            if (bccomp($qtde, $req, PadraoDecimal::SCALE_QTY) > 0) {
                throw ValidationException::withMessages([
                    'qtde' => ["Devolução ({$qtde}) não pode exceder o que saiu ({$req})."],
                ]);
            }

            $this->congelamento->assertProdutoLivre(
                $empresa,
                (int) $produto->id,
                'devolução à prateleira'
            );

            $ano = (int) now()->year;
            $codigoMov = $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5);
            $mov = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $codigoMov,
                'tipo' => EstoqueMovimento::TIPO_ENTRADA_SOBRA,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => 'Devolução antes de concluir '.$op->codigo.' · '.$motivo,
            ]);

            $ordemItem = 1;
            $custoUnit = null;
            $planosPendentes = [];
            foreach (is_array($mat->partida_prevista) ? $mat->partida_prevista : [] as $plano) {
                if (($plano['status'] ?? '') !== 'pendente') {
                    continue;
                }
                $paiId = (int) ($plano['lote_pai_id'] ?? 0);
                if ($paiId > 0) {
                    $planosPendentes[$paiId] = $plano;
                }
            }
            /** @var array<string, int> locaisPorChave "paiId-tipo" => endereco_id */
            $locaisPorChave = $this->locaisRetornoDoPayload($data);
            if ($planosPendentes !== []) {
                // Happy path: se o payload omite local, herda o endereço do volume pai (L0012 → sobra).
                $locaisPorChave = $this->completarLocaisComPadraoDoPai(
                    $empresa,
                    $planosPendentes,
                    $alocacoes,
                    $locaisPorChave,
                );
                $this->assertLocaisPartidaCompletos($planosPendentes, $locaisPorChave, $alocacoes);
            }

            if ($alocacoes === []) {
                $aplicado = $this->saldos->aplicarEntradaUnitario(
                    $empresa,
                    $produto,
                    $qtde,
                    null,
                    $this->loteRefDaSaida($mat)
                );
                $custoUnit = $aplicado['valor_unitario'];
                EstoqueMovimentoItem::query()->create([
                    'movimento_id' => $mov->id,
                    'produto_id' => $produto->id,
                    'lote_id' => $aplicado['lote_id'] ?? null,
                    'qtde' => $qtde,
                    'unidade' => $mat->unidade,
                    'valor_unitario' => $aplicado['valor_unitario'],
                    'valor_total' => $aplicado['valor_total'],
                    'custo_medio_apos' => $aplicado['custo_medio_apos'],
                    'ordem' => $ordemItem,
                ]);
            } else {
                $qtde = '0';
                foreach ($alocacoes as $aloc) {
                    $loteId = (int) $aloc['lote_id'];
                    if (isset($planosPendentes[$loteId])) {
                        $planoDev = $planosPendentes[$loteId];
                        // Passa e partida: sempre volumes novos (etiqueta + local por bobina).
                        $nascido = $this->materializarPartidaSobra(
                            $empresa,
                            $op,
                            $produto,
                            $mov,
                            $mat,
                            $planoDev,
                            $custoUnit,
                            $ordemItem,
                            $locaisPorChave,
                        );
                        $custoUnit = $nascido['custo_unitario'];
                        $ordemItem = $nascido['ordem'];
                        $qtde = PadraoDecimal::roundHalfUp(
                            bcadd($qtde, $nascido['qtde'], PadraoDecimal::SCALE_QTY + 4),
                            PadraoDecimal::SCALE_QTY
                        );
                        $planosPendentes[$loteId]['status'] = 'devolvido';
                        $planosPendentes[$loteId]['volumes_gerados'] = $nascido['volumes_gerados'];
                        continue;
                    }

                    $lote = EstoqueLote::query()
                        ->where('empresa_id', $empresa->id)
                        ->where('produto_id', $produto->id)
                        ->where('id', $loteId)
                        ->first();
                    $loteRef = $lote ? [
                        'lote_id' => $lote->id,
                        'codigo' => $lote->codigo,
                        'data_entrada' => optional($lote->data_entrada)?->format('Y-m-d'),
                        'data_validade' => optional($lote->data_validade)?->format('Y-m-d'),
                        'data_fabricacao' => optional($lote->data_fabricacao)?->format('Y-m-d'),
                        'origem_tipo' => EstoqueLote::ORIGEM_PRODUCAO,
                    ] : null;
                    $aplicado = $this->saldos->aplicarEntradaUnitario(
                        $empresa,
                        $produto,
                        $aloc['qtde'],
                        $custoUnit,
                        $loteRef
                    );
                    $custoUnit = $aplicado['valor_unitario'];
                    EstoqueMovimentoItem::query()->create([
                        'movimento_id' => $mov->id,
                        'produto_id' => $produto->id,
                        'lote_id' => $aplicado['lote_id'] ?? $loteId,
                        'qtde' => $aloc['qtde'],
                        'unidade' => $mat->unidade,
                        'valor_unitario' => $aplicado['valor_unitario'],
                        'valor_total' => $aplicado['valor_total'],
                        'custo_medio_apos' => $aplicado['custo_medio_apos'],
                        'ordem' => $ordemItem,
                    ]);
                    $ordemItem++;
                    $qtde = PadraoDecimal::roundHalfUp(
                        bcadd($qtde, $aloc['qtde'], PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );
                }
            }

            $novaReq = PadraoDecimal::roundHalfUp(
                bcsub($req, $qtde, PadraoDecimal::SCALE_QTY + 4),
                PadraoDecimal::SCALE_QTY
            );
            $mat->qtde_requisitada = $novaReq;
            $mat->partida_prevista = $this->mesclarPartidaPrevistaAposDevolver(
                is_array($mat->partida_prevista) ? $mat->partida_prevista : [],
                $planosPendentes,
            );
            // Avaria da separação não pode ficar maior que o que ainda está fora.
            $avariaAtual = PadraoDecimal::roundHalfUp((string) ($mat->qtde_avaria ?? '0'), PadraoDecimal::SCALE_QTY);
            if (bccomp($novaReq, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                $mat->saida_movimento_id = null;
                $mat->qtde_avaria = '0';
                $mat->motivo_avaria = null;
                $mat->avaria_em = null;
                $mat->avaria_por = null;
                $mat->avaria_lotes = null;
                // Mantém devolvido/usou_tudo + volumes_gerados (CTA etiqueta / auditoria leve).
                // Descarta só pendente órfão — fecho bloqueia apenas status pendente.
                $mat->partida_prevista = $this->partidaPreservarHistorico($mat->partida_prevista);
            } elseif (bccomp($avariaAtual, $novaReq, PadraoDecimal::SCALE_QTY) > 0) {
                // Clamp do total e dos lotes — evita avaria_lotes somar mais que qtde_avaria.
                $mat->qtde_avaria = $novaReq;
                if (bccomp($novaReq, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    $mat->motivo_avaria = null;
                    $mat->avaria_em = null;
                    $mat->avaria_por = null;
                    $mat->avaria_lotes = null;
                } else {
                    $restante = $novaReq;
                    $lotes = [];
                    foreach (is_array($mat->avaria_lotes) ? $mat->avaria_lotes : [] as $row) {
                        if (bccomp($restante, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                            break;
                        }
                        $lid = (int) ($row['lote_id'] ?? 0);
                        $qPrev = PadraoDecimal::roundHalfUp((string) ($row['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
                        if ($lid <= 0 || bccomp($qPrev, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                            continue;
                        }
                        $keep = bccomp($qPrev, $restante, PadraoDecimal::SCALE_QTY) <= 0 ? $qPrev : $restante;
                        $lotes[] = [
                            'lote_id' => $lid,
                            'qtde' => $keep,
                            'motivo' => (string) ($row['motivo'] ?? $mat->motivo_avaria ?? ''),
                        ];
                        $restante = PadraoDecimal::roundHalfUp(
                            bcsub($restante, $keep, PadraoDecimal::SCALE_QTY + 4),
                            PadraoDecimal::SCALE_QTY
                        );
                    }
                    $mat->avaria_lotes = $lotes === [] ? null : $lotes;
                }
            }
            $mat->save();

            if ($op->insumos_entregues_em !== null) {
                $op->insumos_entregues_em = null;
                $op->insumos_entregues_por = null;
                $op->insumos_recebidos_nome = null;
                $op->save();
            }

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Acerta o consumo da bobina (previsto ou metro real) antes de devolver.
     * Sem MOV — só recalcula partida_prevista. ADR_PRODUCAO_PARTIDA_BOBINA emenda 2026-12-22e.
     *
     * @param  array{material_id?: int, origem?: string, metros?: mixed, motivo?: string}  $data
     * @return array<string, mixed>
     */
    public function confirmarConsumoBobina(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível acertar o consumo com a OP aberta ou em andamento.'],
            ]);
        }

        $materialId = isset($data['material_id']) ? (int) $data['material_id'] : 0;
        $origem = strtolower(trim((string) ($data['origem'] ?? 'previsto')));
        $motivo = trim((string) ($data['motivo'] ?? ''));
        if ($materialId <= 0) {
            throw ValidationException::withMessages([
                'material_id' => ['Informe o material da bobina.'],
            ]);
        }
        if (! in_array($origem, ['previsto', 'real'], true)) {
            throw ValidationException::withMessages([
                'origem' => ['Informe origem previsto ou real.'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $op, $materialId, $origem, $motivo, $data) {
            $op = OrdemProducao::query()->lockForUpdate()->findOrFail($op->id);
            if ($op->empresa_id !== $empresa->id) {
                abort(404);
            }
            if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Só é possível acertar o consumo com a OP aberta ou em andamento.'],
                ]);
            }

            $mat = OrdemProducaoMaterial::query()
                ->with('produto')
                ->where('ordem_producao_id', $op->id)
                ->where('id', $materialId)
                ->lockForUpdate()
                ->first();
            if (! $mat || ! $mat->produto) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material não pertence a esta OP.'],
                ]);
            }
            if (! $this->coleta->produtoPermitePartida($mat->produto)) {
                throw ValidationException::withMessages([
                    'material_id' => ['Consumo em metros vale para bobina de papel ou acabamento.'],
                ]);
            }
            if (bccomp((string) $mat->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'material_id' => ['Confirme a saída da bobina antes de acertar o consumo.'],
                ]);
            }
            if (bccomp((string) ($mat->qtde_avaria ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                throw ValidationException::withMessages([
                    'material_id' => ['Há perda apontada neste material. Resolva a perda antes de acertar o consumo.'],
                ]);
            }

            $this->garantirPartidaPrevistaHidratada($empresa, $op, $mat);
            $mat->refresh();

            $atuais = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
            foreach ($atuais as $plano) {
                $st = (string) ($plano['status'] ?? '');
                if (in_array($st, ['devolvido', 'usou_tudo'], true)) {
                    throw ValidationException::withMessages([
                        'partida_prevista' => ['A sobra desta bobina já voltou ao estoque. O consumo não pode mais ser acertado.'],
                    ]);
                }
                if (is_array($plano['avaria_aplicada'] ?? null)
                    && bccomp((string) ($plano['avaria_aplicada']['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                    throw ValidationException::withMessages([
                        'material_id' => ['Há perda apontada neste material. Resolva a perda antes de acertar o consumo.'],
                    ]);
                }
            }

            $volumes = $this->volumesSaidaAindaFora($empresa, $op, $mat);
            if ($volumes === []) {
                throw ValidationException::withMessages([
                    'material_id' => ['Não há volume desta bobina ainda fora da prateleira.'],
                ]);
            }

            $necessidade = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
            if (bccomp($necessidade, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                $necessidade = PadraoDecimal::roundHalfUp((string) $mat->qtde_requisitada, PadraoDecimal::SCALE_QTY);
            }

            $resumo = $this->resumoConsumoBobina($empresa, $op, $mat, $volumes, $necessidade);
            if ($resumo === null) {
                throw ValidationException::withMessages([
                    'material_id' => ['Não foi possível ler a metragem da bobina nesta ordem.'],
                ]);
            }

            $metrosAlvo = $resumo['metros_previsto'];
            if ($origem === 'real') {
                $metrosAlvo = PadraoDecimal::parseStrict((string) ($data['metros'] ?? ''), PadraoDecimal::SCALE_DIM);
                if ($metrosAlvo === null || bccomp($metrosAlvo, '0', PadraoDecimal::SCALE_DIM) < 0) {
                    throw ValidationException::withMessages([
                        'metros' => ['Informe os metros reais da faixa do papel.'],
                    ]);
                }
                if (bccomp($metrosAlvo, $resumo['metros_teto'], PadraoDecimal::SCALE_DIM) > 0) {
                    throw ValidationException::withMessages([
                        'metros' => ['Os metros reais não podem passar do comprimento das bobinas que saíram ('.$resumo['metros_teto'].' m).'],
                    ]);
                }
                $delta = bccomp($metrosAlvo, $resumo['metros_previsto'], PadraoDecimal::SCALE_DIM) >= 0
                    ? bcsub($metrosAlvo, $resumo['metros_previsto'], PadraoDecimal::SCALE_DIM + 2)
                    : bcsub($resumo['metros_previsto'], $metrosAlvo, PadraoDecimal::SCALE_DIM + 2);
                if (bccomp($delta, '0.05', PadraoDecimal::SCALE_DIM) > 0 && mb_strlen($motivo) < 3) {
                    throw ValidationException::withMessages([
                        'motivo' => ['Informe o motivo do consumo diferente do previsto (mínimo 3 caracteres).'],
                    ]);
                }
            }

            $historico = array_values(array_filter(
                $atuais,
                static fn (array $p): bool => in_array((string) ($p['status'] ?? ''), ['devolvido', 'usou_tudo'], true)
            ));
            $novos = $this->planosConsumoConfirmado(
                $empresa,
                $op,
                $mat->produto,
                $volumes,
                $necessidade,
                $metrosAlvo,
                $origem,
                $motivo,
            );
            $mat->partida_prevista = array_values(array_merge($historico, $novos));
            $mat->save();

            return $op;
        });

        return $this->show($op->fresh());
    }

    /** Há material do kit fora da prateleira, sem perda apontada, OP ainda aberta. */
    public function podeDesfazerSaidaKit(OrdemProducao $o): bool
    {
        if (! in_array($o->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            return false;
        }
        $o->loadMissing('materiais');
        foreach ($o->materiais as $m) {
            if (OrdemProducaoMaterial::foraDoKit((string) $m->componente)) {
                continue;
            }
            if (bccomp((string) ($m->qtde_avaria ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                return false;
            }
            if (bccomp((string) $m->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Desfaz a saída do kit — como se não tivesse saído.
     *
     * Compensa o efeito líquido na prateleira por volume (ENTRADA_SOBRA − SAIDA_PRODUCAO):
     * devolve o que saiu ao lote pai e remove sobras Passa já guardadas. Idempotente
     * (segunda chamada não acumula). Não reutiliza «Devolver Passa». ADR_OP_FICHA_KIT.
     *
     * @return array<string, mixed>
     */
    public function desfazerSaidaKit(Empresa $empresa, OrdemProducao $op, string $motivo): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível desfazer a saída com a OP aberta ou em andamento.'],
            ]);
        }

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages([
                'motivo' => ['Informe o motivo (mínimo 3 caracteres).'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $op, $motivo) {
            $op = OrdemProducao::query()
                ->with(['materiais.produto'])
                ->lockForUpdate()
                ->findOrFail($op->id);
            if ($op->empresa_id !== $empresa->id) {
                abort(404);
            }

            $alvos = $op->materiais
                ->filter(function (OrdemProducaoMaterial $m): bool {
                    if (OrdemProducaoMaterial::foraDoKit((string) $m->componente)) {
                        return false;
                    }

                    return bccomp((string) $m->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) > 0;
                })
                ->values();

            if ($alvos->isEmpty()) {
                throw ValidationException::withMessages([
                    'materiais' => ['Não há saída de kit para desfazer nesta ordem.'],
                ]);
            }

            foreach ($alvos as $mat) {
                if (bccomp((string) ($mat->qtde_avaria ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                    throw ValidationException::withMessages([
                        'materiais' => [
                            'Há perda apontada em «'.($mat->origem_texto ?: $mat->produto?->codigo ?: 'material').'». '
                            .'Substitua o volume ou resolva a perda antes de desfazer a saída.',
                        ],
                    ]);
                }
            }

            foreach ($alvos as $mat) {
                $mat = OrdemProducaoMaterial::query()
                    ->with('produto')
                    ->whereKey($mat->id)
                    ->lockForUpdate()
                    ->first();
                if (! $mat || ! $mat->produto) {
                    continue;
                }
                $this->compensarEfeitoPrateleiraDoDesfazer($empresa, $op, $mat, $motivo);
                $mat->qtde_requisitada = PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
                $mat->saida_movimento_id = null;
                $mat->qtde_avaria = '0';
                $mat->motivo_avaria = null;
                $mat->avaria_em = null;
                $mat->avaria_por = null;
                $mat->avaria_lotes = null;
                $mat->partida_prevista = null;
                $mat->save();
            }

            if ($op->insumos_entregues_em !== null) {
                $op->insumos_entregues_em = null;
                $op->insumos_entregues_por = null;
                $op->insumos_recebidos_nome = null;
                $op->save();
            }

            return $op->fresh();
        });

        return $this->show($op);
    }

    /**
     * Efeito da OP na prateleira por volume: ENTRADA_SOBRA − SAIDA_PRODUCAO.
     * Positivo = sobra Passa (ou restauração a mais) ainda no local.
     * Negativo = ainda falta devolver ao volume que saiu.
     *
     * @return array<int, string> lote_id => delta
     */
    private function efeitoPrateleiraPorLote(
        Empresa $empresa,
        OrdemProducao $op,
        int $produtoId,
    ): array {
        /** @var array<int, string> $agg */
        $agg = [];
        $aplicar = function (string $sinal, $itens) use (&$agg): void {
            foreach ($itens as $item) {
                $lid = (int) ($item->lote_id ?? 0);
                if ($lid <= 0) {
                    continue;
                }
                $q = PadraoDecimal::roundHalfUp((string) $item->qtde, PadraoDecimal::SCALE_QTY);
                if ($sinal === '+') {
                    $agg[$lid] = isset($agg[$lid])
                        ? PadraoDecimal::roundHalfUp(bcadd($agg[$lid], $q, PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY)
                        : $q;
                } else {
                    $agg[$lid] = isset($agg[$lid])
                        ? PadraoDecimal::roundHalfUp(bcsub($agg[$lid], $q, PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY)
                        : PadraoDecimal::roundHalfUp(bcmul($q, '-1', PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY);
                }
            }
        };

        $aplicar('+', EstoqueMovimentoItem::query()
            ->where('produto_id', $produtoId)
            ->whereHas('movimento', function ($q) use ($empresa, $op) {
                $q->where('empresa_id', $empresa->id)
                    ->where('ordem_producao_id', $op->id)
                    ->where('tipo', EstoqueMovimento::TIPO_ENTRADA_SOBRA);
            })
            ->get(['lote_id', 'qtde']));

        $aplicar('-', EstoqueMovimentoItem::query()
            ->where('produto_id', $produtoId)
            ->whereHas('movimento', function ($q) use ($empresa, $op) {
                $q->where('empresa_id', $empresa->id)
                    ->where('ordem_producao_id', $op->id)
                    ->where('tipo', EstoqueMovimento::TIPO_SAIDA_PRODUCAO);
            })
            ->get(['lote_id', 'qtde']));

        return $agg;
    }

    /**
     * Aplica o inverso do efeito líquido: devolve pais e remove filhos Passa / acúmulo.
     */
    private function compensarEfeitoPrateleiraDoDesfazer(
        Empresa $empresa,
        OrdemProducao $op,
        OrdemProducaoMaterial $mat,
        string $motivo,
    ): void {
        $produto = $mat->produto;
        if (! $produto) {
            return;
        }

        $this->congelamento->assertProdutoLivre(
            $empresa,
            (int) $produto->id,
            'desfazer saída do kit'
        );

        if (! $produto->controla_lote) {
            $q = PadraoDecimal::roundHalfUp((string) $mat->qtde_requisitada, PadraoDecimal::SCALE_QTY);
            if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                return;
            }
            $ano = (int) now()->year;
            $mov = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5),
                'tipo' => EstoqueMovimento::TIPO_ENTRADA_SOBRA,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => 'Desfazer saída kit '.$op->codigo.' · '.$motivo,
            ]);
            $aplicado = $this->saldos->aplicarEntradaUnitario($empresa, $produto, $q, null, null);
            EstoqueMovimentoItem::query()->create([
                'movimento_id' => $mov->id,
                'produto_id' => $produto->id,
                'lote_id' => $aplicado['lote_id'] ?? null,
                'qtde' => $q,
                'unidade' => $mat->unidade,
                'valor_unitario' => $aplicado['valor_unitario'],
                'valor_total' => $aplicado['valor_total'],
                'custo_medio_apos' => $aplicado['custo_medio_apos'],
                'ordem' => 1,
            ]);

            return;
        }

        $efeitos = $this->efeitoPrateleiraPorLote($empresa, $op, (int) $produto->id);
        /** @var array<int, string> $devolverAoPai */
        $devolverAoPai = [];
        /** @var array<int, string> $removerDaPrateleira */
        $removerDaPrateleira = [];
        foreach ($efeitos as $lid => $delta) {
            $lid = (int) $lid;
            if (bccomp($delta, '0', PadraoDecimal::SCALE_QTY) < 0) {
                $devolverAoPai[$lid] = PadraoDecimal::roundHalfUp(
                    bcmul($delta, '-1', PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
            } elseif (bccomp($delta, '0', PadraoDecimal::SCALE_QTY) > 0) {
                $removerDaPrateleira[$lid] = PadraoDecimal::roundHalfUp($delta, PadraoDecimal::SCALE_QTY);
            }
        }

        $ano = (int) now()->year;
        $obs = 'Desfazer saída kit '.$op->codigo.' · '.$motivo;

        if ($removerDaPrateleira !== []) {
            $movSaida = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5),
                'tipo' => EstoqueMovimento::TIPO_SAIDA_PRODUCAO,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => $obs.' · estorno sobra/acúmulo',
            ]);
            $ordemItem = 1;
            foreach ($removerDaPrateleira as $lid => $qIdeal) {
                $lote = EstoqueLote::query()
                    ->where('empresa_id', $empresa->id)
                    ->where('produto_id', $produto->id)
                    ->whereKey($lid)
                    ->lockForUpdate()
                    ->first();
                $disp = $lote
                    ? PadraoDecimal::roundHalfUp((string) $lote->qtde, PadraoDecimal::SCALE_QTY)
                    : '0';
                $q = bccomp($qIdeal, $disp, PadraoDecimal::SCALE_QTY) <= 0 ? $qIdeal : $disp;
                if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    continue;
                }
                $aplicado = $this->saldos->aplicarSaida($empresa, $produto, $q, $lid, [
                    ['lote_id' => $lid, 'qtde' => $q],
                ]);
                EstoqueMovimentoItem::query()->create([
                    'movimento_id' => $movSaida->id,
                    'produto_id' => $produto->id,
                    'lote_id' => $lid,
                    'qtde' => $q,
                    'unidade' => $mat->unidade,
                    'valor_unitario' => $aplicado['valor_unitario'],
                    'valor_total' => $aplicado['valor_total'],
                    'custo_medio_apos' => $aplicado['custo_medio_apos'],
                    'ordem' => $ordemItem,
                ]);
                $ordemItem++;
            }
        }

        if ($devolverAoPai !== []) {
            $movEnt = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5),
                'tipo' => EstoqueMovimento::TIPO_ENTRADA_SOBRA,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => $obs.' · restaura volume',
            ]);
            $ordemItem = 1;
            $custoUnit = null;
            foreach ($devolverAoPai as $lid => $q) {
                $lote = EstoqueLote::query()
                    ->where('empresa_id', $empresa->id)
                    ->where('produto_id', $produto->id)
                    ->whereKey($lid)
                    ->first();
                $loteRef = $lote ? [
                    'lote_id' => $lote->id,
                    'codigo' => $lote->codigo,
                    'data_entrada' => optional($lote->data_entrada)?->format('Y-m-d'),
                    'data_validade' => optional($lote->data_validade)?->format('Y-m-d'),
                    'data_fabricacao' => optional($lote->data_fabricacao)?->format('Y-m-d'),
                    'origem_tipo' => $lote->origem_tipo ?: EstoqueLote::ORIGEM_PRODUCAO,
                    'endereco_id' => $lote->endereco_id,
                ] : null;
                $aplicado = $this->saldos->aplicarEntradaUnitario(
                    $empresa,
                    $produto,
                    $q,
                    $custoUnit,
                    $loteRef
                );
                $custoUnit = $aplicado['valor_unitario'];
                EstoqueMovimentoItem::query()->create([
                    'movimento_id' => $movEnt->id,
                    'produto_id' => $produto->id,
                    'lote_id' => $aplicado['lote_id'] ?? $lid,
                    'qtde' => $q,
                    'unidade' => $mat->unidade,
                    'valor_unitario' => $aplicado['valor_unitario'],
                    'valor_total' => $aplicado['valor_total'],
                    'custo_medio_apos' => $aplicado['custo_medio_apos'],
                    'ordem' => $ordemItem,
                ]);
                $ordemItem++;
            }
        }
    }

    /**
     * Completa locais de refile/sobra com o endereço do volume pai quando o payload omite.
     * Canônico do Passa: sobra volta ao mesmo lugar de onde a bobina saiu (ex.: L0012).
     *
     * @param  array<int, array<string, mixed>>  $planosPendentes
     * @param  list<array{lote_id?: int, qtde?: string}>  $alocacoes
     * @param  array<string, int>  $locaisPorChave
     * @return array<string, int>
     */
    private function completarLocaisComPadraoDoPai(
        Empresa $empresa,
        array $planosPendentes,
        array $alocacoes,
        array $locaisPorChave,
    ): array {
        $pais = [];
        foreach ($alocacoes as $aloc) {
            $lid = (int) ($aloc['lote_id'] ?? 0);
            if ($lid > 0 && isset($planosPendentes[$lid])) {
                $pais[$lid] = true;
            }
        }
        if ($pais === []) {
            return $locaisPorChave;
        }

        $semLocal = [];
        foreach (array_keys($pais) as $paiId) {
            $pai = EstoqueLote::query()
                ->where('empresa_id', $empresa->id)
                ->whereKey($paiId)
                ->first(['id', 'codigo', 'endereco_id']);
            $endId = (int) ($pai?->endereco_id ?? 0);
            $plano = $planosPendentes[$paiId];
            foreach (['refile', 'sobra'] as $tipo) {
                $geo = is_array($plano[$tipo] ?? null) ? $plano[$tipo] : null;
                if ($geo === null) {
                    continue;
                }
                if (bccomp((string) ($geo['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    continue;
                }
                $chave = $paiId.'-'.$tipo;
                if (($locaisPorChave[$chave] ?? 0) > 0) {
                    continue;
                }
                if ($endId <= 0) {
                    $semLocal[] = $pai?->codigo ?: (string) $paiId;
                    continue;
                }
                $locaisPorChave[$chave] = $endId;
            }
        }
        if ($semLocal !== []) {
            throw ValidationException::withMessages([
                'locais' => [
                    'O volume '.($semLocal[0]).' não tem local de origem. '
                    .'Marque o local no mapa ou informe o local da sobra em «O que volta ao estoque».',
                ],
            ]);
        }

        return $locaisPorChave;
    }

    /**
     * OP sem saída de estoque volta ao PED (estudo 32 UC-PRD-004 EX2 / GERACAO_PEDIDO §7).
     * Não apaga a OP. Não estorna saldo. Com MOV → bloqueio.
     *
     * @return array<string, mixed>
     */
    public function devolverAoPedido(Empresa $empresa, OrdemProducao $op, string $motivo): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages([
                'motivo' => ['Informe o motivo (mínimo 3 caracteres).'],
            ]);
        }

        $op = DB::transaction(function () use ($empresa, $op, $motivo) {
            $op = OrdemProducao::query()
                ->with(['pedido', 'pedidoItem'])
                ->lockForUpdate()
                ->findOrFail($op->id);

            if ($op->empresa_id !== $empresa->id) {
                abort(404);
            }

            if ($op->status === OrdemProducao::STATUS_CANCELADA) {
                throw ValidationException::withMessages([
                    'status' => ['Esta OP já foi devolvida ao pedido.'],
                ]);
            }

            if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Só é possível devolver OP aberta, ainda sem saída de material.'],
                ]);
            }

            if ($this->temMovimentoEstoque($op)) {
                throw ValidationException::withMessages([
                    'materiais' => [
                        'Já houve saída para produção nesta OP. Não é possível devolver ao pedido sem tratar o estoque.',
                    ],
                ]);
            }

            $item = $op->pedidoItem;
            $pedido = $op->pedido;

            $op->status = OrdemProducao::STATUS_CANCELADA;
            $op->motivo_cancelamento = $motivo;
            $op->cancelada_em = now();
            $op->cancelada_por = Auth::id();
            $op->save();

            if ($item && $item->status === PedidoItem::STATUS_EM_PRODUCAO) {
                $item->status = PedidoItem::STATUS_PENDENTE;
                $item->save();
            }

            if ($pedido && $pedido->status === Pedido::STATUS_EM_PRODUCAO) {
                $outrasOp = OrdemProducao::query()
                    ->where('pedido_id', $pedido->id)
                    ->where('id', '!=', $op->id)
                    ->whereIn('status', OrdemProducao::STATUSES_ABERTOS)
                    ->exists();
                $outrasOs = OrdemServico::query()
                    ->where('pedido_id', $pedido->id)
                    ->whereIn('status', OrdemServico::STATUSES_ABERTOS)
                    ->exists();
                if (! $outrasOp && ! $outrasOs) {
                    $pedido->status = Pedido::STATUS_LIBERADO;
                    $pedido->save();
                }
            }

            if ($pedido) {
                $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
                $hist = is_array($snap['historico_ops'] ?? null) ? $snap['historico_ops'] : [];
                $hist[] = [
                    'acao' => 'DEVOLVIDA_AO_PEDIDO',
                    'op_codigo' => $op->codigo,
                    'motivo' => $motivo,
                    'em' => now()->toIso8601String(),
                    'por' => Auth::id(),
                ];
                $snap['historico_ops'] = $hist;
                $pedido->snapshot = $snap;
                $pedido->save();
            }

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Conclusão: destino de materiais + ENTRADA_PA + readequação ±tol.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function concluir(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP já encerrada.'],
            ]);
        }

        $fechadoPorModelo = $this->normalizarResultadoModelos($data['modelos'] ?? null);
        if ($fechadoPorModelo !== null) {
            // Planejado = alocação da OP (ORC→PED→OP). Cliente só informa boas/refugo.
            $fechadoPorModelo = $this->carimbarPlanejadaDoServidor($op, $fechadoPorModelo);
            $qtdeBoa = $fechadoPorModelo['qtde_boa'];
            $qtdeRefugo = $fechadoPorModelo['qtde_refugo'];
            $resultadoModelos = $fechadoPorModelo['linhas'];
            $totaisCliente = [
                'qtde_boa' => isset($data['qtde_boa']) ? (string) $data['qtde_boa'] : null,
                'qtde_refugo' => isset($data['qtde_refugo']) ? (string) $data['qtde_refugo'] : null,
            ];
            $this->assertTotaisBatemComModelos($qtdeBoa, $qtdeRefugo, $totaisCliente);
        } else {
            $qtdeBoa = PadraoDecimal::parseStrict((string) ($data['qtde_boa'] ?? ''), PadraoDecimal::SCALE_QTY);
            if ($qtdeBoa === null || bccomp($qtdeBoa, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'qtde_boa' => ['Informe a quantidade boa produzida.'],
                ]);
            }

            $qtdeRefugo = PadraoDecimal::parseStrict((string) ($data['qtde_refugo'] ?? '0'), PadraoDecimal::SCALE_QTY) ?? '0';
            if (bccomp($qtdeRefugo, '0', PadraoDecimal::SCALE_QTY) < 0) {
                throw ValidationException::withMessages([
                    'qtde_refugo' => ['Refugo não pode ser negativo.'],
                ]);
            }
            $resultadoModelos = null;
        }

        if (bccomp($qtdeBoa, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            throw ValidationException::withMessages([
                'qtde_boa' => ['Informe a quantidade boa produzida.'],
            ]);
        }

        $aceitarFora = (bool) ($data['aceitar_fora_tolerancia'] ?? false);
        $motivoFora = isset($data['motivo_fora_tolerancia'])
            ? trim((string) $data['motivo_fora_tolerancia'])
            : '';

        /** @var list<array{material_id?: int, produto_id?: int, qtde_retorno?: mixed, qtde_perda?: mixed}> $materiaisIn */
        $materiaisIn = is_array($data['materiais'] ?? null) ? $data['materiais'] : [];

        $op = DB::transaction(function () use (
            $empresa,
            $op,
            $qtdeBoa,
            $qtdeRefugo,
            $resultadoModelos,
            $aceitarFora,
            $motivoFora,
            $materiaisIn,
            $data,
        ) {
            $op = OrdemProducao::query()
                ->with(['materiais.produto', 'pedidoItem.produtoPa', 'pedido'])
                ->lockForUpdate()
                ->findOrFail($op->id);

            $pedido = $op->pedido;
            $item = $op->pedidoItem;
            $tolPct = (string) ($pedido->tolerancia_qtd_pct ?? '20');
            $pedida = (string) $item->qtde_pedida;

            $tolFrac = bcdiv($tolPct, '100', 8);
            $delta = bcmul($pedida, $tolFrac, PadraoDecimal::SCALE_QTY + 4);
            $min = PadraoDecimal::roundHalfUp(bcsub($pedida, $delta, PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY);
            $max = PadraoDecimal::roundHalfUp(bcadd($pedida, $delta, PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY);
            if (bccomp($min, '0', PadraoDecimal::SCALE_QTY) < 0) {
                $min = '0';
            }

            if ($pedido && $item && $this->bom->exigeSaidaDePapel($pedido, $item)) {
                $papelSaiu = $op->materiais->contains(
                    fn (OrdemProducaoMaterial $m) => strtoupper((string) $m->componente) === 'PAPEL'
                        && $m->saida_movimento_id !== null
                );
                if (! $papelSaiu) {
                    throw ValidationException::withMessages([
                        'materiais' => ['Confirme a saída do papel antes de fechar a ordem.'],
                    ]);
                }
            }

            // Partida pendente não pode ser engolida pelo fecho com retorno zerado.
            $aceitarPartidaUsou = (bool) ($data['aceitar_partida_usou_tudo'] ?? false);
            $motivoPartidaUsou = isset($data['motivo_partida_usou_tudo'])
                ? trim((string) $data['motivo_partida_usou_tudo'])
                : '';
            foreach ($op->materiais as $matPartida) {
                $pendentes = [];
                foreach (is_array($matPartida->partida_prevista) ? $matPartida->partida_prevista : [] as $plano) {
                    if (($plano['status'] ?? '') === 'pendente') {
                        $pendentes[] = $plano;
                    }
                }
                if ($pendentes === []) {
                    continue;
                }
                if ($aceitarPartidaUsou && mb_strlen($motivoPartidaUsou) >= 3) {
                    $limpos = [];
                    foreach (is_array($matPartida->partida_prevista) ? $matPartida->partida_prevista : [] as $plano) {
                        if (($plano['status'] ?? '') === 'pendente') {
                            $plano['status'] = 'usou_tudo';
                            $plano['motivo_usou_tudo'] = $motivoPartidaUsou;
                        }
                        $limpos[] = $plano;
                    }
                    $matPartida->partida_prevista = $limpos;
                    $matPartida->save();

                    continue;
                }
                throw ValidationException::withMessages([
                    'partida_prevista' => [
                        'Há sobra a devolver («Passa» / partida). Devolva em A buscar ou confirme «usou tudo» com motivo.',
                    ],
                ]);
            }

            $fora = bccomp($qtdeBoa, $min, PadraoDecimal::SCALE_QTY) < 0
                || bccomp($qtdeBoa, $max, PadraoDecimal::SCALE_QTY) > 0;

            if ($fora && ! $aceitarFora) {
                throw ValidationException::withMessages([
                    'qtde_boa' => [
                        "Quantidade fora da tolerância ±{$tolPct}% (faixa {$min}–{$max}). Confirme override com motivo.",
                    ],
                ]);
            }
            if ($fora && $motivoFora === '') {
                throw ValidationException::withMessages([
                    'motivo_fora_tolerancia' => ['Informe o motivo do desvio fora da tolerância.'],
                ]);
            }

            $custoMateriais = '0.00';
            $materiaisBaixados = $op->materiais->filter(fn (OrdemProducaoMaterial $m) => $m->saida_movimento_id !== null);
            $produtoIds = $materiaisBaixados->pluck('produto_id')->map(fn ($id) => (int) $id)->all();
            $this->congelamento->assertProdutosLivres($empresa, $produtoIds, 'conclusão de OP');

            /** @var list<array{mat: OrdemProducaoMaterial, retorno: string, perda: string, consumida: string, custo_unit: string, qtde_custo: string, custo_linha: string}> $destinos */
            $destinos = [];
            $temConsumo = false;
            $temMpBaixado = false;
            $temConsumoMp = false;

            foreach ($materiaisBaixados as $mat) {
                $in = $this->findMaterialInput($materiaisIn, (int) $mat->id, (int) $mat->produto_id);
                $retorno = PadraoDecimal::parseStrict((string) ($in['qtde_retorno'] ?? '0'), PadraoDecimal::SCALE_QTY) ?? '0';
                $perda = PadraoDecimal::parseStrict((string) ($in['qtde_perda'] ?? '0'), PadraoDecimal::SCALE_QTY) ?? '0';
                if (bccomp($retorno, '0', PadraoDecimal::SCALE_QTY) < 0 || bccomp($perda, '0', PadraoDecimal::SCALE_QTY) < 0) {
                    throw ValidationException::withMessages([
                        'materiais' => ['Retorno/perda não podem ser negativos.'],
                    ]);
                }

                $req = (string) $mat->qtde_requisitada;
                $avaria = PadraoDecimal::roundHalfUp((string) ($mat->qtde_avaria ?? '0'), PadraoDecimal::SCALE_QTY);
                $paraProcesso = PadraoDecimal::roundHalfUp(
                    bcsub($req, $avaria, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
                if (bccomp($paraProcesso, '0', PadraoDecimal::SCALE_QTY) < 0) {
                    $paraProcesso = '0.0000';
                }

                $soma = bcadd($retorno, $perda, PadraoDecimal::SCALE_QTY + 4);
                if (bccomp($soma, $paraProcesso, PadraoDecimal::SCALE_QTY) > 0) {
                    throw ValidationException::withMessages([
                        'materiais' => [
                            "Retorno+perda de processo ({$soma}) excedem o papel da máquina ({$paraProcesso}) no SKU {$mat->produto?->codigo} (requisitado {$req} − avaria {$avaria}).",
                        ],
                    ]);
                }

                $consumida = PadraoDecimal::roundHalfUp(
                    bcsub($paraProcesso, $soma, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
                if (bccomp($consumida, '0', PadraoDecimal::SCALE_QTY) > 0) {
                    $temConsumo = true;
                }

                $familia = strtoupper((string) ($mat->produto?->familia ?? ''));
                $componente = strtoupper((string) ($mat->componente ?? ''));
                $ehMp = $familia === 'MP' || $componente === 'PAPEL';
                if ($ehMp) {
                    $temMpBaixado = true;
                    if (bccomp($consumida, '0', PadraoDecimal::SCALE_QTY) > 0) {
                        $temConsumoMp = true;
                    }
                }

                // Custo do consumo = (requisitado − retorno) × CM da saída (aprox. CM atual)
                $custoUnit = $mat->produto ? (string) ($mat->produto->custo_medio ?? '0') : '0';
                if ($mat->saidaMovimento) {
                    $mat->loadMissing('saidaMovimento.itens');
                    $linhaSaida = $mat->saidaMovimento->itens->first();
                    if ($linhaSaida) {
                        $custoUnit = (string) $linhaSaida->valor_unitario;
                    }
                }
                $qtdeCusto = PadraoDecimal::roundHalfUp(
                    bcsub($req, $retorno, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
                $custoLinha = PadraoDecimal::roundHalfUp(
                    bcmul($qtdeCusto, $custoUnit, PadraoDecimal::SCALE_UNIT_PRICE + 4),
                    PadraoDecimal::SCALE_MONEY
                );
                $custoMateriais = PadraoDecimal::roundHalfUp(
                    bcadd($custoMateriais, $custoLinha, PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );

                $destinos[] = [
                    'mat' => $mat,
                    'retorno' => $retorno,
                    'perda' => $perda,
                    'consumida' => $consumida,
                    'custo_unit' => $custoUnit,
                    'qtde_custo' => $qtdeCusto,
                    'custo_linha' => $custoLinha,
                ];
            }

            // Sem material para produzir: consumo zero total OU substrato (MP/PAPEL) zerado.
            if ($materiaisBaixados->isNotEmpty() && ! $temConsumo) {
                throw ValidationException::withMessages([
                    'materiais' => [
                        'Consumo zero em todos os materiais baixados — sem material consumido não há produção a concluir. Ajuste retorno/perda para deixar consumo > 0 em ao menos um SKU, ou devolva a OP ao pedido se a ordem não segue.',
                    ],
                ]);
            }
            if ($temMpBaixado && ! $temConsumoMp) {
                throw ValidationException::withMessages([
                    'materiais' => [
                        'Sem consumo de material de produção (MP/papel) — perda/retorno cobriram 100% do substrato. Sem material para produzir não é possível concluir a OP. Ajuste o apontamento do papel ou devolva a OP ao pedido.',
                    ],
                ]);
            }

            $this->assertPapelSuficienteParaQtdeBoa(
                $destinos,
                (string) $op->qtde_planejada,
                $qtdeBoa,
                $tolPct,
            );

            foreach ($destinos as $dest) {
                /** @var OrdemProducaoMaterial $mat */
                $mat = $dest['mat'];
                $retorno = $dest['retorno'];
                $perda = $dest['perda'];
                $consumida = $dest['consumida'];
                $custoUnit = $dest['custo_unit'];

                $retornoMovId = null;
                if (bccomp($retorno, '0', PadraoDecimal::SCALE_QTY) > 0) {
                    $produto = $mat->produto;
                    $ano = (int) now()->year;
                    $codigoMov = $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5);
                    $aplicado = $this->saldos->aplicarEntradaUnitario(
                        $empresa,
                        $produto,
                        $retorno,
                        $custoUnit,
                        $this->loteRefDaSaida($mat)
                    );

                    $movRet = EstoqueMovimento::query()->create([
                        'empresa_id' => $empresa->id,
                        'codigo' => $codigoMov,
                        'tipo' => EstoqueMovimento::TIPO_ENTRADA_SOBRA,
                        'pedido_id' => $op->pedido_id,
                        'ordem_producao_id' => $op->id,
                        'conferido_em' => now(),
                        'conferido_por' => Auth::id(),
                        'observacao' => 'Retorno sobra '.$op->codigo,
                    ]);
                    EstoqueMovimentoItem::query()->create([
                        'movimento_id' => $movRet->id,
                        'produto_id' => $produto->id,
                        'lote_id' => $aplicado['lote_id'] ?? null,
                        'qtde' => $retorno,
                        'unidade' => $mat->unidade,
                        'valor_unitario' => $aplicado['valor_unitario'],
                        'valor_total' => $aplicado['valor_total'],
                        'custo_medio_apos' => $aplicado['custo_medio_apos'],
                        'ordem' => 1,
                    ]);
                    $retornoMovId = $movRet->id;
                }

                $mat->qtde_retorno = $retorno;
                $mat->qtde_perda = $perda;
                $mat->qtde_consumida = $consumida;
                $mat->retorno_movimento_id = $retornoMovId;
                $mat->save();
            }

            // Snapshot sem papel (m²): ainda permite concluir. Etiqueta com papel já foi barrada acima.
            $paProduto = $item->produtoPa;
            if (! $paProduto) {
                $spec = is_array($item->especificacao) ? $item->especificacao : [];
                $paProduto = $this->familiaFiscalPa->resolver($empresa, $spec);
            }
            if (! $paProduto) {
                throw ValidationException::withMessages([
                    'produto_pa' => ['Cadastre um produto família PA-ETQ para entrada de acabado.'],
                ]);
            }

            $this->congelamento->assertProdutoLivre($empresa, (int) $paProduto->id, 'entrada de PA');

            $custoUnitPa = bccomp($qtdeBoa, '0', PadraoDecimal::SCALE_QTY) > 0
                ? PadraoDecimal::roundHalfUp(
                    bcdiv($custoMateriais, $qtdeBoa, PadraoDecimal::SCALE_UNIT_PRICE + 6),
                    PadraoDecimal::SCALE_UNIT_PRICE
                )
                : '0';

            $ano = (int) now()->year;
            $codigoPa = $this->codigos->nextCode($empresa->id, 'MOV-'.$ano, 5);
            $aplicadoPa = $this->saldos->aplicarEntradaUnitario($empresa, $paProduto, $qtdeBoa, $custoUnitPa);

            $movPa = EstoqueMovimento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $codigoPa,
                'tipo' => EstoqueMovimento::TIPO_ENTRADA_PA,
                'pedido_id' => $op->pedido_id,
                'ordem_producao_id' => $op->id,
                'conferido_em' => now(),
                'conferido_por' => Auth::id(),
                'observacao' => 'PA '.$op->codigo.' · '.$item->descricao,
            ]);
            EstoqueMovimentoItem::query()->create([
                'movimento_id' => $movPa->id,
                'produto_id' => $paProduto->id,
                'qtde' => $qtdeBoa,
                'unidade' => $paProduto->unidade_interna ?? 'UN',
                'valor_unitario' => $aplicadoPa['valor_unitario'],
                'valor_total' => $aplicadoPa['valor_total'],
                'custo_medio_apos' => $aplicadoPa['custo_medio_apos'],
                'ordem' => 1,
            ]);

            $op->qtde_boa = $qtdeBoa;
            $op->qtde_refugo = $qtdeRefugo;
            $op->resultado_modelos = $resultadoModelos;
            $op->fora_tolerancia = $fora;
            $op->motivo_fora_tolerancia = $fora ? $motivoFora : null;
            $op->custo_materiais = $custoMateriais;
            $op->pa_movimento_id = $movPa->id;
            $op->status = OrdemProducao::STATUS_CONCLUIDA;
            $op->concluida_em = now();
            $op->concluida_por = Auth::id();
            if (! empty($data['observacao'])) {
                $op->observacao = trim((string) $data['observacao']);
            }
            $op->save();

            $item->qtde_produzida = $qtdeBoa;
            $item->qtde_faturavel = $qtdeBoa;
            $item->status = PedidoItem::STATUS_PRODUZIDO;
            if (! $item->produto_pa_id) {
                $item->produto_pa_id = $paProduto->id;
            }
            $item->save();

            $pedido->refresh();
            $pendentes = $pedido->itens()
                ->whereNotIn('status', [PedidoItem::STATUS_PRODUZIDO, PedidoItem::STATUS_CANCELADO])
                ->exists();
            if (! $pendentes) {
                $pedido->status = Pedido::STATUS_PRODUZIDO;
                $pedido->save();
            }

            // Readequação registrada no snapshot do PED (não recalcula ORC comercial).
            $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
            $snap['readequacao'] = [
                'op_codigo' => $op->codigo,
                'qtde_pedida' => $pedida,
                'qtde_boa' => $qtdeBoa,
                'qtde_refugo' => $qtdeRefugo,
                'tolerancia_qtd_pct' => $tolPct,
                'fora_tolerancia' => $fora,
                'motivo' => $fora ? $motivoFora : null,
                'modelos' => $resultadoModelos,
                'em' => now()->toIso8601String(),
            ];
            $pedido->snapshot = $snap;
            $pedido->save();

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Grade de fecho: 1 linha por modelo do item (ou linha sintética).
     *
     * @return list<array{ordem: int, nome: string, qtde_planejada: string}>
     */
    public function modelosParaFecho(OrdemProducao $o): array
    {
        $o->loadMissing('pedidoItem');
        $item = $o->pedidoItem;
        if (! $item) {
            return [[
                'ordem' => 1,
                'nome' => 'Item',
                'qtde_planejada' => PadraoDecimal::roundHalfUp(
                    (string) $o->qtde_planejada,
                    PadraoDecimal::SCALE_QTY
                ),
            ]];
        }

        $spec = is_array($item->especificacao) ? $item->especificacao : [];
        $comp = $spec['modelos_composicao'] ?? null;
        $total = (int) floor((float) $o->qtde_planejada);

        if (! is_array($comp) || $comp === []) {
            $nome = trim((string) ($item->descricao ?? ''));

            return [[
                'ordem' => 1,
                'nome' => $nome !== '' ? $nome : 'Item',
                'qtde_planejada' => PadraoDecimal::roundHalfUp(
                    (string) $o->qtde_planejada,
                    PadraoDecimal::SCALE_QTY
                ),
            ]];
        }

        $qs = $this->quantidadesPlanejadasPorModelo($spec, $comp, $total);
        $out = [];
        foreach (array_values($comp) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $ordem = (int) ($row['ordem'] ?? $i + 1);
            $nome = trim((string) ($row['nome'] ?? ''));
            $q = $qs[$i] ?? 0;
            $out[] = [
                'ordem' => $ordem > 0 ? $ordem : $i + 1,
                'nome' => $nome !== '' ? $nome : 'Modelo '.($i + 1),
                'qtde_planejada' => PadraoDecimal::roundHalfUp(
                    (string) $q,
                    PadraoDecimal::SCALE_QTY
                ),
            ];
        }

        return $out !== [] ? $out : [[
            'ordem' => 1,
            'nome' => 'Item',
            'qtde_planejada' => PadraoDecimal::roundHalfUp(
                (string) $o->qtde_planejada,
                PadraoDecimal::SCALE_QTY
            ),
        ]];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<mixed>  $comp
     * @return list<int>
     */
    private function quantidadesPlanejadasPorModelo(array $spec, array $comp, int $total): array
    {
        $n = count($comp);
        $faixaIdx = array_key_exists('faixa_index', $spec) && $spec['faixa_index'] !== null
            ? (int) $spec['faixa_index']
            : 0;
        $matriz = $spec['modelos_composicao_quantidades'] ?? null;
        if (is_array($matriz)
            && isset($matriz[$faixaIdx])
            && is_array($matriz[$faixaIdx])
            && count($matriz[$faixaIdx]) === $n
        ) {
            $qs = [];
            $editaveis = 0;
            for ($i = 0; $i < $n; $i++) {
                $qi = max(0, (int) floor((float) ($matriz[$faixaIdx][$i] ?? 0)));
                $qs[] = $qi;
                if ($i < $n - 1) {
                    $editaveis += $qi;
                }
            }
            if ($n === 1) {
                return [$total];
            }
            $qs[$n - 1] = max(0, $total - $editaveis);

            return $qs;
        }

        $etiqPorRolo = max(0, (int) ($spec['etiq_por_rolo'] ?? 0));
        $aloc = ModelosComposicao::alocarQuantidades(
            $total,
            array_values(array_filter(
                $comp,
                static fn ($r) => is_array($r)
            )),
            $etiqPorRolo > 0 ? $etiqPorRolo : null,
        );

        return array_map(
            static fn (array $r) => (int) ($r['quantidade'] ?? 0),
            $aloc
        );
    }

    /**
     * Normaliza modelos[] do fecho → totais + linhas persistíveis.
     * `qtde_planejada` do cliente é ignorada — carimbo em `carimbarPlanejadaDoServidor`.
     *
     * @param  mixed  $raw
     * @return array{qtde_boa: string, qtde_refugo: string, linhas: list<array{ordem: int, nome: string, qtde_planejada: string, qtde_boa: string, qtde_refugo: string}>}|null
     */
    private function normalizarResultadoModelos(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $linhas = [];
        $sumBoa = '0';
        $sumRef = '0';
        foreach (array_values($raw) as $i => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    "modelos.{$i}" => ['Linha de modelo inválida.'],
                ]);
            }
            $nome = trim((string) ($row['nome'] ?? ''));
            if ($nome === '') {
                throw ValidationException::withMessages([
                    "modelos.{$i}.nome" => ['Informe o nome do modelo.'],
                ]);
            }
            $boa = PadraoDecimal::parseStrict(
                (string) ($row['qtde_boa'] ?? ''),
                PadraoDecimal::SCALE_QTY
            );
            if ($boa === null || bccomp($boa, '0', PadraoDecimal::SCALE_QTY) < 0) {
                throw ValidationException::withMessages([
                    "modelos.{$i}.qtde_boa" => ['Quantidade boa do modelo inválida.'],
                ]);
            }
            $ref = PadraoDecimal::parseStrict(
                (string) ($row['qtde_refugo'] ?? '0'),
                PadraoDecimal::SCALE_QTY
            ) ?? '0';
            if (bccomp($ref, '0', PadraoDecimal::SCALE_QTY) < 0) {
                throw ValidationException::withMessages([
                    "modelos.{$i}.qtde_refugo" => ['Refugo do modelo não pode ser negativo.'],
                ]);
            }
            $ordem = (int) ($row['ordem'] ?? $i + 1);
            $linhas[] = [
                'ordem' => $ordem > 0 ? $ordem : $i + 1,
                'nome' => $nome,
                'qtde_planejada' => '0.0000',
                'qtde_boa' => PadraoDecimal::roundHalfUp($boa, PadraoDecimal::SCALE_QTY),
                'qtde_refugo' => PadraoDecimal::roundHalfUp($ref, PadraoDecimal::SCALE_QTY),
            ];
            $sumBoa = bcadd($sumBoa, $boa, PadraoDecimal::SCALE_QTY + 4);
            $sumRef = bcadd($sumRef, $ref, PadraoDecimal::SCALE_QTY + 4);
        }

        return [
            'qtde_boa' => PadraoDecimal::roundHalfUp($sumBoa, PadraoDecimal::SCALE_QTY),
            'qtde_refugo' => PadraoDecimal::roundHalfUp($sumRef, PadraoDecimal::SCALE_QTY),
            'linhas' => $linhas,
        ];
    }

    /**
     * Carimba `qtde_planejada` com a grade canônica da OP (`modelosParaFecho`).
     * Quantidade comercial ORC→PED→OP não muda no fecho — só boas/refugo.
     *
     * @param  array{qtde_boa: string, qtde_refugo: string, linhas: list<array{ordem: int, nome: string, qtde_planejada: string, qtde_boa: string, qtde_refugo: string}>}  $fechado
     * @return array{qtde_boa: string, qtde_refugo: string, linhas: list<array{ordem: int, nome: string, qtde_planejada: string, qtde_boa: string, qtde_refugo: string}>}
     */
    private function carimbarPlanejadaDoServidor(OrdemProducao $op, array $fechado): array
    {
        $canon = $this->modelosParaFecho($op);
        $linhas = $fechado['linhas'];

        if (count($linhas) !== count($canon)) {
            throw ValidationException::withMessages([
                'modelos' => [
                    'Quantidade de modelos no fecho difere do planejado da ordem ('.count($canon).').',
                ],
            ]);
        }

        $byOrdem = [];
        foreach ($canon as $c) {
            $byOrdem[(int) $c['ordem']] = (string) $c['qtde_planejada'];
        }

        foreach ($linhas as $i => $ln) {
            $ordem = (int) $ln['ordem'];
            $linhas[$i]['qtde_planejada'] = isset($byOrdem[$ordem])
                ? $byOrdem[$ordem]
                : (string) $canon[$i]['qtde_planejada'];
        }

        $fechado['linhas'] = $linhas;

        return $fechado;
    }

    /**
     * @param  array{qtde_boa: ?string, qtde_refugo: ?string}  $totaisCliente
     */
    private function assertTotaisBatemComModelos(
        string $qtdeBoa,
        string $qtdeRefugo,
        array $totaisCliente,
    ): void {
        if ($totaisCliente['qtde_boa'] !== null && $totaisCliente['qtde_boa'] !== '') {
            $cli = PadraoDecimal::parseStrict($totaisCliente['qtde_boa'], PadraoDecimal::SCALE_QTY);
            if ($cli !== null && bccomp($cli, $qtdeBoa, PadraoDecimal::SCALE_QTY) !== 0) {
                throw ValidationException::withMessages([
                    'qtde_boa' => [
                        "Total de etiquetas boas ({$cli}) difere da soma dos modelos ({$qtdeBoa}).",
                    ],
                ]);
            }
        }
        if ($totaisCliente['qtde_refugo'] !== null && $totaisCliente['qtde_refugo'] !== '') {
            $cli = PadraoDecimal::parseStrict($totaisCliente['qtde_refugo'], PadraoDecimal::SCALE_QTY);
            if ($cli !== null && bccomp($cli, $qtdeRefugo, PadraoDecimal::SCALE_QTY) !== 0) {
                throw ValidationException::withMessages([
                    'qtde_refugo' => [
                        "Total de refugo ({$cli}) difere da soma dos modelos ({$qtdeRefugo}).",
                    ],
                ]);
            }
        }
    }

    /**
     * Papel/MP consumido tem de cobrir a quantidade boa (rendimento do empenho).
     * Sem isso dá para apontar perda alta e ainda registrar PA — etiqueta sem substrato.
     * Faixa mínima = necessário × (1 − tol%), a mesma tolerância do PED.
     *
     * @param  list<array{mat: OrdemProducaoMaterial, consumida: string}>  $destinos
     */
    private function assertPapelSuficienteParaQtdeBoa(
        array $destinos,
        string $qtdePlanejadaOp,
        string $qtdeBoa,
        string $tolPct,
    ): void {
        if (bccomp($qtdePlanejadaOp, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return;
        }

        $papeis = [];
        foreach ($destinos as $dest) {
            $mat = $dest['mat'];
            $componente = strtoupper((string) ($mat->componente ?? ''));
            if ($componente === 'PAPEL') {
                $papeis[] = $dest;
            }
        }
        if ($papeis === []) {
            foreach ($destinos as $dest) {
                $familia = strtoupper((string) ($dest['mat']->produto?->familia ?? ''));
                if ($familia === 'MP') {
                    $papeis[] = $dest;
                }
            }
        }
        if ($papeis === []) {
            return;
        }

        $empenhoSoma = '0';
        $consSoma = '0';
        foreach ($papeis as $dest) {
            $planejadaLinha = (string) $dest['mat']->qtde_planejada;
            $baseLinha = bccomp($planejadaLinha, '0', PadraoDecimal::SCALE_QTY) > 0
                ? $planejadaLinha
                : (string) $dest['mat']->qtde_requisitada;
            $empenhoSoma = bcadd($empenhoSoma, $baseLinha, PadraoDecimal::SCALE_QTY + 4);
            $consSoma = bcadd($consSoma, (string) $dest['consumida'], PadraoDecimal::SCALE_QTY + 4);
        }
        $empenhoSoma = PadraoDecimal::roundHalfUp($empenhoSoma, PadraoDecimal::SCALE_QTY);
        $consSoma = PadraoDecimal::roundHalfUp($consSoma, PadraoDecimal::SCALE_QTY);
        if (bccomp($empenhoSoma, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return;
        }

        $fracaoBoa = bcdiv($qtdeBoa, $qtdePlanejadaOp, 8);
        $necessario = PadraoDecimal::roundHalfUp(
            bcmul($empenhoSoma, $fracaoBoa, PadraoDecimal::SCALE_QTY + 4),
            PadraoDecimal::SCALE_QTY
        );
        $tolFrac = bcdiv($tolPct, '100', 8);
        $minimo = PadraoDecimal::roundHalfUp(
            bcmul($necessario, bcsub('1', $tolFrac, 8), PadraoDecimal::SCALE_QTY + 4),
            PadraoDecimal::SCALE_QTY
        );
        if (bccomp($minimo, '0', PadraoDecimal::SCALE_QTY) < 0) {
            $minimo = '0';
        }

        if (bccomp($consSoma, $minimo, PadraoDecimal::SCALE_QTY) < 0) {
            throw ValidationException::withMessages([
                'materiais' => [
                    "Papel insuficiente para a quantidade boa: consumido {$consSoma}, necessário pelo menos {$minimo} (rendimento da OP ±{$tolPct}%). Avaria da separação não entra no consumo de processo. Sem substrato correspondente não há etiqueta a concluir. Requisite papel complementar, reduza a quantidade boa ou ajuste retorno/perda de processo.",
                ],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $materiaisIn
     * @return array<string, mixed>
     */
    private function findMaterialInput(array $materiaisIn, int $materialId, int $produtoId): array
    {
        foreach ($materiaisIn as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (isset($row['material_id']) && (int) $row['material_id'] === $materialId) {
                return $row;
            }
            if (isset($row['produto_id']) && (int) $row['produto_id'] === $produtoId) {
                return $row;
            }
        }

        return ['qtde_retorno' => '0', 'qtde_perda' => '0'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toOut(OrdemProducao $o, bool $detalhe = false): array
    {
        $out = [
            'id' => $o->id,
            'codigo' => $o->codigo,
            'status' => $o->status,
            'qtde_planejada' => (string) $o->qtde_planejada,
            'qtde_boa' => $o->qtde_boa !== null ? (string) $o->qtde_boa : null,
            'qtde_refugo' => (string) $o->qtde_refugo,
            'resultado_modelos' => is_array($o->resultado_modelos) ? $o->resultado_modelos : null,
            'fora_tolerancia' => (bool) $o->fora_tolerancia,
            'motivo_fora_tolerancia' => $o->motivo_fora_tolerancia,
            'custo_materiais' => $o->custo_materiais !== null ? (string) $o->custo_materiais : null,
            'pedido' => $o->pedido ? [
                'id' => $o->pedido->id,
                'codigo' => $o->pedido->codigo,
                'status' => $o->pedido->status,
                'tolerancia_qtd_pct' => isset($o->pedido->tolerancia_qtd_pct)
                    ? (string) $o->pedido->tolerancia_qtd_pct
                    : null,
            ] : null,
            'pedido_item' => $o->pedidoItem ? [
                'id' => $o->pedidoItem->id,
                'descricao' => $o->pedidoItem->descricao,
                'necessidade' => $o->pedidoItem->necessidade,
                'qtde_pedida' => (string) $o->pedidoItem->qtde_pedida,
                'largura_mm' => self::larguraMmEspecificacao($o->pedidoItem->especificacao),
                'maquina' => self::maquinaEspecificacao($o->pedidoItem->especificacao),
            ] : null,
            'iniciada_em' => optional($o->iniciada_em)?->toIso8601String(),
            'concluida_em' => optional($o->concluida_em)?->toIso8601String(),
            'cancelada_em' => optional($o->cancelada_em)?->toIso8601String(),
            'motivo_cancelamento' => $o->motivo_cancelamento,
            'created_at' => optional($o->created_at)?->toIso8601String(),
        ];

        if ($detalhe) {
            $o->loadMissing(['criador:id,name', 'atualizador:id,name']);
            $out['updated_at'] = optional($o->updated_at)?->toIso8601String();
            $out['criado_por'] = OrdemProducao::userStampFrom($o->criador);
            $out['atualizado_por'] = OrdemProducao::userStampFrom($o->atualizador);
            $out['observacao'] = $o->observacao;
            $out['pode_devolver_ao_pedido'] = $this->podeDevolverAoPedido($o);
            $out['pa_movimento'] = $o->paMovimento ? [
                'id' => $o->paMovimento->id,
                'codigo' => $o->paMovimento->codigo,
                'tipo' => $o->paMovimento->tipo,
            ] : null;
            $out['parceiro'] = $o->pedido?->parceiro ? [
                'id' => $o->pedido->parceiro->id,
                'codigo' => $o->pedido->parceiro->codigo,
                'razao_social' => $o->pedido->parceiro->razao_social,
            ] : null;
            $emp = Empresa::query()->findOrFail($o->empresa_id);
            $dispon = $this->disponibilidadeMateriais($emp, $o);
            $out['materiais'] = $dispon['materiais'];
            $out['disponibilidade'] = $dispon['resumo'];
            $out['rastreio'] = $this->rastreio->paraOp($emp, $o);
            $emb = $this->embalagem->vigenteDaOp($emp, $o);
            $out['embalagem'] = $emb
                ? $this->embalagem->toOut($emb->load(['bobinas', 'caixas']))
                : null;
            $out['pode_embalar'] = $o->status === OrdemProducao::STATUS_CONCLUIDA;
            $out['pedido_misto'] = $this->embalagem->pedidoMistoDaOp($o);
            $out['pode_desfazer_saida'] = $this->podeDesfazerSaidaKit($o);
            $out['handoff'] = $this->coleta->handoffToOut($o);
            $out['pode_entregar_insumos'] = in_array($o->status, OrdemProducao::STATUSES_ABERTOS, true)
                && $o->insumos_entregues_em === null
                && $o->materiais->contains(
                    fn (OrdemProducaoMaterial $m) => $m->saida_movimento_id !== null
                        && ! OrdemProducaoMaterial::foraDoKit((string) $m->componente)
                );
            $out['ficha_retirada'] = $this->coleta->fichaDe($emp, $o, $dispon['materiais']);
            $out['fecho_modelos'] = $this->modelosParaFecho($o);
            $out['pode_fechar'] = in_array($o->status, OrdemProducao::STATUSES_ABERTOS, true)
                && $o->materiais->contains(
                    fn (OrdemProducaoMaterial $m) => $m->saida_movimento_id !== null
                );
        }

        return $out;
    }

    /**
     * Transparência de saldo na OP (leitura) — não reserva nem cria NEC.
     *
     * @return array{
     *   materiais: list<array<string, mixed>>,
     *   resumo: array{
     *     aguardando_material: bool,
     *     linhas_com_faltante: int,
     *     componentes_nao_casados: list<array{componente: string, origem_texto: string, motivo: string}>,
     *     guia_apontada: list<array{componente: string, origem_texto: string, qtde: string, unidade: string}>
     *   }
     * }
     */
    private function disponibilidadeMateriais(Empresa $empresa, OrdemProducao $o): array
    {
        $produtoIds = $o->materiais
            ->pluck('produto_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $saldos = $produtoIds === []
            ? collect()
            : EstoqueSaldo::query()
                ->with('endereco:id,codigo,nome')
                ->where('empresa_id', $empresa->id)
                ->whereIn('produto_id', $produtoIds)
                ->get()
                ->keyBy('produto_id');

        $linhasComFaltante = 0;
        // Tubete/caixa: fora do kit (pacote · embalagem PA). Legado só é ocultado.
        // OPs antigas sem plano: «Passa» → hidrata partida_prevista a partir da SAIDA.
        foreach ($o->materiais as $matHidrata) {
            $this->garantirPartidaPrevistaHidratada($empresa, $o, $matHidrata);
        }
        $materiais = $o->materiais
            ->filter(fn (OrdemProducaoMaterial $m) => ! OrdemProducaoMaterial::foraDoKit((string) $m->componente))
            ->values()
            ->map(function (OrdemProducaoMaterial $m) use ($empresa, $o, $saldos, &$linhasComFaltante) {
            $pendente = $m->saida_movimento_id === null
                || bccomp((string) $m->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) <= 0;
            $disponivel = $saldos->get((int) $m->produto_id)
                ? PadraoDecimal::roundHalfUp((string) $saldos->get((int) $m->produto_id)->qtde, PadraoDecimal::SCALE_QTY)
                : PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
            $planejada = PadraoDecimal::roundHalfUp((string) $m->qtde_planejada, PadraoDecimal::SCALE_QTY);
            $faltante = '0.0000';
            if ($pendente && bccomp($planejada, '0', PadraoDecimal::SCALE_QTY) > 0) {
                $faltante = bccomp($disponivel, $planejada, PadraoDecimal::SCALE_QTY) < 0
                    ? PadraoDecimal::roundHalfUp(
                        bcsub($planejada, $disponivel, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    )
                    : PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
            }
            $aguardando = $pendente && bccomp($faltante, '0', PadraoDecimal::SCALE_QTY) > 0;
            $comp = strtoupper((string) $m->componente);
            $escolher = $pendente
                && ! $m->produto
                && in_array($comp, ['PAPEL', 'ACABAMENTO'], true);
            if ($escolher) {
                $disponivel = PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
                $faltante = bccomp($planejada, '0', PadraoDecimal::SCALE_QTY) > 0
                    ? $planejada
                    : PadraoDecimal::roundHalfUp('0', PadraoDecimal::SCALE_QTY);
                $aguardando = bccomp($faltante, '0', PadraoDecimal::SCALE_QTY) > 0;
            }

            // Bobina: disponibilidade = mesma largura da coleta (não saldo SKU agregado).
            $retirada = null;
            if (! $escolher && $m->produto) {
                $retirada = $this->coleta->daLinha($empresa, $o, $m);
                if ($pendente && $this->coleta->baixaVolumeInteiro($m->produto)) {
                    $disponivel = $this->somaQtdeVolumesRetirada($retirada);
                    $faltante = PadraoDecimal::roundHalfUp(
                        (string) ($retirada['qtde_faltante'] ?? '0'),
                        PadraoDecimal::SCALE_QTY
                    );
                    if (bccomp($planejada, '0', PadraoDecimal::SCALE_QTY) > 0
                        && bccomp($faltante, '0', PadraoDecimal::SCALE_QTY) <= 0
                        && empty($retirada['suficiente'])
                    ) {
                        // Cobertura em metros pode falhar com faltante 0 em m² — ainda aguarda.
                        $faltante = $planejada;
                    }
                    $aguardando = empty($retirada['suficiente']);
                }
            }
            if ($aguardando) {
                $linhasComFaltante++;
            }

            return [
                'id' => $m->id,
                'produto' => ! $escolher && $m->produto ? [
                    'id' => $m->produto->id,
                    'codigo' => $m->produto->codigo,
                    'descricao_fiscal' => $m->produto->descricao_fiscal,
                    'descricao_comercial' => $m->produto->descricao_comercial,
                    'unidade_interna' => $m->produto->unidade_interna,
                    'familia' => $m->produto->familia,
                    'controla_lote' => (bool) $m->produto->controla_lote,
                    'largura_mm' => self::larguraMmAtributo($m->produto->atributos ?? null),
                ] : null,
                'componente' => $m->componente,
                'origem_texto' => $m->origem_texto,
                'grupo' => $m->grupo ? [
                    'id' => (int) $m->grupo->id,
                    'codigo' => $m->grupo->codigo,
                    'nome' => $m->grupo->nome,
                ] : null,
                'escolher_produto' => $escolher,
                'opcoes' => $escolher
                    ? $this->coleta->opcoesBobina($empresa, $m)
                    : ($pendente && $m->produto && ! $m->produto->controla_lote
                        ? $this->coleta->opcoesUnidade($empresa, $m)
                        : []),
                'opcoes_fora' => $escolher ? $this->coleta->opcoesForaDoGrupo($empresa, $m) : [],
                'qtde_planejada' => (string) $m->qtde_planejada,
                'qtde_requisitada' => (string) $m->qtde_requisitada,
                'qtde_avaria' => (string) ($m->qtde_avaria ?? '0'),
                'motivo_avaria' => $m->motivo_avaria,
                'avaria_em' => optional($m->avaria_em)?->toIso8601String(),
                'precisa_complementar' => $this->materialPrecisaComplementar($m),
                'avaria_lotes' => array_values(array_map(
                    static fn (array $row): array => [
                        'lote_id' => (int) ($row['lote_id'] ?? 0),
                        'qtde' => PadraoDecimal::roundHalfUp((string) ($row['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY),
                        'motivo' => isset($row['motivo']) ? (string) $row['motivo'] : null,
                    ],
                    is_array($m->avaria_lotes) ? $m->avaria_lotes : []
                )),
                'consumo_bobina' => $this->consumoBobinaToOut($empresa, $o, $m),
                'partida_prevista' => array_values(array_map(
                    static function (array $row): array {
                        $bobinas = PartidaBobina::bobinasRetorno($row);
                        $avaria = is_array($row['avaria_aplicada'] ?? null) ? $row['avaria_aplicada'] : null;
                        $baldes = is_array($avaria['baldes'] ?? null) ? $avaria['baldes'] : null;

                        return [
                            'tipo' => (string) ($row['tipo'] ?? PartidaBobina::TIPO_PARTIDA),
                            'lote_pai_id' => (int) ($row['lote_pai_id'] ?? 0),
                            'L_p' => isset($row['L_p']) ? (string) $row['L_p'] : null,
                            'C_p' => isset($row['C_p']) ? (string) $row['C_p'] : null,
                            'L_n' => isset($row['L_n']) ? (string) $row['L_n'] : null,
                            'C_n' => isset($row['C_n']) ? (string) $row['C_n'] : null,
                            'C_u_previsto' => isset($row['C_u_previsto']) ? (string) $row['C_u_previsto'] : null,
                            'C_u_real' => isset($row['C_u_real']) ? (string) $row['C_u_real'] : null,
                            'consumo_confirmado' => (bool) ($row['consumo_confirmado'] ?? false),
                            'consumo_origem' => isset($row['consumo_origem']) ? (string) $row['consumo_origem'] : null,
                            'area_pai' => isset($row['area_pai']) ? (string) $row['area_pai'] : null,
                            'area_consumida' => isset($row['area_consumida']) ? (string) $row['area_consumida'] : null,
                            'area_retorno' => PartidaBobina::areaRetorno($row),
                            'refile' => is_array($row['refile'] ?? null) ? $row['refile'] : null,
                            'sobra' => is_array($row['sobra'] ?? null) ? $row['sobra'] : null,
                            'bobinas' => $bobinas,
                            'status' => (string) ($row['status'] ?? 'pendente'),
                            'volumes_gerados' => is_array($row['volumes_gerados'] ?? null)
                                ? array_values($row['volumes_gerados'])
                                : [],
                            // Auditoria da perda no plano (ADR: Sobra → Refile → Produção).
                            'avaria_aplicada' => $avaria === null ? null : [
                                'qtde' => isset($avaria['qtde'])
                                    ? PadraoDecimal::roundHalfUp((string) $avaria['qtde'], PadraoDecimal::SCALE_QTY)
                                    : null,
                                'baldes' => $baldes === null ? null : [
                                    'sobra' => isset($baldes['sobra'])
                                        ? PadraoDecimal::roundHalfUp((string) $baldes['sobra'], PadraoDecimal::SCALE_QTY)
                                        : '0.0000',
                                    'refile' => isset($baldes['refile'])
                                        ? PadraoDecimal::roundHalfUp((string) $baldes['refile'], PadraoDecimal::SCALE_QTY)
                                        : '0.0000',
                                    'producao' => isset($baldes['producao'])
                                        ? PadraoDecimal::roundHalfUp((string) $baldes['producao'], PadraoDecimal::SCALE_QTY)
                                        : '0.0000',
                                ],
                            ],
                        ];
                    },
                    is_array($m->partida_prevista) ? $m->partida_prevista : []
                )),
                'qtde_consumida' => (string) $m->qtde_consumida,
                'qtde_retorno' => (string) $m->qtde_retorno,
                'qtde_perda' => (string) $m->qtde_perda,
                'unidade' => $m->unidade,
                'pendente' => $pendente,
                'qtde_disponivel' => $disponivel,
                'local' => $escolher || $m->produto?->controla_lote
                    ? null
                    : $saldos->get((int) $m->produto_id)?->endereco?->resumo(),
                'qtde_faltante' => $faltante,
                'aguardando_material' => $aguardando,
                'saida_movimento_id' => $m->saida_movimento_id,
                'retorno_movimento_id' => $m->retorno_movimento_id,
                'retirada' => $retirada,
            ];
        })->all();

        $naoCasados = [];
        $guia = [];
        if ($o->pedido && $o->pedidoItem
            && in_array($o->status, OrdemProducao::STATUSES_ABERTOS, true)
        ) {
            $naoCasados = $this->bom->naoCasados($empresa, $o->pedido, $o->pedidoItem);
            $guia = $this->bom->guiaApontada($empresa, $o->pedido, $o->pedidoItem);
        }

        return [
            'materiais' => $materiais,
            'resumo' => [
                'aguardando_material' => $linhasComFaltante > 0,
                'linhas_com_faltante' => $linhasComFaltante,
                'componentes_nao_casados' => $naoCasados,
                'guia_apontada' => $guia,
            ],
        ];
    }

    /**
     * Fila do almoxarifado (leitura) — ADR coleta dirigida Fase B.
     *
     * @return array<string, mixed>
     */
    public function filaRetiradas(Empresa $empresa): array
    {
        return $this->coleta->fila($empresa);
    }

    /**
     * Material já baixado chega na máquina (Fase C). Sem segundo MOV.
     *
     * @param  array{recebido_por: string}  $data
     * @return array<string, mixed>
     */
    public function entregarInsumos(Empresa $empresa, OrdemProducao $op, array $data): array
    {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            throw ValidationException::withMessages([
                'status' => ['OP deve estar ABERTA ou EM_ANDAMENTO.'],
            ]);
        }

        $nome = trim((string) ($data['recebido_por'] ?? ''));
        if (mb_strlen($nome) < 2) {
            throw ValidationException::withMessages([
                'recebido_por' => ['Informe quem recebeu na produção (mínimo 2 caracteres).'],
            ]);
        }

        $op = DB::transaction(function () use ($op, $nome) {
            $op = OrdemProducao::query()->lockForUpdate()->findOrFail($op->id);
            $temSaida = OrdemProducaoMaterial::query()
                ->where('ordem_producao_id', $op->id)
                ->whereNotNull('saida_movimento_id')
                ->noKit()
                ->exists();
            if (! $temSaida) {
                throw ValidationException::withMessages([
                    'materiais' => ['Não há saída requisitada para entregar na produção.'],
                ]);
            }
            if ($op->insumos_entregues_em !== null) {
                throw ValidationException::withMessages([
                    'handoff' => ['Esta retirada já foi entregue na produção.'],
                ]);
            }
            $op->insumos_entregues_em = now();
            $op->insumos_entregues_por = Auth::id();
            $op->insumos_recebidos_nome = $nome;
            $op->save();

            return $op;
        });

        return $this->show($op->fresh());
    }

    /**
     * Preview da retirada (qtde custom — complementar / extra).
     *
     * @return array<string, mixed>
     */
    public function previewRetirada(
        Empresa $empresa,
        OrdemProducao $op,
        array $data,
    ): array {
        if ($op->empresa_id !== $empresa->id) {
            abort(404);
        }

        $materialId = isset($data['material_id']) ? (int) $data['material_id'] : 0;
        $produtoId = isset($data['produto_id']) ? (int) $data['produto_id'] : 0;
        $qtdeRaw = $data['qtde'] ?? null;

        if ($materialId > 0) {
            $mat = OrdemProducaoMaterial::query()
                ->with('produto')
                ->where('ordem_producao_id', $op->id)
                ->where('id', $materialId)
                ->first();
            if (! $mat) {
                throw ValidationException::withMessages([
                    'material_id' => ['Material não pertence a esta OP.'],
                ]);
            }

            return $this->coleta->daLinha(
                $empresa,
                $op,
                $mat,
                $qtdeRaw !== null && $qtdeRaw !== '' ? (string) $qtdeRaw : null,
            );
        }

        if ($produtoId <= 0) {
            throw ValidationException::withMessages([
                'material_id' => ['Informe material_id ou produto_id.'],
            ]);
        }

        $produto = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('id', $produtoId)
            ->first();
        if (! $produto) {
            throw ValidationException::withMessages([
                'produto_id' => ['Produto não encontrado nesta empresa.'],
            ]);
        }

        $qtde = PadraoDecimal::parseStrict((string) ($qtdeRaw ?? ''), PadraoDecimal::SCALE_QTY);
        if ($qtde === null || bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            throw ValidationException::withMessages([
                'qtde' => ['Informe a quantidade da retirada.'],
            ]);
        }

        $out = $this->coleta->preview($empresa, $produto, $qtde);
        $out['volumes_baixados'] = $this->coleta->volumesBaixados($empresa, $op, $produto->id);

        return $out;
    }

    /**
     * «Passa» / partida → planos de retorno previstos (antes da baixa).
     * Aloca metros da necessidade na ordem dos volumes (FEFO / escolha).
     *
     * @param  list<array{lote_id?: int, qtde?: string}>  $volumes
     * @return list<array<string, mixed>>
     */
    private function planosPartidaDosVolumes(
        Empresa $empresa,
        OrdemProducao $op,
        Produto $produto,
        array $volumes,
        string         $necessidadeM2,
        ?string $metrosUsadosTotal = null,
    ): array {
        if (! $this->coleta->produtoPermitePartida($produto) || $volumes === []) {
            return [];
        }
        $op->loadMissing('pedidoItem:id,especificacao');
        $larguraPapel = self::larguraMmEspecificacao($op->pedidoItem?->especificacao);
        if ($larguraPapel === null || $larguraPapel === '') {
            return [];
        }

        $metrosNeed = $this->metrosNecessidadePartida(
            $op,
            $produto,
            $larguraPapel,
            $necessidadeM2,
        );
        if ($metrosNeed === null) {
            return [];
        }

        $restante = $metrosUsadosTotal !== null && $metrosUsadosTotal !== ''
            ? PadraoDecimal::roundHalfUp($metrosUsadosTotal, PadraoDecimal::SCALE_DIM)
            : (string) $metrosNeed;
        $planos = [];
        foreach ($volumes as $row) {
            $loteId = (int) ($row['lote_id'] ?? 0);
            if ($loteId <= 0) {
                continue;
            }
            $lote = EstoqueLote::query()
                ->where('empresa_id', $empresa->id)
                ->where('produto_id', $produto->id)
                ->where('id', $loteId)
                ->first();
            if (! $lote) {
                continue;
            }
            $cP = $lote->comprimento_m;
            $qtdeVol = isset($row['qtde'])
                ? PadraoDecimal::roundHalfUp((string) $row['qtde'], PadraoDecimal::SCALE_QTY)
                : null;
            // Após SAIDA o writer zera comprimento — reconstitui C (M = qtde; M2 = área ÷ L).
            if ($cP === null || $cP === '' || bccomp((string) $cP, '0', 4) <= 0) {
                $cP = $this->comprimentoReconstituidoDoVolume($lote, $produto, $qtdeVol);
                if ($cP === null) {
                    continue;
                }
            }
            $cP = PadraoDecimal::roundHalfUp((string) $cP, PadraoDecimal::SCALE_DIM);
            if (bccomp($restante, '0', PadraoDecimal::SCALE_DIM) <= 0) {
                // Volume inteiro além da necessidade — tudo é sobra/partida sem consumo.
                $cU = '0.00';
            } else {
                $cU = bccomp($cP, $restante, PadraoDecimal::SCALE_DIM) <= 0 ? $cP : $restante;
                $restante = PadraoDecimal::roundHalfUp(
                    bcsub($restante, $cU, PadraoDecimal::SCALE_DIM + 4),
                    PadraoDecimal::SCALE_DIM
                );
            }

            if (PartidaBobina::ehMaisLarga($lote->largura_mm, $larguraPapel)) {
                $plano = PartidaBobina::planejar(
                    $lote->largura_mm,
                    $cP,
                    $larguraPapel,
                    $metrosNeed,
                    $loteId,
                    $cU,
                );
                if (($plano['aplica'] ?? false) === true) {
                    $planos[] = PartidaBobina::paraPersistencia($plano);
                }

                continue;
            }

            if (PartidaBobina::cabeNaLargura($lote->largura_mm, $larguraPapel, PartidaBobina::MODO_EXATO)) {
                $plano = PartidaBobina::planejarSobraComprimento(
                    $lote->largura_mm,
                    $cP,
                    $larguraPapel,
                    $metrosNeed,
                    $loteId,
                    $cU,
                );
                if (($plano['aplica'] ?? false) === true) {
                    $planos[] = PartidaBobina::paraPersistencia($plano);
                }
            }
        }

        return $planos;
    }

    /**
     * Se qtde_planejada copiou metragem (m) no lugar de m² da faixa, corrige para o m² canônico.
     * Assim Precisa·Saiu·Passa e o plano usam a mesma necessidade.
     */
    private function corrigirPlanejadaSeMetragemVazada(OrdemProducaoMaterial $mat, OrdemProducao $op): void
    {
        $op->loadMissing('pedidoItem:id,especificacao');
        $espec = $op->pedidoItem?->especificacao;
        if (is_string($espec)) {
            $espec = json_decode($espec, true);
        }
        $faixa = is_array($espec) && is_array($espec['faixa'] ?? null) ? $espec['faixa'] : [];
        if ($faixa === []) {
            return;
        }
        $m2Faixa = isset($faixa['m2'])
            ? PadraoDecimal::roundHalfUp((string) $faixa['m2'], PadraoDecimal::SCALE_QTY)
            : null;
        $metragemFaixa = isset($faixa['metragem'])
            ? PadraoDecimal::roundHalfUp((string) $faixa['metragem'], PadraoDecimal::SCALE_DIM)
            : null;
        $plan = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
        if ($m2Faixa === null || $metragemFaixa === null) {
            return;
        }
        if (bccomp($m2Faixa, '0', PadraoDecimal::SCALE_QTY) <= 0
            || bccomp($metragemFaixa, '0', PadraoDecimal::SCALE_DIM) <= 0) {
            return;
        }
        if (bccomp($plan, $metragemFaixa, 1) === 0 && bccomp($plan, $m2Faixa, 1) !== 0) {
            $mat->qtde_planejada = $m2Faixa;
            $mat->save();
        }
    }

    /**
     * Metros lineares da necessidade do Passa/partida.
     * BOM = m²; se planejada copiou metragem da faixa, usa m² da faixa; SKU M sem área → metros crus.
     */
    private function metrosNecessidadePartida(
        OrdemProducao $op,
        Produto $produto,
        string $larguraPapelMm,
        string $necessidade,
    ): ?string {
        $necessidade = PadraoDecimal::roundHalfUp($necessidade, PadraoDecimal::SCALE_QTY);
        if (bccomp($necessidade, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return null;
        }

        $op->loadMissing('pedidoItem:id,especificacao');
        $espec = $op->pedidoItem?->especificacao;
        if (is_string($espec)) {
            $espec = json_decode($espec, true);
        }
        $faixa = is_array($espec) && is_array($espec['faixa'] ?? null) ? $espec['faixa'] : [];
        $m2Faixa = isset($faixa['m2'])
            ? PadraoDecimal::roundHalfUp((string) $faixa['m2'], PadraoDecimal::SCALE_QTY)
            : null;
        $metragemFaixa = isset($faixa['metragem'])
            ? PadraoDecimal::roundHalfUp((string) $faixa['metragem'], PadraoDecimal::SCALE_DIM)
            : null;
        // planejada ≈ metragem e faixa tem m² distinto → vazou metro linear no campo de área.
        $areaCanon = $necessidade;
        if ($m2Faixa !== null
            && bccomp($m2Faixa, '0', PadraoDecimal::SCALE_QTY) > 0
            && $metragemFaixa !== null
            && bccomp($metragemFaixa, '0', PadraoDecimal::SCALE_DIM) > 0
            && bccomp($necessidade, $metragemFaixa, 1) === 0
            && bccomp($necessidade, $m2Faixa, 1) !== 0) {
            $areaCanon = $m2Faixa;
        }

        $geoNeed = VolumeGeometria::fechar($larguraPapelMm, null, $areaCanon, 'M2');
        if ($geoNeed['status'] === VolumeGeometria::STATUS_FECHADO
            && $geoNeed['comprimento_m'] !== null
            && bccomp((string) $geoNeed['comprimento_m'], '0', PadraoDecimal::SCALE_DIM) > 0) {
            return PadraoDecimal::roundHalfUp(
                (string) $geoNeed['comprimento_m'],
                PadraoDecimal::SCALE_DIM
            );
        }

        $un = strtoupper(str_replace('²', '2', (string) ($produto->unidade_interna ?? '')));
        if (in_array($un, ['M', 'MT', 'ML'], true)) {
            return PadraoDecimal::roundHalfUp($necessidade, PadraoDecimal::SCALE_DIM);
        }

        return null;
    }

    /**
     * C do volume pai após SAIDA (writer zera comprimento): M → qtde (metro); M2 → área ÷ L.
     * Nunca interpretar qtde linear como m² (1000 m ≠ 1000 m² → 6.451 m fantasma).
     */
    private function comprimentoReconstituidoDoVolume(
        EstoqueLote $lote,
        Produto $produto,
        ?string $qtdeVol,
    ): ?string {
        if ($qtdeVol === null || bccomp($qtdeVol, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return null;
        }
        $un = strtoupper(str_replace('²', '2', (string) ($lote->unidade ?: $produto->unidade_interna ?? '')));
        if (in_array($un, ['M', 'MT', 'ML'], true)) {
            return PadraoDecimal::roundHalfUp($qtdeVol, PadraoDecimal::SCALE_DIM);
        }
        $l = $lote->largura_mm !== null && $lote->largura_mm !== ''
            ? (string) $lote->largura_mm
            : null;
        if ($l === null) {
            return null;
        }
        $geoRec = VolumeGeometria::fechar($l, null, $qtdeVol, 'M2');
        if ($geoRec['status'] !== VolumeGeometria::STATUS_FECHADO || $geoRec['comprimento_m'] === null) {
            return null;
        }

        return (string) $geoRec['comprimento_m'];
    }

    /**
     * Materializa refile + sobra («Passa») como volumes novos (pai permanece qtde 0).
     * Mesmo caminho para partida e sobra_comprimento — 1 bobina física por largura × metro.
     *
     * @param  array<string, mixed>  $plano
     * @param  array<string, int>  $locaisPorChave  chave "{pai}-{tipo}" => endereco_id
     * @return array{qtde: string, custo_unitario: mixed, ordem: int, volumes_gerados: list<array{lote_id: int, tipo: string, qtde: string, largura_mm: string, comprimento_m: string, endereco_id: int|null}>}
     */
    private function materializarPartidaSobra(
        Empresa $empresa,
        OrdemProducao $op,
        Produto $produto,
        EstoqueMovimento $mov,
        OrdemProducaoMaterial $mat,
        array $plano,
        mixed $custoUnit,
        int $ordemItem,
        array $locaisPorChave = [],
    ): array {
        $filhos = [];
        if (is_array($plano['refile'] ?? null) && bccomp((string) ($plano['refile']['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
            $filhos[] = ['tipo' => 'refile', 'geo' => $plano['refile']];
        }
        if (is_array($plano['sobra'] ?? null) && bccomp((string) ($plano['sobra']['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
            $filhos[] = ['tipo' => 'sobra', 'geo' => $plano['sobra']];
        }
        if ($filhos === []) {
            throw ValidationException::withMessages([
                'volumes' => ['Esta partida não tem sobra a devolver (tudo foi usado).'],
            ]);
        }

        $paiId = (int) ($plano['lote_pai_id'] ?? 0);
        $pai = $paiId > 0
            ? EstoqueLote::query()->where('empresa_id', $empresa->id)->where('id', $paiId)->first()
            : null;

        $qtdeTotal = '0';
        $gerados = [];
        $seq = 1;
        foreach ($filhos as $filho) {
            $geo = $filho['geo'];
            $tipoFilho = (string) $filho['tipo'];
            $qtde = PadraoDecimal::roundHalfUp((string) $geo['qtde'], PadraoDecimal::SCALE_QTY);
            $base = 'PRT-'.$op->codigo.'-'.$paiId.'-'.$seq;
            $chaveLocal = $paiId.'-'.$tipoFilho;
            $enderecoId = (int) ($locaisPorChave[$chaveLocal] ?? 0);
            $loteRef = [
                'codigo' => $base,
                'volume_novo' => true,
                'largura_mm' => (string) $geo['largura_mm'],
                'comprimento_m' => (string) $geo['comprimento_m'],
                'origem_tipo' => EstoqueLote::ORIGEM_PRODUCAO,
                'origem_id' => (int) $op->id,
                'data_entrada' => now()->toDateString(),
                'data_validade' => optional($pai?->data_validade)?->format('Y-m-d'),
                'data_fabricacao' => optional($pai?->data_fabricacao)?->format('Y-m-d'),
                'nf_numero' => $pai?->nf_numero,
                'fornecedor_id' => $pai?->fornecedor_id,
            ];
            if ($enderecoId > 0) {
                $loteRef['endereco_id'] = $enderecoId;
            }
            $aplicado = $this->saldos->aplicarEntradaUnitario(
                $empresa,
                $produto,
                $qtde,
                $custoUnit,
                $loteRef
            );
            $custoUnit = $aplicado['valor_unitario'];
            $novoId = (int) ($aplicado['lote_id'] ?? 0);
            // Garante L×C do plano (writer só preenche se vazio; sync pode recalcular C).
            if ($novoId > 0) {
                $novo = EstoqueLote::query()->where('empresa_id', $empresa->id)->where('id', $novoId)->first();
                if ($novo) {
                    $novo->largura_mm = (string) $geo['largura_mm'];
                    $novo->comprimento_m = (string) $geo['comprimento_m'];
                    $novo->save();
                }
            }
            EstoqueMovimentoItem::query()->create([
                'movimento_id' => $mov->id,
                'produto_id' => $produto->id,
                'lote_id' => $novoId > 0 ? $novoId : null,
                'qtde' => $qtde,
                'unidade' => $mat->unidade,
                'valor_unitario' => $aplicado['valor_unitario'],
                'valor_total' => $aplicado['valor_total'],
                'custo_medio_apos' => $aplicado['custo_medio_apos'],
                'ordem' => $ordemItem,
            ]);
            $gerados[] = [
                'lote_id' => $novoId,
                'tipo' => (string) $filho['tipo'],
                'qtde' => $qtde,
                'largura_mm' => (string) $geo['largura_mm'],
                'comprimento_m' => (string) $geo['comprimento_m'],
                'endereco_id' => $enderecoId > 0 ? $enderecoId : null,
            ];
            $qtdeTotal = bcadd($qtdeTotal, $qtde, PadraoDecimal::SCALE_QTY + 4);
            $ordemItem++;
            $seq++;
        }

        return [
            'qtde' => PadraoDecimal::roundHalfUp($qtdeTotal, PadraoDecimal::SCALE_QTY),
            'custo_unitario' => $custoUnit,
            'ordem' => $ordemItem,
            'volumes_gerados' => $gerados,
        ];
    }

    /**
     * Locais informados no kit: [{ lote_pai_id, tipo: refile|sobra, endereco_id }].
     *
     * @param  array<string, mixed>  $data
     * @return array<string, int>  chave "{pai}-{tipo}" => endereco_id
     */
    private function locaisRetornoDoPayload(array $data): array
    {
        $locaisIn = is_array($data['locais'] ?? null) ? array_values($data['locais']) : [];
        $out = [];
        foreach ($locaisIn as $row) {
            if (! is_array($row)) {
                continue;
            }
            $pai = (int) ($row['lote_pai_id'] ?? 0);
            $tipo = strtolower(trim((string) ($row['tipo'] ?? '')));
            $end = (int) ($row['endereco_id'] ?? 0);
            if ($pai <= 0 || ! in_array($tipo, ['refile', 'sobra'], true) || $end <= 0) {
                continue;
            }
            $out[$pai.'-'.$tipo] = $end;
        }

        return $out;
    }

    /**
     * Plano pendente coerente: Σ C_u ≈ necessidade · C_p ≈ comprimento real do volume · há sobra.
     *
     * @param  list<array<string, mixed>>  $pendentes
     * @param  array<int, string>  $qtdePorLote  lote_id => qtde do MOV
     */
    private function partidaPendenteCoerenteComPassa(
        OrdemProducao $op,
        Produto $produto,
        array $pendentes,
        string $necessidadeM2,
        ?string $larguraPapelMm,
        array $qtdePorLote,
    ): bool {
        if ($pendentes === [] || $larguraPapelMm === null || $larguraPapelMm === '') {
            return false;
        }
        $metrosNeed = $this->metrosNecessidadePartida($op, $produto, $larguraPapelMm, $necessidadeM2);
        if ($metrosNeed === null) {
            return false;
        }
        $un = strtoupper(str_replace('²', '2', (string) ($produto->unidade_interna ?? '')));
        $somaCu = '0';
        $nComSobra = 0;
        foreach ($pendentes as $p) {
            $pai = (int) ($p['lote_pai_id'] ?? 0);
            $qtdeVol = $pai > 0 ? ($qtdePorLote[$pai] ?? null) : null;
            $cP = PadraoDecimal::roundHalfUp((string) ($p['C_p'] ?? '0'), PadraoDecimal::SCALE_DIM);
            if ($qtdeVol !== null && bccomp($cP, '0', PadraoDecimal::SCALE_DIM) > 0) {
                $lote = $pai > 0
                    ? EstoqueLote::query()->where('id', $pai)->first()
                    : null;
                $cReal = $lote
                    ? $this->comprimentoReconstituidoDoVolume($lote, $produto, $qtdeVol)
                    : (in_array($un, ['M', 'MT', 'ML'], true)
                        ? PadraoDecimal::roundHalfUp($qtdeVol, PadraoDecimal::SCALE_DIM)
                        : null);
                // C_p fantasma (ex.: 6.451 m a partir de 1000 m lidos como m²).
                if ($cReal !== null && bccomp($cP, bcmul($cReal, '1.05', 4), PadraoDecimal::SCALE_DIM) > 0) {
                    return false;
                }
            }
            $cu = PadraoDecimal::roundHalfUp(
                (string) ($p['C_u_previsto'] ?? $p['C_u'] ?? '0'),
                PadraoDecimal::SCALE_DIM
            );
            $somaCu = bcadd($somaCu, $cu, PadraoDecimal::SCALE_DIM + 4);
            if (is_array($p['sobra'] ?? null)
                && bccomp((string) ($p['sobra']['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                $nComSobra++;
            }
        }
        $somaCu = PadraoDecimal::roundHalfUp($somaCu, PadraoDecimal::SCALE_DIM);
        $delta = bccomp($somaCu, $metrosNeed, PadraoDecimal::SCALE_DIM) >= 0
            ? bcsub($somaCu, $metrosNeed, PadraoDecimal::SCALE_DIM + 2)
            : bcsub($metrosNeed, $somaCu, PadraoDecimal::SCALE_DIM + 2);
        if (bccomp($delta, '0.05', PadraoDecimal::SCALE_DIM) > 0) {
            return false;
        }
        if ($nComSobra < 1) {
            return false;
        }

        return true;
    }

    /**
     * Volumes da SAIDA ainda fora (líquido SAIDA − ENTRADA_SOBRA), na ordem da baixa.
     *
     * @return list<array{lote_id: int, qtde: string}>
     */
    private function volumesSaidaAindaFora(Empresa $empresa, OrdemProducao $op, OrdemProducaoMaterial $mat): array
    {
        if (! $mat->produto_id) {
            return [];
        }
        $agg = [];
        $itens = EstoqueMovimentoItem::query()
            ->where('produto_id', $mat->produto_id)
            ->whereHas('movimento', function ($q) use ($empresa, $op) {
                $q->where('empresa_id', $empresa->id)
                    ->where('ordem_producao_id', $op->id)
                    ->whereIn('tipo', [
                        EstoqueMovimento::TIPO_SAIDA_PRODUCAO,
                        EstoqueMovimento::TIPO_ENTRADA_SOBRA,
                    ]);
            })
            ->with('movimento:id,tipo')
            ->orderBy('id')
            ->get(['id', 'movimento_id', 'lote_id', 'qtde']);
        foreach ($itens as $item) {
            $lid = (int) ($item->lote_id ?? 0);
            if ($lid <= 0) {
                continue;
            }
            $q = PadraoDecimal::roundHalfUp((string) $item->qtde, PadraoDecimal::SCALE_QTY);
            $tipo = (string) ($item->movimento?->tipo ?? '');
            if ($tipo === EstoqueMovimento::TIPO_SAIDA_PRODUCAO) {
                $agg[$lid] = isset($agg[$lid])
                    ? PadraoDecimal::roundHalfUp(bcadd($agg[$lid], $q, PadraoDecimal::SCALE_QTY + 4), PadraoDecimal::SCALE_QTY)
                    : $q;
            } elseif ($tipo === EstoqueMovimento::TIPO_ENTRADA_SOBRA) {
                $atual = $agg[$lid] ?? '0.0000';
                $agg[$lid] = PadraoDecimal::roundHalfUp(
                    bcsub($atual, $q, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                );
            }
        }
        foreach (is_array($mat->partida_prevista) ? $mat->partida_prevista : [] as $plano) {
            if (($plano['status'] ?? '') !== 'devolvido') {
                continue;
            }
            $pai = (int) ($plano['lote_pai_id'] ?? 0);
            if ($pai > 0) {
                unset($agg[$pai]);
            }
        }
        $out = [];
        foreach ($agg as $lid => $q) {
            if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                continue;
            }
            $out[] = ['lote_id' => (int) $lid, 'qtde' => $q];
        }

        return $out;
    }

    /**
     * @param  list<array{lote_id: int, qtde: string}>  $volumes
     * @return array{metros_previsto: string, metros_teto: string, metros_efetivo: string, origem: ?string, confirmado: bool}|null
     */
    private function resumoConsumoBobina(
        Empresa $empresa,
        OrdemProducao $op,
        OrdemProducaoMaterial $mat,
        array $volumes,
        string $necessidadeM2,
    ): ?array {
        if (! $mat->produto) {
            return null;
        }
        $op->loadMissing('pedidoItem:id,especificacao');
        $larguraPapel = self::larguraMmEspecificacao($op->pedidoItem?->especificacao);
        if ($larguraPapel === null || $larguraPapel === '') {
            return null;
        }
        $metrosNeed = $this->metrosNecessidadePartida($op, $mat->produto, $larguraPapel, $necessidadeM2);
        if ($metrosNeed === null) {
            return null;
        }
        $teto = '0.00';
        foreach ($volumes as $row) {
            $lote = EstoqueLote::query()
                ->where('empresa_id', $empresa->id)
                ->where('id', (int) $row['lote_id'])
                ->first();
            if (! $lote) {
                continue;
            }
            $cP = $lote->comprimento_m;
            if ($cP === null || $cP === '' || bccomp((string) $cP, '0', 4) <= 0) {
                $cP = $this->comprimentoReconstituidoDoVolume($lote, $mat->produto, $row['qtde']);
            }
            if ($cP === null) {
                continue;
            }
            $teto = PadraoDecimal::roundHalfUp(
                bcadd($teto, (string) $cP, PadraoDecimal::SCALE_DIM + 4),
                PadraoDecimal::SCALE_DIM
            );
        }
        $previsto = bccomp($metrosNeed, $teto, PadraoDecimal::SCALE_DIM) <= 0 ? $metrosNeed : $teto;
        $planos = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
        $somaPrev = '0.00';
        $somaReal = '0.00';
        $nPlanos = 0;
        $temReal = false;
        $confirmado = false;
        $origem = null;
        foreach ($planos as $p) {
            $st = (string) ($p['status'] ?? '');
            if (! in_array($st, ['pendente', 'consumido'], true)) {
                continue;
            }
            $nPlanos++;
            $somaPrev = PadraoDecimal::roundHalfUp(
                bcadd($somaPrev, (string) ($p['C_u_previsto'] ?? '0'), PadraoDecimal::SCALE_DIM + 4),
                PadraoDecimal::SCALE_DIM
            );
            if (isset($p['C_u_real']) && $p['C_u_real'] !== null && $p['C_u_real'] !== '') {
                $temReal = true;
                $somaReal = PadraoDecimal::roundHalfUp(
                    bcadd($somaReal, (string) $p['C_u_real'], PadraoDecimal::SCALE_DIM + 4),
                    PadraoDecimal::SCALE_DIM
                );
            }
            if (! empty($p['consumo_confirmado'])) {
                $confirmado = true;
                $origem = isset($p['consumo_origem']) ? (string) $p['consumo_origem'] : $origem;
            }
        }
        // Só soma o plano quando cada volume fora tem linha (após acerto). Antes disso, Precisa da ordem.
        if ($confirmado && $nPlanos > 0 && $nPlanos === count($volumes)) {
            $previsto = $somaPrev;
        }

        return [
            'metros_previsto' => $previsto,
            'metros_teto' => $teto,
            'metros_efetivo' => $temReal ? $somaReal : $previsto,
            'origem' => $origem,
            'confirmado' => $confirmado,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function consumoBobinaToOut(Empresa $empresa, OrdemProducao $op, OrdemProducaoMaterial $m): ?array
    {
        if (! $m->produto || ! $this->coleta->produtoPermitePartida($m->produto)) {
            return null;
        }
        if (bccomp((string) $m->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return null;
        }
        $necessidade = PadraoDecimal::roundHalfUp((string) $m->qtde_planejada, PadraoDecimal::SCALE_QTY);
        if (bccomp($necessidade, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            $necessidade = PadraoDecimal::roundHalfUp((string) $m->qtde_requisitada, PadraoDecimal::SCALE_QTY);
        }
        $volumes = $this->volumesSaidaAindaFora($empresa, $op, $m);
        if ($volumes === []) {
            $planos = is_array($m->partida_prevista) ? $m->partida_prevista : [];
            $confirmado = false;
            $origem = null;
            foreach ($planos as $p) {
                if (! empty($p['consumo_confirmado'])) {
                    $confirmado = true;
                    $origem = isset($p['consumo_origem']) ? (string) $p['consumo_origem'] : $origem;
                }
            }

            return [
                'aplica' => true,
                'metros_previsto' => null,
                'metros_teto' => null,
                'metros_efetivo' => null,
                'origem' => $origem,
                'confirmado' => $confirmado,
                'pode_acertar' => false,
            ];
        }
        $resumo = $this->resumoConsumoBobina($empresa, $op, $m, $volumes, $necessidade);
        if ($resumo === null) {
            return null;
        }
        $pode = true;
        if (bccomp((string) ($m->qtde_avaria ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
            $pode = false;
        }
        foreach (is_array($m->partida_prevista) ? $m->partida_prevista : [] as $p) {
            if (in_array((string) ($p['status'] ?? ''), ['devolvido', 'usou_tudo'], true)) {
                $pode = false;
            }
        }

        return [
            'aplica' => true,
            'metros_previsto' => $resumo['metros_previsto'],
            'metros_teto' => $resumo['metros_teto'],
            'metros_efetivo' => $resumo['metros_efetivo'],
            'origem' => $resumo['origem'],
            'confirmado' => $resumo['confirmado'],
            'pode_acertar' => $pode,
        ];
    }

    /**
     * Recalcula planos com o metro confirmado. Sem MOV.
     *
     * @param  list<array{lote_id: int, qtde: string}>  $volumes
     * @return list<array<string, mixed>>
     */
    private function planosConsumoConfirmado(
        Empresa $empresa,
        OrdemProducao $op,
        Produto $produto,
        array $volumes,
        string $necessidadeM2,
        string $metrosAlvo,
        string $origem,
        string $motivo,
    ): array {
        $op->loadMissing('pedidoItem:id,especificacao');
        $larguraPapel = self::larguraMmEspecificacao($op->pedidoItem?->especificacao);
        $metrosNeed = $larguraPapel
            ? $this->metrosNecessidadePartida($op, $produto, $larguraPapel, $necessidadeM2)
            : null;
        if ($larguraPapel === null || $larguraPapel === '' || $metrosNeed === null) {
            throw ValidationException::withMessages([
                'material_id' => ['Não foi possível ler a metragem da bobina nesta ordem.'],
            ]);
        }

        $previstos = [];
        foreach ($this->planosPartidaDosVolumes($empresa, $op, $produto, $volumes, $necessidadeM2) as $planoPrev) {
            $previstos[(int) ($planoPrev['lote_pai_id'] ?? 0)] = $planoPrev;
        }

        $restante = PadraoDecimal::roundHalfUp($metrosAlvo, PadraoDecimal::SCALE_DIM);
        $out = [];
        foreach ($volumes as $row) {
            $loteId = (int) $row['lote_id'];
            $lote = EstoqueLote::query()
                ->where('empresa_id', $empresa->id)
                ->where('produto_id', $produto->id)
                ->where('id', $loteId)
                ->first();
            if (! $lote) {
                continue;
            }
            $cP = $lote->comprimento_m;
            if ($cP === null || $cP === '' || bccomp((string) $cP, '0', 4) <= 0) {
                $cP = $this->comprimentoReconstituidoDoVolume($lote, $produto, $row['qtde']);
            }
            if ($cP === null) {
                continue;
            }
            $cP = PadraoDecimal::roundHalfUp((string) $cP, PadraoDecimal::SCALE_DIM);
            if (bccomp($restante, '0', PadraoDecimal::SCALE_DIM) <= 0) {
                $cU = '0.00';
            } else {
                $cU = bccomp($cP, $restante, PadraoDecimal::SCALE_DIM) <= 0 ? $cP : $restante;
                $restante = PadraoDecimal::roundHalfUp(
                    bcsub($restante, $cU, PadraoDecimal::SCALE_DIM + 4),
                    PadraoDecimal::SCALE_DIM
                );
            }

            $planoGeo = null;
            if (PartidaBobina::ehMaisLarga($lote->largura_mm, $larguraPapel)) {
                $planoGeo = PartidaBobina::planejar(
                    $lote->largura_mm,
                    $cP,
                    $larguraPapel,
                    $metrosNeed,
                    $loteId,
                    $cU,
                );
            } elseif (PartidaBobina::cabeNaLargura($lote->largura_mm, $larguraPapel, PartidaBobina::MODO_EXATO)) {
                $planoGeo = PartidaBobina::planejarSobraComprimento(
                    $lote->largura_mm,
                    $cP,
                    $larguraPapel,
                    $metrosNeed,
                    $loteId,
                    $cU,
                );
            }

            $previstoCu = isset($previstos[$loteId]['C_u_previsto'])
                ? (string) $previstos[$loteId]['C_u_previsto']
                : $cU;

            if (is_array($planoGeo) && ($planoGeo['aplica'] ?? false) === true) {
                $persist = PartidaBobina::paraPersistencia($planoGeo);
                $persist['C_u_previsto'] = $previstoCu;
                $persist['C_u_real'] = (string) $planoGeo['C_u'];
                $persist['consumo_confirmado'] = true;
                $persist['consumo_origem'] = $origem;
                if ($motivo !== '') {
                    $persist['consumo_motivo'] = $motivo;
                }
                $out[] = $persist;

                continue;
            }

            $areaCons = '0.0000';
            if (bccomp($cU, '0', PadraoDecimal::SCALE_DIM) > 0) {
                $geoCons = VolumeGeometria::fechar($larguraPapel, $cU, null, 'M2');
                if ($geoCons['status'] === VolumeGeometria::STATUS_FECHADO && $geoCons['qtde'] !== null) {
                    $areaCons = PadraoDecimal::roundHalfUp((string) $geoCons['qtde'], PadraoDecimal::SCALE_QTY);
                }
            }
            $geoPai = VolumeGeometria::fechar((string) $lote->largura_mm, $cP, null, 'M2');
            $areaPai = ($geoPai['status'] === VolumeGeometria::STATUS_FECHADO && $geoPai['qtde'] !== null)
                ? PadraoDecimal::roundHalfUp((string) $geoPai['qtde'], PadraoDecimal::SCALE_QTY)
                : $row['qtde'];
            $consumido = [
                'tipo' => PartidaBobina::ehMaisLarga($lote->largura_mm, $larguraPapel)
                    ? PartidaBobina::TIPO_PARTIDA
                    : PartidaBobina::TIPO_SOBRA_COMPRIMENTO,
                'lote_pai_id' => $loteId,
                'L_p' => PadraoDecimal::roundHalfUp((string) $lote->largura_mm, PadraoDecimal::SCALE_DIM),
                'C_p' => $cP,
                'L_n' => $larguraPapel,
                'C_n' => $metrosNeed,
                'C_u_previsto' => $previstoCu,
                'C_u_real' => $cU,
                'area_pai' => $areaPai,
                'area_consumida' => $areaCons,
                'refile' => null,
                'sobra' => null,
                'status' => 'consumido',
                'consumo_confirmado' => true,
                'consumo_origem' => $origem,
            ];
            if ($motivo !== '') {
                $consumido['consumo_motivo'] = $motivo;
            }
            $out[] = $consumido;
        }

        if (bccomp($restante, '0.05', PadraoDecimal::SCALE_DIM) > 0) {
            throw ValidationException::withMessages([
                'metros' => ['Os metros reais não cabem nas bobinas que saíram.'],
            ]);
        }

        return $out;
    }

    /**
     * OPs que saíram sem plano «Passa»: reconstitui partida_prevista a partir da SAIDA.
     * Só grava se ainda não houver plano pendente coerente (não reabre o que já foi devolvido).
     */
    private function garantirPartidaPrevistaHidratada(
        Empresa $empresa,
        OrdemProducao $op,
        OrdemProducaoMaterial $mat,
    ): void {
        if (! $mat->produto || ! $this->coleta->produtoPermitePartida($mat->produto)) {
            return;
        }
        if (bccomp((string) $mat->qtde_requisitada, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return;
        }
        $this->corrigirPlanejadaSeMetragemVazada($mat, $op);
        $atuais = is_array($mat->partida_prevista) ? $mat->partida_prevista : [];
        foreach ($atuais as $planoConf) {
            if (! empty($planoConf['consumo_confirmado'])
                || ($planoConf['status'] ?? '') === 'consumido') {
                return;
            }
        }
        $pendentes = array_values(array_filter(
            $atuais,
            static fn (array $p): bool => ($p['status'] ?? '') === 'pendente'
        ));
        // Só «Passa» (saiu mais que a necessidade) — sem engolir OP coberta exacta.
        $req = PadraoDecimal::roundHalfUp((string) $mat->qtde_requisitada, PadraoDecimal::SCALE_QTY);
        $plan = PadraoDecimal::roundHalfUp((string) $mat->qtde_planejada, PadraoDecimal::SCALE_QTY);
        if (bccomp($plan, '0', PadraoDecimal::SCALE_QTY) > 0
            && bccomp($req, $plan, PadraoDecimal::SCALE_QTY) <= 0) {
            return;
        }

        $op->loadMissing('pedidoItem:id,especificacao');
        $larguraPapel = self::larguraMmEspecificacao($op->pedidoItem?->especificacao);

        $agg = [];
        $itens = EstoqueMovimentoItem::query()
            ->where('produto_id', $mat->produto_id)
            ->whereHas('movimento', function ($q) use ($empresa, $op) {
                $q->where('empresa_id', $empresa->id)
                    ->where('ordem_producao_id', $op->id)
                    ->where('tipo', EstoqueMovimento::TIPO_SAIDA_PRODUCAO);
            })
            ->get(['lote_id', 'qtde']);
        foreach ($itens as $item) {
            $lid = (int) ($item->lote_id ?? 0);
            if ($lid <= 0) {
                continue;
            }
            $q = PadraoDecimal::roundHalfUp((string) $item->qtde, PadraoDecimal::SCALE_QTY);
            $agg[$lid] = isset($agg[$lid])
                ? PadraoDecimal::roundHalfUp(
                    bcadd($agg[$lid], $q, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                )
                : $q;
        }
        // Pais já materializados em filhos — não recriar plano.
        foreach ($atuais as $plano) {
            if (($plano['status'] ?? '') !== 'devolvido') {
                continue;
            }
            $pai = (int) ($plano['lote_pai_id'] ?? 0);
            if ($pai > 0) {
                unset($agg[$pai]);
            }
        }
        if ($agg === []) {
            return;
        }

        if ($pendentes !== []) {
            // Plano já ajustado por avaria (Sobra→Refile→Produção) — não recriar Passa cheia.
            $comAvariaAplicada = false;
            foreach ($pendentes as $p) {
                if (is_array($p['avaria_aplicada'] ?? null)
                    && bccomp((string) ($p['avaria_aplicada']['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) > 0) {
                    $comAvariaAplicada = true;
                    break;
                }
            }
            if ($comAvariaAplicada || $this->partidaPendenteCoerenteComPassa(
                $op,
                $mat->produto,
                $pendentes,
                $plan,
                $larguraPapel,
                $agg,
            )) {
                return;
            }
            $atuais = array_values(array_filter(
                $atuais,
                static fn (array $p): bool => ($p['status'] ?? '') === 'devolvido'
            ));
        }
        $volumes = [];
        foreach ($agg as $lid => $q) {
            $volumes[] = ['lote_id' => (int) $lid, 'qtde' => $q];
        }
        $necessidade = $plan;
        if (bccomp($necessidade, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            $necessidade = $req;
        }
        $planos = $this->planosPartidaDosVolumes(
            $empresa,
            $op,
            $mat->produto,
            $volumes,
            $necessidade,
        );
        if ($planos === []) {
            return;
        }
        // Preserva histórico devolvido + acrescenta pendentes novos.
        $mat->partida_prevista = array_values(array_merge(
            array_values(array_filter(
                $atuais,
                static fn (array $p): bool => ($p['status'] ?? '') === 'devolvido'
            )),
            $planos,
        ));
        $mat->save();
    }

    /**
     * @param  list<array<string, mixed>>  $atuais
     * @param  array<int, array<string, mixed>>  $atualizadosPorPai
     * @return list<array<string, mixed>>|null
     */
    private function mesclarPartidaPrevistaAposDevolver(array $atuais, array $atualizadosPorPai): ?array
    {
        if ($atuais === [] && $atualizadosPorPai === []) {
            return null;
        }
        $out = [];
        foreach ($atuais as $plano) {
            $pai = (int) ($plano['lote_pai_id'] ?? 0);
            if ($pai > 0 && isset($atualizadosPorPai[$pai]) && ($atualizadosPorPai[$pai]['status'] ?? '') === 'devolvido') {
                $out[] = $atualizadosPorPai[$pai];
            } else {
                $out[] = $plano;
            }
        }

        return $out === [] ? null : array_values($out);
    }

    /**
     * Após zerar o que está fora: remove só pendente órfão; preserva devolvido/usou_tudo
     * (volumes_gerados = fonte do CTA Imprimir etiquetas).
     *
     * @param  list<array<string, mixed>>|null  $planos
     * @return list<array<string, mixed>>|null
     */
    private function partidaPreservarHistorico(?array $planos): ?array
    {
        if (! is_array($planos) || $planos === []) {
            return null;
        }
        $hist = array_values(array_filter(
            $planos,
            static function (array $p): bool {
                $st = (string) ($p['status'] ?? '');

                return in_array($st, ['devolvido', 'usou_tudo', 'consumido'], true);
            }
        ));

        return $hist === [] ? null : $hist;
    }

    /**
     * Partida/Passa: cada filho (refile/sobra) com qtde > 0 exige local no payload.
     *
     * @param  array<int, array<string, mixed>>  $planosPendentes
     * @param  array<string, int>  $locaisPorChave
     * @param  list<array{lote_id: int, qtde: string}>  $alocacoes
     */
    private function assertLocaisPartidaCompletos(
        array $planosPendentes,
        array $locaisPorChave,
        array $alocacoes,
    ): void {
        $paisADevolver = [];
        foreach ($alocacoes as $aloc) {
            $lid = (int) ($aloc['lote_id'] ?? 0);
            if ($lid > 0 && isset($planosPendentes[$lid])) {
                $paisADevolver[$lid] = true;
            }
        }
        if ($paisADevolver === []) {
            return;
        }
        $faltando = [];
        foreach (array_keys($paisADevolver) as $paiId) {
            $plano = $planosPendentes[$paiId];
            foreach (['refile', 'sobra'] as $tipo) {
                $geo = is_array($plano[$tipo] ?? null) ? $plano[$tipo] : null;
                if ($geo === null) {
                    continue;
                }
                if (bccomp((string) ($geo['qtde'] ?? '0'), '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    continue;
                }
                $chave = $paiId.'-'.$tipo;
                if (($locaisPorChave[$chave] ?? 0) <= 0) {
                    $faltando[] = $tipo === 'refile' ? 'refile' : 'sobra (Passa)';
                }
            }
        }
        if ($faltando !== []) {
            throw ValidationException::withMessages([
                'locais' => [
                    'Informe o local de cada bobina que volta ('.implode(', ', array_unique($faltando)).').',
                ],
            ]);
        }
    }

    /**
     * Sobra volta ao lote da saída (primeiro FEFO). SKU sem lote → null.
     *
     * @return array<string, mixed>|null
     */
    private function loteRefDaSaida(OrdemProducaoMaterial $mat): ?array
    {
        if (! $mat->produto?->controla_lote) {
            return null;
        }

        $mat->loadMissing('saidaMovimento.itens.lote');
        $linha = $mat->saidaMovimento?->itens?->first(fn ($item) => $item->lote_id);
        $lote = $linha?->lote;
        if (! $lote) {
            return null;
        }

        return [
            'lote_id' => $lote->id,
            'codigo' => $lote->codigo,
            'data_entrada' => optional($lote->data_entrada)?->format('Y-m-d'),
            'data_validade' => optional($lote->data_validade)?->format('Y-m-d'),
            'data_fabricacao' => optional($lote->data_fabricacao)?->format('Y-m-d'),
            'origem_tipo' => \App\Models\EstoqueLote::ORIGEM_PRODUCAO,
        ];
    }

    /**
     * Sem MOV e sem quantidade já requisitada — único caso seguro para devolver.
     */
    private function podeDevolverAoPedido(OrdemProducao $op): bool
    {
        if (! in_array($op->status, OrdemProducao::STATUSES_ABERTOS, true)) {
            return false;
        }

        return ! $this->temMovimentoEstoque($op);
    }

    private function temMovimentoEstoque(OrdemProducao $op): bool
    {
        if ($op->pa_movimento_id) {
            return true;
        }

        $temRequisicao = OrdemProducaoMaterial::query()
            ->where('ordem_producao_id', $op->id)
            ->where(function ($q) {
                $q->whereNotNull('saida_movimento_id')
                    ->orWhere('qtde_requisitada', '>', 0);
            })
            ->exists();
        if ($temRequisicao) {
            return true;
        }

        return EstoqueMovimento::query()
            ->where('ordem_producao_id', $op->id)
            ->exists();
    }

    /** Largura nominal do SKU — só para metro linear na tela. */
    public static function larguraMmAtributo(mixed $atributos): ?string
    {
        if (! is_array($atributos)) {
            return null;
        }
        $raw = $atributos['largura_mm'] ?? $atributos['larguraMm'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return (string) $raw;
    }

    /**
     * Grupo ORC / hora-máquina do PED (ficha de chão), não patrimônio físico.
     */
    public static function maquinaEspecificacao(mixed $spec): ?string
    {
        if (is_string($spec)) {
            $spec = json_decode($spec, true);
        }
        if (! is_array($spec)) {
            return null;
        }
        $raw = $spec['maquina'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $s = trim((string) $raw);

        return ($s !== '' && $s !== '—') ? $s : null;
    }

    /**
     * Soma m² (qtde_volume) dos volumes manuseáveis na largura da coleta.
     *
     * @param  array<string, mixed>  $retirada
     */
    private function somaQtdeVolumesRetirada(array $retirada): string
    {
        $soma = '0';
        foreach ([...($retirada['volumes'] ?? []), ...($retirada['candidatos'] ?? [])] as $vol) {
            if (! is_array($vol)) {
                continue;
            }
            $q = (string) ($vol['qtde_volume'] ?? $vol['qtde_retirar'] ?? '0');
            if (bccomp($q, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                continue;
            }
            $soma = bcadd($soma, $q, PadraoDecimal::SCALE_QTY + 4);
        }

        return PadraoDecimal::roundHalfUp($soma, PadraoDecimal::SCALE_QTY);
    }

    /**
     * Largura do papel na OP (mm) = largura_cm × colunas × 10.
     * É a largura da bobina que a ordem pede (ficha: largura × colunas), não a pista da etiqueta sozinha.
     * Sem colunas no snapshot → 1 coluna.
     *
     * Sem float: mesma escala dimensional do volume (`PadraoDecimal::SCALE_DIM`).
     * 8,3 cm × 3 = 249,00 mm (spec comercial). Dízima 8,3333…×3 → 250,00 mm após half-up.
     */
    public static function larguraMmEspecificacao(mixed $spec): ?string
    {
        if (is_string($spec)) {
            $spec = json_decode($spec, true);
        }
        if (! is_array($spec)) {
            return null;
        }
        $cmRaw = $spec['largura_cm'] ?? $spec['larguraCm'] ?? null;
        if ($cmRaw === null || $cmRaw === '') {
            return null;
        }
        $colunas = (int) ($spec['colunas'] ?? 1);
        if ($colunas < 1) {
            $colunas = 1;
        }

        // JSON pode trazer número; PadraoDecimal::parse rejeita float — canônico em string.
        if (is_float($cmRaw) || is_int($cmRaw)) {
            $cmRaw = rtrim(rtrim(sprintf('%.10F', (float) $cmRaw), '0'), '.');
        }
        $cm = PadraoDecimal::parse(str_replace(',', '.', trim((string) $cmRaw)));
        if ($cm === null || bccomp($cm, '0', PadraoDecimal::SCALE_DIM + 6) <= 0) {
            return null;
        }

        $mm = bcmul(
            bcmul($cm, '10', PadraoDecimal::SCALE_DIM + 6),
            (string) $colunas,
            PadraoDecimal::SCALE_DIM + 6
        );
        $mm = PadraoDecimal::roundHalfUp($mm, PadraoDecimal::SCALE_DIM);
        if (bccomp($mm, '0', PadraoDecimal::SCALE_DIM) <= 0) {
            return null;
        }

        return $mm;
    }

    /**
     * UN, PC e CX saem inteiros. Papel em m² e bobina continuam com casa decimal.
     */
    private function assertQuantidadeInteira(Produto $produto, string $qtde): void
    {
        if (! UnidadesMedida::contada($produto->unidade_interna)) {
            return;
        }
        if (! $this->quantidadeTemFracao($qtde)) {
            return;
        }

        throw ValidationException::withMessages([
            'qtde' => ['A quantidade tem de ser inteira.'],
        ]);
    }

    private function quantidadeTemFracao(string $qtde): bool
    {
        $trunc = bcadd($qtde, '0', 0);

        return bccomp($qtde, $trunc, PadraoDecimal::SCALE_QTY) !== 0;
    }
}
