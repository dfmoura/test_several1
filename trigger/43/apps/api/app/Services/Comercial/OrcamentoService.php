<?php

namespace App\Services\Comercial;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\MatrizCobrada;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Services\Audit\AuditLogger;
use App\Services\Calendario\DiasUteisService;
use App\Services\Codigo\CodigoGenerator;
use App\Services\Comercial\Orcamento\OrcamentoCatalogo;
use App\Services\Comercial\Orcamento\OrcamentoFreteEstimadoService;
use App\Services\Comercial\Orcamento\OrcamentoInsumoEstoque;
use App\Services\Comercial\Orcamento\OrcamentoMotor;
use App\Services\Comercial\Orcamento\OrcamentoRevendaPrecificador;
use App\Services\Comercial\Orcamento\OrcamentoServicoPrecificador;
use App\Services\Financeiro\AdiantamentoService;
use App\Support\CaixaMedida;
use App\Support\CaixaRoloLeitura;
use App\Support\CatalogoServicoSaida;
use App\Support\ContornoSvgSanitizer;
use App\Support\FacaPosicao;
use App\Support\SaidaEtiqueta;
use App\Support\FacasComposicao;
use App\Support\ListPeriodo;
use App\Support\ModelosComposicao;
use App\Support\OrcamentoItens;
use App\Support\OrcamentoLinhagem;
use App\Support\PadraoDecimal;
use App\Support\OrcamentoValidationRules;
use App\Support\TipoOperacaoSaida;
use App\Support\UrlArtePublica;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrcamentoService
{
    public function __construct(
        private readonly OrcamentoMotor $motor,
        private readonly OrcamentoServicoPrecificador $servicoPrecificador,
        private readonly OrcamentoRevendaPrecificador $revendaPrecificador,
        private readonly CodigoGenerator $codigoGenerator,
        private readonly AuditLogger $audit,
        private readonly OrcamentoFreteEstimadoService $freteEstimado,
        private readonly VendedorResolver $vendedores,
        private readonly ContornoSvgSanitizer $contornoSvgSanitizer,
        private readonly DiasUteisService $diasUteis,
        private readonly OrcamentoContatoFicha $contatoFicha,
        private readonly OrcamentoInsumoEstoque $insumos,
    ) {}

    /** @return array<string, mixed> */
    public function catalogMeta(): array
    {
        $meta = OrcamentoCatalogo::load()->metaForUi();
        $meta['tipos_operacao'] = TipoOperacaoSaida::metaForUi();
        $meta['tipos_servico'] = CatalogoServicoSaida::metaForUi();

        return $meta;
    }

    /**
     * Preview — sem persistência.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function calcularPreview(Empresa $empresa, array $data, ?Orcamento $existente = null): array
    {
        $data = $this->ensurePayloadFacas($data, $existente);
        $parceiro = $this->resolveParceiro($empresa, (int) $data['parceiro_id']);
        $transportador = $this->resolveTransportadorOpcional($empresa, $data);
        $doc = $this->precificarDocumento(
            $empresa,
            $parceiro,
            $data,
            null,
            $transportador,
            $existente ? $this->idsInsumoGravados($existente) : [],
            $existente ? $this->idsRevendaGravados($existente) : [],
        );

        $out = $doc['flat_result'];

        return OrcamentoItens::anexarTotaisDocumento($out, $doc['jobs']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function list(Empresa $empresa, array $filters = []): array
    {
        $q = Orcamento::query()
            ->with([
                'parceiro:id,codigo,razao_social,nome_fantasia,is_prospect,whatsapp,email,telefone,contato_nome,contato_funcao',
                'parceiro.contatos',
                'vendedor:id,codigo,razao_social,nome_fantasia,comissao_percentual,papel_vendedor',
                'origem:id,codigo',
                'itens:id,orcamento_id,ordem,input_snapshot',
                'linkAprovacao',
                ...Orcamento::userStampWith(),
            ])
            ->where('empresa_id', $empresa->id)
            ->orderByDesc('id');

        if (($filters['status'] ?? null) === Orcamento::STATUS_CANCELADO) {
            // Exclusão lógica grava CANCELADO e tira o ORC do livro operacional.
            // A aba Cancelado é o histórico; Todos segue sem estes registros.
            $q->withTrashed();
        }

        if (! empty($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (! empty($filters['parceiro_id'])) {
            $q->where('parceiro_id', (int) $filters['parceiro_id']);
        }
        if (! empty($filters['vendedor_parceiro_id'])) {
            $q->where('vendedor_parceiro_id', (int) $filters['vendedor_parceiro_id']);
        }
        if (! empty($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $q->where(function ($inner) use ($term) {
                $inner->where('codigo', 'like', $term)
                    ->orWhere('cliente_nome', 'like', $term)
                    ->orWhereHas('parceiro', fn ($p) => $p->where('contato_nome', 'like', $term))
                    ->orWhereHas('parceiro.contatos', fn ($c) => $c->where('nome', 'like', $term))
                    ->orWhereHas('linkAprovacao', fn ($l) => $l->where('destino_nome', 'like', $term));
            });
        }

        ListPeriodo::apply(
            $q,
            'created_at',
            isset($filters['de']) ? (string) $filters['de'] : null,
            isset($filters['ate']) ? (string) $filters['ate'] : null,
        );

        return $q->get()->map(fn (Orcamento $o) => $this->toOut($o, comContato: true))->all();
    }

    /** @return array<string, mixed> */
    public function show(Orcamento $orcamento): array
    {
        $orcamento->loadMissing([
            'parceiro:id,codigo,razao_social,nome_fantasia,is_prospect',
            'vendedor:id,codigo,razao_social,nome_fantasia,comissao_percentual,papel_vendedor',
            'origem:id,codigo',
            'linkAprovacao',
            'pedido:id,codigo,status,orcamento_id,motivo_cancelamento,cancelado_em',
            'itens',
            ...Orcamento::userStampWith(),
        ]);

        return $this->toOut($orcamento, comItens: true, comContato: true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(Empresa $empresa, array $data): array
    {
        $data = $this->ensurePayloadFacas($data);
        $parceiro = $this->resolveParceiro($empresa, (int) $data['parceiro_id']);
        $vendedor = $this->vendedores->resolve($empresa, $data['vendedor_parceiro_id'] ?? null);
        $transportador = $this->resolveTransportadorOpcional($empresa, $data);
        $doc = $this->precificarDocumento($empresa, $parceiro, $data, $vendedor, $transportador);
        $input = $doc['flat_input'];
        $result = $doc['flat_result'];

        $orcamento = DB::transaction(function () use ($empresa, $parceiro, $vendedor, $data, $input, $result, $doc) {
            $ano = (int) now()->year;
            $prefix = 'ORC-'.$ano;
            $codigo = $this->codigoGenerator->nextCode($empresa->id, $prefix, 5);
            // nextCode → ORC-2026-00001; extrai número
            $parts = explode('-', $codigo);
            $numero = (int) end($parts);

            $snapshotInput = $input;

            $orc = Orcamento::query()->create([
                'empresa_id' => $empresa->id,
                'ano' => $ano,
                'numero' => $numero,
                'codigo' => $codigo,
                'versao' => 1,
                'linhagem' => Orcamento::LINHAGEM_NOVO,
                'origem_orcamento_id' => null,
                'parceiro_id' => $parceiro->id,
                'vendedor_parceiro_id' => $vendedor?->id,
                'cliente_nome' => $parceiro->razao_social,
                'status' => Orcamento::STATUS_CALCULADO,
                'input_snapshot' => $snapshotInput,
                'result_snapshot' => $result,
                'chave_matriz' => $result['chave_matriz'],
                'cobra_matriz' => $result['cobra_matriz'],
                'valor_matriz' => $result['valor_matriz'],
                'valor_primeira_faixa' => $this->extractValorPrimeiraFaixa($result),
                'prazo_entrega_dias' => (int) ($data['prazo_entrega_dias'] ?? 12),
                'validade_dias' => (int) ($data['validade_dias'] ?? 7),
                'tolerancia_qtd_pct' => (string) ($data['tolerancia_qtd_pct'] ?? 20),
                'observacao' => $data['observacao'] ?? null,
            ]);

            OrcamentoItens::syncJobs($orc, $doc['jobs']);

            $this->audit->log('CRIAR', 'Orcamento', $orc->id, null, [
                'codigo' => $orc->codigo,
                'status' => $orc->status,
                'parceiro_id' => $orc->parceiro_id,
            ]);

            return $orc;
        });

        return $this->show($orcamento);
    }

    /**
     * Novo ORC em preparação com as características comerciais do aprovado.
     * O original (aceite, link, financeiro, pedido) permanece.
     *
     * @return array<string, mixed>
     */
    public function duplicar(Empresa $empresa, Orcamento $origem): array
    {
        if ((int) $origem->empresa_id !== (int) $empresa->id) {
            abort(404);
        }

        if ($origem->status !== Orcamento::STATUS_APROVADO || $origem->deleted_at !== null) {
            throw ValidationException::withMessages([
                'status' => [
                    'Só orçamento aprovado pode ser duplicado. O aprovado permanece; o novo nasce em preparação.',
                ],
            ]);
        }

        $origem->loadMissing('itens');
        $payload = $this->payloadComercialParaDuplicar($origem);
        // Mesmo contrato do create — stub/ensaio incompleto vira 422 claro, não 500.
        try {
            $payload = OrcamentoValidationRules::validateCalculo($payload);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(array_merge([
                'orcamento' => [
                    'Este orçamento aprovado não tem características comerciais completas para copiar. O aprovado permanece intacto.',
                ],
            ], $e->errors()));
        }
        $criado = $this->create($empresa, $payload);

        $novo = Orcamento::query()->findOrFail((int) $criado['id']);
        $novo->fill([
            'linhagem' => Orcamento::LINHAGEM_REPETICAO,
            'origem_orcamento_id' => $origem->id,
        ]);
        $novo->save();

        $this->audit->log('DUPLICAR', 'Orcamento', $origem->id, null, [
            'origem_id' => $origem->id,
            'origem_codigo' => $origem->codigo,
            'novo_id' => $novo->id,
            'novo_codigo' => $novo->codigo,
            'linhagem' => $novo->linhagem,
        ]);
        $this->audit->log('DUPLICAR', 'Orcamento', (int) $novo->id, [
            'origem_id' => $origem->id,
            'origem_codigo' => $origem->codigo,
        ], [
            'codigo' => $novo->codigo,
            'status' => $novo->status,
            'linhagem' => $novo->linhagem,
        ]);

        $out = $this->show($novo->fresh(['parceiro', 'vendedor', 'origem', 'itens']));
        $out['copiado_de'] = [
            'id' => $origem->id,
            'codigo' => $origem->codigo,
        ];

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(Orcamento $orcamento, array $data): array
    {
        $this->assertEditavel($orcamento);

        $data = $this->ensurePayloadFacas($data, $orcamento);
        $empresa = Empresa::query()->findOrFail($orcamento->empresa_id);
        $parceiro = $this->resolveParceiro($empresa, (int) $data['parceiro_id']);
        $vendedor = $this->vendedores->resolve($empresa, $data['vendedor_parceiro_id'] ?? null);
        $transportador = $this->resolveTransportadorOpcional($empresa, $data);
        $doc = $this->precificarDocumento(
            $empresa,
            $parceiro,
            $data,
            $vendedor,
            $transportador,
            $this->idsInsumoGravados($orcamento),
            $this->idsRevendaGravados($orcamento),
        );
        $orcamento->loadMissing('itens');
        $doc['jobs'] = $this->preservarDecisoesModelos($orcamento, $doc['jobs']);
        $doc['flat_input'] = $doc['jobs'][0]['input'];
        $input = $doc['flat_input'];
        $result = $doc['flat_result'];

        $before = [
            'versao' => $orcamento->versao,
            'status' => $orcamento->status,
            'parceiro_id' => $orcamento->parceiro_id,
        ];

        DB::transaction(function () use ($orcamento, $parceiro, $vendedor, $data, $input, $result, $before, $doc) {
            // Recálculo após recusa: volta a preparação e invalida link antigo.
            if ($orcamento->status === Orcamento::STATUS_REPROVADO) {
                $link = $orcamento->linkAprovacao()->lockForUpdate()->first();
                if ($link) {
                    $link->fill(['ativo' => false]);
                    $link->save();
                }
            }

            $snapshotInput = $input;

            $orcamento->fill([
                'versao' => $orcamento->versao + 1,
                'parceiro_id' => $parceiro->id,
                'vendedor_parceiro_id' => $vendedor?->id,
                'cliente_nome' => $parceiro->razao_social,
                'status' => Orcamento::STATUS_CALCULADO,
                'input_snapshot' => $snapshotInput,
                'result_snapshot' => $result,
                'chave_matriz' => $result['chave_matriz'],
                'cobra_matriz' => $result['cobra_matriz'],
                'valor_matriz' => $result['valor_matriz'],
                'valor_primeira_faixa' => $this->extractValorPrimeiraFaixa($result),
                'prazo_entrega_dias' => (int) ($data['prazo_entrega_dias'] ?? $orcamento->prazo_entrega_dias),
                'validade_dias' => (int) ($data['validade_dias'] ?? $orcamento->validade_dias),
                'tolerancia_qtd_pct' => (string) ($data['tolerancia_qtd_pct'] ?? $orcamento->tolerancia_qtd_pct),
                'observacao' => array_key_exists('observacao', $data)
                    ? $data['observacao']
                    : $orcamento->observacao,
                'decidido_em' => null,
                'canal_aprovacao' => null,
                'aceite_nome_cliente' => null,
                'aceite_faixa_index' => null,
                'aceite_ip' => null,
                'aceite_user_agent' => null,
                'motivo_decisao' => null,
                'visualizado_em' => null,
            ]);
            $orcamento->save();

            OrcamentoItens::syncJobs($orcamento, $doc['jobs']);

            $this->reavaliarLinhagemAposEdicao($orcamento);

            $this->audit->log('ATUALIZAR', 'Orcamento', $orcamento->id, $before, [
                'versao' => $orcamento->versao,
                'status' => $orcamento->status,
                'parceiro_id' => $orcamento->parceiro_id,
                'linhagem' => $orcamento->linhagem,
            ]);
        });

        return $this->show($orcamento->fresh(['parceiro', 'vendedor', 'origem']));
    }

    public function destroy(Orcamento $orcamento): void
    {
        $this->assertEditavel($orcamento);

        DB::transaction(function () use ($orcamento) {
            $before = ['status' => $orcamento->status, 'codigo' => $orcamento->codigo];
            $orcamento->status = Orcamento::STATUS_CANCELADO;
            $orcamento->save();
            $orcamento->delete(); // soft delete

            $this->audit->log('EXCLUIR', 'Orcamento', $orcamento->id, $before, [
                'status' => Orcamento::STATUS_CANCELADO,
                'deleted' => true,
            ]);
        });
    }

    /**
     * A decisão do cliente permanece na linha se nome, figura e cores não mudaram.
     *
     * @param  list<array{rotulo: string|null, input: array<string, mixed>, result: array<string, mixed>}>  $jobs
     * @return list<array{rotulo: string|null, input: array<string, mixed>, result: array<string, mixed>}>
     */
    private function preservarDecisoesModelos(Orcamento $orcamento, array $jobs): array
    {
        $itens = $orcamento->itens->keyBy(fn ($item) => (int) $item->ordem);

        foreach ($jobs as $i => $job) {
            $ordem = $i + 1;
            $prev = $itens->get($ordem);
            $anterior = is_array($prev?->input_snapshot) ? $prev->input_snapshot : [];
            if ($anterior === [] && $ordem === 1 && is_array($orcamento->input_snapshot)) {
                $anterior = $orcamento->input_snapshot;
            }
            $jobs[$i]['input'] = ModelosComposicao::preservarDecisoes($job['input'], $anterior);
        }

        return $jobs;
    }

    private function assertEditavel(Orcamento $orcamento): void
    {
        if (! $orcamento->isEditavel()) {
            throw ValidationException::withMessages([
                'status' => [
                    'Orçamento não editável neste status (enviado/aprovado/cancelado). '
                    .'Se foi rejeitado, edite e reenvie; caso contrário gere um novo ORC.',
                ],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ensurePayloadFacas(array $data, ?Orcamento $existente = null): array
    {
        $existente?->loadMissing('itens');

        if (isset($data['itens']) && is_array($data['itens'])) {
            $out = [];
            foreach (array_values($data['itens']) as $i => $row) {
                if (! is_array($row)) {
                    $out[] = $row;
                    continue;
                }
                $row = FacasComposicao::ensureInPayload($row);
                FacasComposicao::assertTetoEscrita($row, $this->tetoFacasJob($existente, $i));
                $out[] = $row;
            }
            $data['itens'] = $out;

            return $data;
        }

        $data = FacasComposicao::ensureInPayload($data);
        FacasComposicao::assertTetoEscrita($data, $this->tetoFacasJob($existente, 0));

        return $data;
    }

    private function tetoFacasJob(?Orcamento $existente, int $index): int
    {
        if ($existente === null) {
            return FacasComposicao::MAX_FACAS_ETIQUETA;
        }

        $itens = $existente->itens->sortBy('ordem')->values();
        $item = $itens->get($index);
        $snap = is_array($item?->input_snapshot)
            ? $item->input_snapshot
            : (is_array($existente->input_snapshot) ? $existente->input_snapshot : []);
        $facas = is_array($snap['facas'] ?? null) ? $snap['facas'] : [];

        return FacasComposicao::tetoEscrita(count($facas));
    }

    /**
     * Precifica 1..N jobs; flat snapshots = posição 1 (PED compat fase 2).
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *   header: array<string, mixed>,
     *   jobs: list<array{rotulo: string|null, input: array<string, mixed>, result: array<string, mixed>}>,
     *   flat_input: array<string, mixed>,
     *   flat_result: array<string, mixed>,
     *   n_itens: int
     * }
     */
    /**
     * @param  list<int>  $idsInsumoJaGravados
     * @param  list<int>  $idsRevendaJaGravados
     */
    private function precificarDocumento(
        Empresa $empresa,
        Parceiro $parceiro,
        array $data,
        ?Parceiro $vendedor = null,
        ?Parceiro $transportador = null,
        array $idsInsumoJaGravados = [],
        array $idsRevendaJaGravados = [],
    ): array {
        $expanded = OrcamentoItens::expandPayload($data);
        $header = $expanded['header'];
        $jobs = [];

        foreach ($expanded['jobs'] as $jobSpec) {
            $jobData = $jobSpec['data'];
            // Modelos/facas: ensure fica em buildMotorInput / ensurePayloadFacas (evita
            // equal-split com nome "" ser revalidado e 422 em ORCs/testes legados).
            [$input, $bruto] = $this->precificar(
                $empresa,
                $parceiro,
                $jobData,
                $idsInsumoJaGravados,
                $idsRevendaJaGravados,
            );
            $result = $this->enrichResult($bruto, $jobData, $parceiro, $empresa, $transportador);
            $jobs[] = [
                'rotulo' => $jobSpec['rotulo'],
                'input' => $this->persistableInput($input, $jobData, $vendedor, $transportador),
                'result' => $result,
            ];
        }

        return [
            'header' => $header,
            'jobs' => $jobs,
            'flat_input' => $jobs[0]['input'],
            'flat_result' => $jobs[0]['result'],
            'n_itens' => count($jobs),
        ];
    }

    /**
     * Transportadora opcional no ORC (só ENTREGA_TERCEIROS). NF exige na emissão.
     */
    private function resolveTransportadorOpcional(Empresa $empresa, array $data): ?Parceiro
    {
        $modo = $this->freteEstimado->normalizarModo($data['modo_entrega'] ?? null);
        if ($modo !== OrcamentoFreteEstimadoService::MODO_ENTREGA_TERCEIROS) {
            return null;
        }

        $raw = $data['transportador_id'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        $id = (int) $raw;
        if ($id < 1) {
            return null;
        }

        $parceiro = Parceiro::query()
            ->where('empresa_id', $empresa->id)
            ->whereKey($id)
            ->first();

        if ($parceiro === null) {
            throw ValidationException::withMessages([
                'transportador_id' => ['Transportador inválido para a empresa.'],
            ]);
        }

        if (! $parceiro->papel_transportadora) {
            throw ValidationException::withMessages([
                'transportador_id' => ['Parceiro deve ter classificação de transportadora.'],
            ]);
        }

        return $parceiro;
    }

    private function resolveParceiro(Empresa $empresa, int $parceiroId): Parceiro
    {
        $parceiro = Parceiro::query()
            ->where('empresa_id', $empresa->id)
            ->whereKey($parceiroId)
            ->first();

        if ($parceiro === null) {
            throw ValidationException::withMessages([
                'parceiro_id' => ['Parceiro obrigatório e deve pertencer à empresa do contexto.'],
            ]);
        }

        return $parceiro;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $idsInsumoJaGravados
     * @param  list<int>  $idsRevendaJaGravados
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function precificar(
        Empresa $empresa,
        Parceiro $parceiro,
        array $data,
        array $idsInsumoJaGravados = [],
        array $idsRevendaJaGravados = [],
    ): array {
        if (TipoOperacaoSaida::isServico($data['tipo_operacao'] ?? $data['necessidade'] ?? null)) {
            $input = $this->buildServicoInput($data, $parceiro);

            return [$input, $this->servicoPrecificador->calcular($input)];
        }

        if (PedidoItem::isRevenda($data['necessidade'] ?? null)) {
            $input = $this->buildRevendaInput($empresa, $data, $parceiro, $idsRevendaJaGravados);

            return [$input, $this->revendaPrecificador->calcular($input)];
        }

        $input = $this->buildMotorInput($data, $parceiro, $empresa, $idsInsumoJaGravados);

        try {
            return [$input, $this->motor->calcular($input)];
        } catch (\InvalidArgumentException $e) {
            // Catálogo/tarifa ausente — 422 comercial, não 500 genérico (homolog/prod).
            throw ValidationException::withMessages([
                'orcamento' => [$e->getMessage()],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildServicoInput(array $data, Parceiro $parceiro): array
    {
        $tipo = CatalogoServicoSaida::get((string) ($data['tipo_servico'] ?? CatalogoServicoSaida::AVULSO));
        $material = array_key_exists('material_cliente', $data)
            ? (bool) $data['material_cliente']
            : $tipo['material_cliente_padrao'];
        $desc = trim((string) ($data['descricao_servico'] ?? ''));
        if ($desc === '') {
            $desc = $tipo['descricao_padrao'];
        }

        return [
            'cliente' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
            'tipo_operacao' => TipoOperacaoSaida::SERVICO,
            'tipo_servico' => $tipo['codigo'],
            'descricao_servico' => $desc,
            'material_cliente' => $material,
            'unidade' => strtoupper(trim((string) ($data['unidade'] ?? $tipo['unidade_padrao']))) ?: $tipo['unidade_padrao'],
            'horas_maquina' => isset($data['horas_maquina']) ? (float) $data['horas_maquina'] : null,
            'maquina' => $data['maquina'] ?? null,
            'cessao_bem_id' => isset($data['cessao_bem_id']) ? (int) $data['cessao_bem_id'] : null,
            'familia_fiscal' => $tipo['familia_fiscal'],
            'codigo_tributacao_nacional_iss' => $tipo['codigo_tributacao_nacional_iss'],
            'codigo_nbs' => $tipo['codigo_nbs'],
            'necessidade' => 'SERVICO',
            'valor_gordura' => $this->normalizeValorGordura($data['valor_gordura'] ?? 0),
            'valor_reducao' => $this->normalizeValorGordura($data['valor_reducao'] ?? 0),
            'faixas' => array_map(static fn (array $f) => [
                'quantidade' => (float) $f['quantidade'],
                'valor_unitario' => (float) $f['valor_unitario'],
                'comissao_pct' => (float) ($f['comissao_pct'] ?? 0),
            ], $data['faixas']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $idsJaGravados
     * @return array<string, mixed>
     */
    private function buildRevendaInput(Empresa $empresa, array $data, Parceiro $parceiro, array $idsJaGravados = []): array
    {
        $produto = $this->resolverProdutoRevenda($empresa, (int) ($data['produto_id'] ?? 0), $idsJaGravados);
        $desc = trim((string) ($data['descricao_comercial'] ?? ''));
        if ($desc === '') {
            $desc = trim((string) ($produto->descricao_comercial ?: $produto->descricao_fiscal));
        }
        $unidade = strtoupper(trim((string) ($data['unidade'] ?? $produto->unidade_comercial ?: 'UN'))) ?: 'UN';
        $familia = strtoupper(trim((string) ($produto->grupoCatalogo?->codigo ?: $produto->grupo ?: 'REV')));

        return [
            'cliente' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
            'tipo_operacao' => TipoOperacaoSaida::INDUSTRIALIZACAO,
            'necessidade' => PedidoItem::NEC_REVENDA,
            'produto_id' => $produto->id,
            'produto_codigo' => $produto->codigo,
            'produto_descricao' => $desc,
            'familia_fiscal' => $familia !== '' ? $familia : 'REV',
            'unidade' => $unidade,
            'valor_gordura' => $this->normalizeValorGordura($data['valor_gordura'] ?? 0),
            'valor_reducao' => $this->normalizeValorGordura($data['valor_reducao'] ?? 0),
            'faixas' => array_map(static fn (array $f) => [
                'quantidade' => (float) $f['quantidade'],
                'valor_unitario' => (float) $f['valor_unitario'],
                'comissao_pct' => (float) ($f['comissao_pct'] ?? 0),
            ], $data['faixas']),
        ];
    }

    /**
     * @param  list<int>  $idsJaGravados  SKU já neste orçamento: pode permanecer com saldo zerado
     */
    private function resolverProdutoRevenda(Empresa $empresa, int $produtoId, array $idsJaGravados = []): Produto
    {
        if ($produtoId < 1) {
            throw ValidationException::withMessages([
                'produto_id' => ['Selecione o produto de revenda.'],
            ]);
        }

        $produto = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->whereKey($produtoId)
            ->first();

        if ($produto === null) {
            throw ValidationException::withMessages([
                'produto_id' => ['Produto não encontrado na empresa do contexto.'],
            ]);
        }

        if (strtoupper((string) $produto->familia) !== 'REV') {
            throw ValidationException::withMessages([
                'produto_id' => ['Só SKU de família REV entra como item de revenda.'],
            ]);
        }

        if (strtoupper((string) $produto->situacao) !== 'ATIVO') {
            throw ValidationException::withMessages([
                'produto_id' => ['Produto de revenda inativo.'],
            ]);
        }

        $jaGravado = in_array((int) $produto->id, $idsJaGravados, true);
        if (! $jaGravado && ! $this->revendaTemSaldo($empresa, (int) $produto->id)) {
            throw ValidationException::withMessages([
                'produto_id' => ['Este produto de revenda não tem saldo disponível.'],
            ]);
        }

        return $produto;
    }

    /**
     * Caixas EMB da empresa e se a face do rolo cabe no maior lado.
     * Leitura. Não grava faixa nem preço.
     *
     * @return array{largura_mm: ?string, caixas: list<array{codigo: string, descricao: string, medida: string, cabe: bool}>}
     */
    public function caixasParaRolo(Empresa $empresa, string $larguraCm): array
    {
        $produtos = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('situacao', 'ATIVO')
            ->where('familia', 'EMB')
            ->where(function ($q) {
                $q->where('codigo', 'like', 'EMB-CX%')
                    ->orWhere('descricao_fiscal', 'like', '%CAIXA%');
            })
            ->orderBy('codigo')
            ->get(['codigo', 'descricao_fiscal', 'descricao_comercial', 'atributos']);

        $caixas = [];
        foreach ($produtos as $produto) {
            $attrs = is_array($produto->atributos) ? $produto->atributos : null;
            $medida = CaixaMedida::rotulo($attrs);
            $lados = CaixaMedida::fromAtributos($attrs);
            if ($medida === null || $lados === null) {
                continue;
            }
            $comercial = trim((string) ($produto->descricao_comercial ?? ''));
            $caixas[] = [
                'codigo' => (string) $produto->codigo,
                'descricao' => $comercial !== '' ? $comercial : trim((string) $produto->descricao_fiscal),
                'medida' => $medida,
                'lados' => [$lados[CaixaMedida::COMP], $lados[CaixaMedida::LARG], $lados[CaixaMedida::ALT]],
            ];
        }

        return CaixaRoloLeitura::avaliar($larguraCm, $caixas);
    }

    /**
     * Busca curta de SKU REV ativo da EMP com saldo. Sem número, lote ou local.
     * O id já escolhido neste orçamento permanece na lista se o saldo zerar.
     *
     * @return list<array<string, mixed>>
     */
    public function buscarRevenda(Empresa $empresa, ?string $q, ?int $incluirId = null): array
    {
        $termo = trim((string) $q);
        $comSaldo = $this->idsRevendaComSaldo($empresa);
        $incluirId = $incluirId !== null && $incluirId > 0 ? $incluirId : null;
        $query = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('familia', 'REV')
            ->where('situacao', 'ATIVO')
            ->where(function ($builder) use ($comSaldo, $incluirId) {
                if ($comSaldo === []) {
                    $builder->whereRaw('1 = 0');
                } else {
                    $builder->whereIn('id', $comSaldo);
                }
                if ($incluirId !== null) {
                    $builder->orWhere('id', $incluirId);
                }
            })
            ->orderBy('codigo');
        if ($termo !== '') {
            $query->where(function ($builder) use ($termo) {
                $builder->where('codigo', 'like', '%'.$termo.'%')
                    ->orWhere('descricao_fiscal', 'like', '%'.$termo.'%')
                    ->orWhere('descricao_comercial', 'like', '%'.$termo.'%');
            });
        }

        return $query
            ->limit(20)
            ->get(['id', 'codigo', 'descricao_fiscal', 'descricao_comercial', 'unidade_comercial', 'preco_tabela'])
            ->map(static fn (Produto $p) => [
                'id' => $p->id,
                'codigo' => $p->codigo,
                'descricao' => trim((string) ($p->descricao_comercial ?: $p->descricao_fiscal)),
                'unidade' => strtoupper((string) ($p->unidade_comercial ?: 'UN')) ?: 'UN',
                'preco_tabela' => $p->preco_tabela !== null ? (string) $p->preco_tabela : null,
            ])
            ->all();
    }

    /**
     * SKUs com saldo para papel, acabamento, tubete (consulta) ou caixa.
     *
     * @return list<array<string, mixed>>
     */
    public function buscarInsumos(Empresa $empresa, string $slot, ?string $q, ?int $incluirId = null): array
    {
        return $this->insumos->buscar($empresa, $slot, $q, $incluirId);
    }

    /**
     * SKUs de papel/filme já gravados neste orçamento (tubete ORC = polegada).
     *
     * @return list<int>
     */
    private function idsInsumoGravados(Orcamento $orcamento): array
    {
        $orcamento->loadMissing('itens');
        $snaps = [is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : []];
        foreach ($orcamento->itens as $item) {
            $snap = $item->input_snapshot;
            if (is_array($snap)) {
                $snaps[] = $snap;
            }
        }

        $ids = [];
        foreach ($snaps as $snap) {
            foreach (['papel_produto_id', 'acabamento_produto_id', 'tubete_produto_id'] as $chave) {
                $id = (int) ($snap[$chave] ?? 0);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * SKUs de revenda já gravados neste orçamento.
     *
     * @return list<int>
     */
    private function idsRevendaGravados(Orcamento $orcamento): array
    {
        $orcamento->loadMissing('itens');
        $snaps = [is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : []];
        foreach ($orcamento->itens as $item) {
            $snap = $item->input_snapshot;
            if (is_array($snap)) {
                $snaps[] = $snap;
            }
        }

        $ids = [];
        foreach ($snaps as $snap) {
            if (! PedidoItem::isRevenda($snap['necessidade'] ?? null)) {
                continue;
            }
            $id = (int) ($snap['produto_id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function revendaTemSaldo(Empresa $empresa, int $produtoId): bool
    {
        $saldo = EstoqueSaldo::query()
            ->where('empresa_id', $empresa->id)
            ->where('produto_id', $produtoId)
            ->sum('qtde');

        return bccomp(
            PadraoDecimal::roundHalfUp((string) $saldo, PadraoDecimal::SCALE_QTY),
            '0',
            PadraoDecimal::SCALE_QTY,
        ) > 0;
    }

    /**
     * @return list<int>
     */
    private function idsRevendaComSaldo(Empresa $empresa): array
    {
        return EstoqueSaldo::query()
            ->where('empresa_id', $empresa->id)
            ->groupBy('produto_id')
            ->havingRaw('SUM(qtde) > 0')
            ->pluck('produto_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    /**
     * @param  list<int>  $idsInsumoJaGravados
     */
    private function buildMotorInput(array $data, Parceiro $parceiro, Empresa $empresa, array $idsInsumoJaGravados = []): array
    {
        $data = $this->insumos->aplicar($empresa, $data, $idsInsumoJaGravados);
        $data = ModelosComposicao::ensureInPayload($data);
        $data = FacasComposicao::ensureInPayload($data);

        $input = [
            'cliente' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
            'tipo_operacao' => TipoOperacaoSaida::INDUSTRIALIZACAO,
            'medida' => $data['medida'],
            'largura_cm' => (float) $data['largura_cm'],
            'puxada_cm' => (float) $data['puxada_cm'],
            'cores' => $data['cores'],
            'papel' => $data['papel'],
            'papel_tarifa' => $data['papel_tarifa'] ?? null,
            'papel_produto_id' => $data['papel_produto_id'] ?? null,
            'papel_produto_codigo' => $data['papel_produto_codigo'] ?? null,
            'acabamento' => $data['acabamento'],
            'acabamento_tarifa' => $data['acabamento_tarifa'] ?? null,
            'acabamento_tarifa_composta' => (bool) ($data['acabamento_tarifa_composta'] ?? false),
            'acabamento_complemento' => $data['acabamento_complemento'] ?? null,
            'acabamento_produto_id' => $data['acabamento_produto_id'] ?? null,
            'acabamento_produto_codigo' => $data['acabamento_produto_codigo'] ?? null,
            'modelos' => (int) $data['modelos'],
            // Snapshot operacional — não entra nas fórmulas R1–R20 do motor.
            'modelos_composicao' => $data['modelos_composicao'],
            'colunas' => (int) $data['colunas'],
            'etiq_por_rolo' => (int) $data['etiq_por_rolo'],
            'tubete' => $data['tubete'],
            'tubete_rotulo' => $data['tubete_rotulo'] ?? null,
            'tubete_produto_id' => $data['tubete_produto_id'] ?? null,
            'tubete_produto_codigo' => $data['tubete_produto_codigo'] ?? null,
            'z' => array_key_exists('z', $data) && $data['z'] !== null && $data['z'] !== ''
                ? (float) $data['z']
                : null,
            'maquina' => $data['maquina'],
            'maquina_roda_servico' => $data['maquina_roda_servico'] ?? $data['maquina'],
            'imposto_pct' => (float) ($data['imposto_pct'] ?? 16),
            'valor_gordura' => $this->normalizeValorGordura($data['valor_gordura'] ?? 0),
            'valor_reducao' => $this->normalizeValorGordura($data['valor_reducao'] ?? 0),
            'matriz' => strtoupper((string) ($data['matriz'] ?? 'SIM')),
            'coluna_rebobinacao' => (int) ($data['coluna_rebobinacao'] ?? 1),
            'tipo_troca_produto' => $data['tipo_troca_produto'] ?? 'SEM PARADA',
            'rpm' => (float) ($data['rpm'] ?? 1000),
            'facas' => $data['facas'] ?? [],
            'faca_nova' => (bool) ($data['faca_nova'] ?? false),
            'formato_faca' => $data['formato_faca'] ?? null,
            'valor_faca_nova' => isset($data['valor_faca_nova']) ? (float) $data['valor_faca_nova'] : 0.0,
            'prazo_faca_dias' => isset($data['prazo_faca_dias']) ? (int) $data['prazo_faca_dias'] : null,
            'faixas' => array_map(static fn (array $f) => [
                'quantidade' => (int) $f['quantidade'],
                'comissao_pct' => (float) ($f['comissao_pct'] ?? 0),
            ], $data['faixas']),
            'overrides' => $data['overrides'] ?? null,
        ];

        $caixaMedida = CaixaMedida::rotuloCanonico(trim((string) ($data['caixa_medida'] ?? '')));
        if ($caixaMedida !== null) {
            $input['caixa_medida'] = $caixaMedida;
        }

        $ck = $this->motor->chaveMatriz(
            $input['cliente'],
            $input['medida'],
            $input['z'],
            $input['cores'],
            $input['largura_cm'],
            $input['colunas'],
        );
        $input['matriz_ja_cobrada'] = MatrizCobrada::query()
            ->where('empresa_id', $empresa->id)
            ->where('chave_matriz', $ck)
            ->exists();

        return $input;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function persistableInput(array $input, array $data, ?Parceiro $vendedor = null, ?Parceiro $transportador = null): array
    {
        unset($input['matriz_ja_cobrada']);

        $modo = $this->freteEstimado->normalizarModo($data['modo_entrega'] ?? null);
        $transporte = $this->freteEstimado->snapshotTransporteTerceiros(
            $modo,
            $data['mod_frete'] ?? null,
            $transportador,
        );

        $desconto = $this->normalizeValorGordura($data['valor_desconto'] ?? $input['valor_desconto'] ?? 0);
        if ($desconto > 0) {
            $input['valor_desconto'] = $desconto;
        } else {
            unset($input['valor_desconto']);
        }

        return array_merge($input, [
            'prazo_entrega_dias' => (int) ($data['prazo_entrega_dias'] ?? 12),
            'validade_dias' => (int) ($data['validade_dias'] ?? 7),
            'tolerancia_qtd_pct' => (float) ($data['tolerancia_qtd_pct'] ?? 20),
            'observacao' => $data['observacao'] ?? null,
            'url_arte' => UrlArtePublica::normalize($data['url_arte'] ?? null),
            'condicao_pagamento' => $this->nullIfEmpty($data['condicao_pagamento'] ?? null),
            'forma_pagamento' => $this->nullIfEmpty($data['forma_pagamento'] ?? null),
            'vendedor_parceiro_id' => $vendedor?->id,
            'vendedor_nome' => $vendedor?->razao_social,
            'vendedor_codigo' => $vendedor?->codigo,
            'comissao_aliquota' => $vendedor?->comissao_percentual !== null
                ? (string) $vendedor->comissao_percentual
                : null,
            'modo_entrega' => $modo,
            'valor_frete_manual' => $this->freteEstimado->valorFreteManualSnapshot(
                $modo,
                $data['valor_frete_manual'] ?? null,
            ),
            'mod_frete' => $transporte['mod_frete'],
            'transportador_id' => $transporte['transportador_id'],
            'transportador_nome' => $transporte['transportador_nome'],
            'necessidade' => $this->necessidadeSnapshot($data['necessidade'] ?? $input['necessidade'] ?? null),
            'tipo_operacao' => TipoOperacaoSaida::fromInput(
                $data['tipo_operacao'] ?? $input['tipo_operacao'] ?? $data['necessidade'] ?? $input['necessidade'] ?? null
            ),
            'tipo_servico' => $input['tipo_servico'] ?? $data['tipo_servico'] ?? null,
            'descricao_servico' => $input['descricao_servico'] ?? $data['descricao_servico'] ?? null,
            'material_cliente' => (bool) ($input['material_cliente'] ?? $data['material_cliente'] ?? false),
            'unidade' => $input['unidade'] ?? $data['unidade'] ?? null,
            'horas_maquina' => $input['horas_maquina'] ?? $data['horas_maquina'] ?? null,
            'cessao_bem_id' => $input['cessao_bem_id'] ?? $data['cessao_bem_id'] ?? null,
            'codigo_tributacao_nacional_iss' => $input['codigo_tributacao_nacional_iss'] ?? null,
            'codigo_nbs' => $input['codigo_nbs'] ?? null,
            'familia_fiscal' => $input['familia_fiscal'] ?? null,
            'produto_id' => $input['produto_id'] ?? $data['produto_id'] ?? null,
            'produto_codigo' => $input['produto_codigo'] ?? $data['produto_codigo'] ?? null,
            'produto_descricao' => $input['produto_descricao'] ?? $data['descricao_comercial'] ?? $data['produto_descricao'] ?? null,
            'valor_gordura' => $this->normalizeValorGordura(
                $data['valor_gordura'] ?? $input['valor_gordura'] ?? 0
            ),
            'valor_reducao' => $this->normalizeValorGordura(
                $data['valor_reducao'] ?? $input['valor_reducao'] ?? 0
            ),
            'facas' => $this->persistableFacas(
                is_array($data['facas'] ?? null)
                    ? $data['facas']
                    : (is_array($input['facas'] ?? null) ? $input['facas'] : [])
            ),
            'faca_nova' => (bool) ($data['faca_nova'] ?? $input['faca_nova'] ?? false),
            'formato_faca' => $data['formato_faca'] ?? $input['formato_faca'] ?? null,
            'valor_faca_nova' => (float) ($data['valor_faca_nova'] ?? $input['valor_faca_nova'] ?? 0),
            'prazo_faca_dias' => array_key_exists('prazo_faca_dias', $data)
                ? ($data['prazo_faca_dias'] !== null ? (int) $data['prazo_faca_dias'] : null)
                : ($input['prazo_faca_dias'] ?? null),
            'faca_colunas_mapa' => $this->nullIfEmpty($data['faca_colunas_mapa'] ?? $input['faca_colunas_mapa'] ?? null),
            'faca_posicao' => $this->normalizeFacaPosicao($data['faca_posicao'] ?? $input['faca_posicao'] ?? null),
            'saida_etiqueta' => $this->normalizeSaidaEtiqueta($data['saida_etiqueta'] ?? $input['saida_etiqueta'] ?? null),
            'faca_contorno_svg' => $this->sanitizeFacaContornoSvg($data['faca_contorno_svg'] ?? $input['faca_contorno_svg'] ?? null),
            'faca_diametro_cm' => $this->nullablePositiveFloat($data['faca_diametro_cm'] ?? $input['faca_diametro_cm'] ?? null),
            'faca_tamanho_raw' => $this->nullIfEmpty($data['faca_tamanho_raw'] ?? $input['faca_tamanho_raw'] ?? null),
            'faca_tamanho_tipo' => $this->nullIfEmpty($data['faca_tamanho_tipo'] ?? $input['faca_tamanho_tipo'] ?? null),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $facas
     * @return list<array<string, mixed>>
     */
    private function persistableFacas(array $facas): array
    {
        $out = [];
        foreach (array_values($facas) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            if (array_key_exists('contorno_svg', $row)) {
                $row['contorno_svg'] = $this->sanitizeFacaContornoSvg($row['contorno_svg'] ?? null);
            }
            $row['ordem'] = $i + 1;
            $out[] = $row;
        }

        return $out;
    }

    private function sanitizeFacaContornoSvg(mixed $raw): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        $sanitized = $this->contornoSvgSanitizer->sanitize((string) $raw);
        if ($sanitized === null) {
            throw ValidationException::withMessages([
                'faca_contorno_svg' => 'SVG inválido ou não permitido.',
            ]);
        }

        return $sanitized;
    }

    private function normalizeFacaPosicao(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return FacaPosicao::normalize($raw);
    }

    private function normalizeSaidaEtiqueta(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return SaidaEtiqueta::normalize($raw);
    }

    private function nullablePositiveFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v)) {
            return null;
        }
        $n = (float) $v;

        return $n > 0 ? $n : null;
    }

    private function nullIfEmpty(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    private function necessidadeSnapshot(mixed $value): ?string
    {
        $s = $this->nullIfEmpty($value);
        if ($s === null) {
            return null;
        }

        return strtoupper($s);
    }

    /**
     * Anexa gordura e redução comerciais (pad interno), FACA NOVA, artes e frete
     * sem alterar fórmulas R1–R20. O líquido da etiqueta passa pelo ceiling
     * antes dos add-ons; faca/artes entram em valor_total_com_faca → proposta.
     * Frete nunca soma. Gordura e redução nunca vão ao DTO público.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function enrichResult(
        array $result,
        array $data,
        Parceiro $parceiro,
        Empresa $empresa,
        ?Parceiro $transportador = null,
    ): array {
        $data = FacasComposicao::ensureInPayload($data);

        if (TipoOperacaoSaida::isServico($data['tipo_operacao'] ?? $result['tipo_operacao'] ?? null)
            || PedidoItem::isRevenda($data['necessidade'] ?? $result['necessidade'] ?? null)) {
            $data['facas'] = [];
            $data['faca_nova'] = false;
            $data['valor_faca_nova'] = 0;
            $data['prazo_faca_dias'] = null;
        }

        $result = $this->aplicarGordura($result, $data);

        $facaNova = (bool) ($data['faca_nova'] ?? false);
        $valorFaca = $facaNova ? max(0.0, (float) ($data['valor_faca_nova'] ?? 0)) : 0.0;
        // Preferir Σ da composição quando presente (mesmo se flag legado viesse inconsistente).
        if (is_array($data['facas'] ?? null) && ($data['facas'] ?? []) !== []) {
            $valorFaca = FacasComposicao::somaValor($data['facas']);
            $facaNova = $valorFaca > 0.0 || FacasComposicao::temFacaNova($data['facas']);
        }
        $prazoFaca = FacasComposicao::prazoMaximo($data['facas'] ?? [])
            ?? ($facaNova && isset($data['prazo_faca_dias']) && $data['prazo_faca_dias'] !== null
                ? (int) $data['prazo_faca_dias']
                : null);
        $valorArtes = ModelosComposicao::somaValorArte($data['modelos_composicao'] ?? []);

        $result['facas'] = is_array($data['facas'] ?? null) ? $data['facas'] : [];
        $result['faca_nova'] = $facaNova;
        $result['valor_faca_nova'] = $valorFaca;
        $result['valor_artes'] = $valorArtes;
        $result['prazo_faca_dias'] = $prazoFaca;
        $result['formato_faca'] = $data['formato_faca'] ?? null;

        $extras = $valorFaca + $valorArtes;
        if ($extras > 0 && isset($result['faixas']) && is_array($result['faixas'])) {
            foreach ($result['faixas'] as $i => $fx) {
                $result['faixas'][$i]['valor_faca_nova'] = $valorFaca;
                $result['faixas'][$i]['valor_artes'] = $valorArtes;
                $result['faixas'][$i]['valor_total_com_faca'] =
                    (float) ($fx['valor_total'] ?? 0) + $extras;
            }
        }

        return array_merge(
            $this->freteEstimado->aplicar($result, $data, $parceiro, $empresa, $transportador),
            $this->diasUteis->previsaoPreview($empresa, $data, $result),
        );
    }

    /**
     * Pad comercial sobre etiquetas (ADR_ORC_GORDURA_COMERCIAL).
     * Gordura soma e redução tira, as duas em R$ ≥ 0, antes do ceiling.
     * Com as duas em zero não altera faixas (ORCs legados / golden).
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function aplicarGordura(array $result, array $data): array
    {
        $pad = $this->normalizeValorGordura($data['valor_gordura'] ?? $result['valor_gordura'] ?? 0);
        $reducao = $this->normalizeValorGordura($data['valor_reducao'] ?? $result['valor_reducao'] ?? 0);
        $result['valor_gordura'] = $pad;
        $result['valor_reducao'] = $reducao;

        if (($pad <= 0.0 && $reducao <= 0.0) || ! isset($result['faixas']) || ! is_array($result['faixas'])) {
            return $result;
        }

        $ceiling = (float) ($result['catalog_snapshot']['ceiling_etiqueta'] ?? 10);
        if ($ceiling <= 0) {
            $ceiling = 10.0;
        }

        foreach ($result['faixas'] as $i => $fx) {
            if (! is_array($fx)) {
                continue;
            }
            $base = (float) ($fx['valor_etiqueta'] ?? 0);
            $liquido = max(0.0, $base + $pad - $reducao);
            $ajustado = $this->motor->excelCeiling($liquido, $ceiling);
            $matriz = (float) ($fx['valor_matriz'] ?? 0);

            $result['faixas'][$i]['valor_etiqueta_base'] = $base;
            if ($pad > 0.0) {
                $result['faixas'][$i]['valor_gordura'] = $pad;
            }
            if ($reducao > 0.0) {
                $result['faixas'][$i]['valor_reducao'] = $reducao;
            }
            $result['faixas'][$i]['valor_etiqueta'] = $ajustado;
            $result['faixas'][$i]['valor_total'] = $ajustado + $matriz;
        }

        return $result;
    }

    private function normalizeValorGordura(mixed $raw): float
    {
        if ($raw === null || $raw === '') {
            return 0.0;
        }
        if (! is_numeric($raw)) {
            return 0.0;
        }

        return max(0.0, round((float) $raw, 2));
    }

    /** @return array<string, mixed> */
    private function toOut(Orcamento $o, bool $comItens = false, bool $comContato = false): array
    {
        $o->loadMissing(Orcamento::userStampWith());

        $out = [
            'id' => $o->id,
            'empresa_id' => $o->empresa_id,
            'ano' => $o->ano,
            'numero' => $o->numero,
            'codigo' => $o->codigo,
            'versao' => $o->versao,
            'linhagem' => $o->linhagem ?: Orcamento::LINHAGEM_NOVO,
            'origem_orcamento' => $o->origem_orcamento_id
                ? [
                    'id' => (int) $o->origem_orcamento_id,
                    'codigo' => $o->relationLoaded('origem') && $o->origem
                        ? $o->origem->codigo
                        : (string) (Orcamento::query()->whereKey($o->origem_orcamento_id)->value('codigo') ?? ''),
                ]
                : null,
            'parceiro_id' => $o->parceiro_id,
            'vendedor_parceiro_id' => $o->vendedor_parceiro_id,
            'cliente_nome' => $o->cliente_nome,
            'status' => $o->status,
            'status_exibicao' => $this->statusExibicao($o),
            'editavel' => $o->isEditavel(),
            'enviavel' => $o->isEnviavel(),
            'aguardando_cliente' => $o->aguardandoCliente(),
            'modelos_cliente' => ModelosComposicao::resumoLista($o),
            'input_snapshot' => $o->input_snapshot,
            'result_snapshot' => $o->result_snapshot,
            'tipo_operacao' => TipoOperacaoSaida::fromInput(
                is_array($o->input_snapshot) ? ($o->input_snapshot['tipo_operacao'] ?? $o->input_snapshot['necessidade'] ?? null) : null
            ),
            'chave_matriz' => $o->chave_matriz,
            'cobra_matriz' => $o->cobra_matriz,
            'valor_matriz' => $o->valor_matriz,
            'prazo_entrega_dias' => $o->prazo_entrega_dias,
            'validade_dias' => $o->validade_dias,
            ...$this->diasUteis->previsaoParaOrcamento($o),
            'tolerancia_qtd_pct' => $o->tolerancia_qtd_pct,
            'observacao' => $o->observacao,
            'enviado_em' => $o->enviado_em?->toIso8601String(),
            'visualizado_em' => $o->visualizado_em?->toIso8601String(),
            'decidido_em' => $o->decidido_em?->toIso8601String(),
            'canal_aprovacao' => $o->canal_aprovacao,
            'aceite_nome_cliente' => $o->aceite_nome_cliente,
            'aceite_faixa_index' => $o->aceite_faixa_index,
            'motivo_decisao' => $o->motivo_decisao,
            'financeiro_status' => $o->financeiro_status,
            'adiantamento_titulo_id' => $o->adiantamento_titulo_id,
            'pedido' => $o->relationLoaded('pedido') && $o->pedido
                ? [
                    'id' => $o->pedido->id,
                    'codigo' => $o->pedido->codigo,
                    'status' => $o->pedido->status,
                    'motivo_cancelamento' => $o->pedido->motivo_cancelamento,
                    'cancelado_em' => optional($o->pedido->cancelado_em)?->toIso8601String(),
                ]
                : null,
            // Lista carrega o link só para resolver o contato. URL e token ficam no detalhe.
            'link_aprovacao' => $comItens && $o->relationLoaded('linkAprovacao') && $o->linkAprovacao
                ? [
                    'ativo' => (bool) $o->linkAprovacao->ativo,
                    'expira_em' => $o->linkAprovacao->expira_em?->toIso8601String(),
                    'visualizacoes' => $o->linkAprovacao->visualizacoes,
                    'usado_em' => $o->linkAprovacao->usado_em?->toIso8601String(),
                    'destino_nome' => $o->linkAprovacao->destino_nome,
                    'destino_funcao' => $o->linkAprovacao->destino_funcao,
                    'canal_envio' => $o->linkAprovacao->canal_envio,
                    'url' => $o->linkAprovacao->ativo && $o->linkAprovacao->usado_em === null
                        ? $this->linkPublicoUrl($o->linkAprovacao->token)
                        : null,
                    // destino_envio (telefone/e-mail) só no painel de envio — não na listagem pública do ORC.
                ]
                : null,
            'parceiro' => $o->relationLoaded('parceiro') && $o->parceiro
                ? [
                    'id' => $o->parceiro->id,
                    'codigo' => $o->parceiro->codigo,
                    'razao_social' => $o->parceiro->razao_social,
                    'nome_fantasia' => $o->parceiro->nome_fantasia,
                    'is_prospect' => (bool) $o->parceiro->is_prospect,
                ]
                : null,
            'vendedor' => $o->relationLoaded('vendedor') && $o->vendedor
                ? [
                    'id' => $o->vendedor->id,
                    'codigo' => $o->vendedor->codigo,
                    'razao_social' => $o->vendedor->razao_social,
                    'nome_fantasia' => $o->vendedor->nome_fantasia,
                    'comissao_percentual' => $o->vendedor->comissao_percentual !== null
                        ? (string) $o->vendedor->comissao_percentual
                        : null,
                ]
                : null,
            'criado_por' => Orcamento::userStampFrom($o->criador),
            'atualizado_por' => Orcamento::userStampFrom($o->atualizador),
            'created_at' => $o->created_at?->toIso8601String(),
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];

        if ($comContato) {
            $out['contato_cliente'] = $this->contatoFicha->resolver($o);
        }

        if ($comItens) {
            $out['itens'] = OrcamentoItens::toOut($o);
            if (
                is_array($out['result_snapshot'])
                && $o->relationLoaded('itens')
                && $o->itens->count() > 1
            ) {
                $out['result_snapshot'] = OrcamentoItens::anexarTotaisDocumento(
                    $out['result_snapshot'],
                    OrcamentoItens::jobsFromModels($o->itens->sortBy('ordem')->values()),
                );
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $result */
    private function extractValorPrimeiraFaixa(array $result): ?string
    {
        $valor = data_get($result, 'faixas.0.valor_etiqueta');
        if ($valor === null || $valor === '' || ! is_numeric($valor)) {
            return null;
        }

        return number_format((float) $valor, 4, '.', '');
    }

    /**
     * Rótulo operacional para UI (estudo: aceite comercial vs liberação financeira).
     * APROVADO + AGUARDA_ADIANTAMENTO → "Aguardando pagamento".
     */
    private function statusExibicao(Orcamento $o): string
    {
        if (
            $o->status === Orcamento::STATUS_APROVADO
            && $o->financeiro_status === AdiantamentoService::FIN_AGUARDA_ADIANTAMENTO
        ) {
            return 'AGUARDANDO_PAGAMENTO';
        }

        return $o->status;
    }

    private function linkPublicoUrl(string $token): string
    {
        $base = rtrim((string) config('erp.orcamento_public_base_url', config('app.url')), '/');

        return $base.'/p/'.$token;
    }

    /**
     * Latch REPETICAO → REPETICAO_ALTERADA quando o fingerprint comercial diverge da origem.
     * Observação/prazo/frete/gordura sozinhos não disparam (ADR_ORC_LINHAGEM_COMERCIAL).
     */
    private function reavaliarLinhagemAposEdicao(Orcamento $orcamento): void
    {
        if ($orcamento->linhagem !== Orcamento::LINHAGEM_REPETICAO) {
            return;
        }
        if (! $orcamento->origem_orcamento_id) {
            return;
        }

        $origem = Orcamento::query()
            ->where('empresa_id', $orcamento->empresa_id)
            ->find($orcamento->origem_orcamento_id);
        if (! $origem) {
            return;
        }

        $orcamento->unsetRelation('itens');
        $orcamento->load('itens');
        $origem->loadMissing('itens');

        if (! OrcamentoLinhagem::mesmoFingerprint($orcamento, $origem)) {
            $orcamento->linhagem = Orcamento::LINHAGEM_REPETICAO_ALTERADA;
            $orcamento->save();
        }
    }

    /**
     * Payload no mesmo formato de create(): cabeçalho + posições, sem aceite.
     *
     * @return array<string, mixed>
     */
    private function payloadComercialParaDuplicar(Orcamento $origem): array
    {
        $origem->loadMissing('itens');
        $snapDoc = is_array($origem->input_snapshot) ? $origem->input_snapshot : [];
        $header = $this->headerComercialParaDuplicar($origem, $snapDoc);

        $itens = $origem->itens->sortBy('ordem')->values();
        if ($itens->count() <= 1) {
            $snap = is_array($itens->first()?->input_snapshot) ? $itens->first()->input_snapshot : $snapDoc;
            if ($snap === []) {
                throw ValidationException::withMessages([
                    'orcamento' => ['Orçamento sem características para copiar.'],
                ]);
            }

            return array_merge($this->jobComercialParaDuplicar($snap), $header);
        }

        $jobs = [];
        foreach ($itens as $item) {
            $snap = is_array($item->input_snapshot) ? $item->input_snapshot : [];
            if ($snap === []) {
                throw ValidationException::withMessages([
                    'itens' => ['Posição sem características para copiar.'],
                ]);
            }
            $job = $this->jobComercialParaDuplicar($snap);
            $rotulo = trim((string) ($item->rotulo ?? ''));
            if ($rotulo !== '') {
                $job['rotulo'] = $rotulo;
            }
            $jobs[] = $job;
        }

        return array_merge($header, ['itens' => $jobs]);
    }

    /**
     * @param  array<string, mixed>  $snap
     * @return array<string, mixed>
     */
    private function headerComercialParaDuplicar(Orcamento $origem, array $snap): array
    {
        $header = $this->pickSnapshot($snap, [
            'tipo_operacao',
            'parceiro_id',
            'prazo_entrega_dias',
            'validade_dias',
            'tolerancia_qtd_pct',
            'observacao',
            'url_arte',
            'condicao_pagamento',
            'forma_pagamento',
            'vendedor_parceiro_id',
            'modo_entrega',
            'valor_frete_manual',
            'valor_desconto',
            'mod_frete',
            'transportador_id',
        ]);

        $header['parceiro_id'] = $header['parceiro_id'] ?? $origem->parceiro_id;
        $header['prazo_entrega_dias'] = $header['prazo_entrega_dias'] ?? $origem->prazo_entrega_dias;
        $header['validade_dias'] = $header['validade_dias'] ?? $origem->validade_dias;
        $header['tolerancia_qtd_pct'] = $header['tolerancia_qtd_pct'] ?? $origem->tolerancia_qtd_pct;
        if (! array_key_exists('observacao', $header)) {
            $header['observacao'] = $origem->observacao;
        }
        if (! array_key_exists('vendedor_parceiro_id', $header) && $origem->vendedor_parceiro_id) {
            $header['vendedor_parceiro_id'] = $origem->vendedor_parceiro_id;
        }
        if (! isset($header['tipo_operacao']) || $header['tipo_operacao'] === '') {
            $header['tipo_operacao'] = TipoOperacaoSaida::fromInput($snap['necessidade'] ?? null);
        }

        return $header;
    }

    /**
     * @param  array<string, mixed>  $snap
     * @return array<string, mixed>
     */
    private function jobComercialParaDuplicar(array $snap): array
    {
        $necessidade = strtoupper(trim((string) ($snap['necessidade'] ?? '')));
        $tipo = TipoOperacaoSaida::fromInput($snap['tipo_operacao'] ?? $necessidade);

        if ($tipo === TipoOperacaoSaida::SERVICO || $necessidade === 'SERVICO') {
            $job = $this->pickSnapshot($snap, [
                'tipo_servico',
                'descricao_servico',
                'material_cliente',
                'unidade',
                'horas_maquina',
                'maquina',
                'cessao_bem_id',
                'valor_gordura',
                'valor_reducao',
            ]);
            $job['necessidade'] = 'SERVICO';
            $job['faixas'] = $this->faixasComerciaisParaDuplicar($snap['faixas'] ?? null, true);

            return $job;
        }

        if (PedidoItem::isRevenda($necessidade)) {
            $job = $this->pickSnapshot($snap, [
                'produto_id',
                'unidade',
                'valor_gordura',
                'valor_reducao',
            ]);
            $desc = trim((string) ($snap['produto_descricao'] ?? $snap['descricao_comercial'] ?? ''));
            if ($desc !== '') {
                $job['descricao_comercial'] = $desc;
            }
            $job['necessidade'] = PedidoItem::NEC_REVENDA;
            $job['faixas'] = $this->faixasComerciaisParaDuplicar($snap['faixas'] ?? null, true);

            return $job;
        }

        $job = $this->pickSnapshot($snap, [
            'medida',
            'largura_cm',
            'puxada_cm',
            'cores',
            'papel',
            'papel_tarifa',
            'papel_produto_id',
            'papel_produto_codigo',
            'acabamento',
            'acabamento_tarifa',
            'acabamento_tarifa_composta',
            'acabamento_complemento',
            'acabamento_produto_id',
            'acabamento_produto_codigo',
            'modelos',
            'colunas',
            'etiq_por_rolo',
            'tubete',
            'tubete_rotulo',
            'tubete_produto_id',
            'tubete_produto_codigo',
            'caixa_medida',
            'z',
            'maquina',
            'maquina_roda_servico',
            'imposto_pct',
            'valor_gordura',
            'valor_reducao',
            'matriz',
            'coluna_rebobinacao',
            'saida_etiqueta',
            'tipo_troca_produto',
            'rpm',
            'overrides',
            'facas',
            'faca_nova',
            'formato_faca',
            'valor_faca_nova',
            'prazo_faca_dias',
            'faca_colunas_mapa',
            'faca_posicao',
            'faca_contorno_svg',
            'faca_diametro_cm',
            'faca_tamanho_raw',
            'faca_tamanho_tipo',
        ]);
        $comp = $this->composicaoComercialParaDuplicar($snap['modelos_composicao'] ?? null);
        if ($comp !== null) {
            $job['modelos_composicao'] = $comp;
            if (array_key_exists('modelos_composicao_quantidades', $snap)) {
                $job['modelos_composicao_quantidades'] = $snap['modelos_composicao_quantidades'];
            }
        }
        $job['necessidade'] = 'PRODUCAO';
        $job['faixas'] = $this->faixasComerciaisParaDuplicar($snap['faixas'] ?? null, false);

        return $job;
    }

    /**
     * Composição nomeada, sem decisão do cliente.
     * Equal-split sem nome fica de fora: o create() regenera.
     *
     * @return list<array<string, mixed>>|null
     */
    private function composicaoComercialParaDuplicar(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $temNome = false;
        foreach ($raw as $row) {
            if (is_array($row) && trim((string) ($row['nome'] ?? '')) !== '') {
                $temNome = true;
                break;
            }
        }
        if (! $temNome) {
            return null;
        }

        $out = [];
        foreach (array_values($raw) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[] = [
                'ordem' => $row['ordem'] ?? null,
                'nome' => $row['nome'] ?? '',
                'percentual' => $row['percentual'] ?? 0,
                'valor_arte' => $row['valor_arte'] ?? 0,
                'arte_url' => $row['arte_url'] ?? null,
                'tintas' => $row['tintas'] ?? [],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function faixasComerciaisParaDuplicar(mixed $raw, bool $comValor): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $faixa) {
            if (! is_array($faixa)) {
                continue;
            }
            $row = [
                'quantidade' => $faixa['quantidade'] ?? null,
                'comissao_pct' => $faixa['comissao_pct'] ?? 0,
            ];
            if ($comValor) {
                $row['valor_unitario'] = $faixa['valor_unitario'] ?? null;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $snap
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function pickSnapshot(array $snap, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $snap)) {
                $out[$key] = $snap[$key];
            }
        }

        return $out;
    }
}
