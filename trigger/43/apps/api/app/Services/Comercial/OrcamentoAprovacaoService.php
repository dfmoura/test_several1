<?php

namespace App\Services\Comercial;

use App\Models\Orcamento;
use App\Models\OrcamentoItem;
use App\Models\OrcamentoLinkAprovacao;
use App\Models\Parceiro;
use App\Services\Audit\AuditLogger;
use App\Services\Cadastros\ParceiroComplementoFiscalAceite;
use App\Services\Cadastros\ParceiroPromocaoAceite;
use App\Services\Cadastros\ParceiroProntidaoProposta;
use App\Services\Calendario\DiasUteisService;
use App\Services\Comercial\Orcamento\OrcamentoFreteEstimadoService;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Financeiro\CondicaoPagamentoParser;
use App\Services\Plataforma\EmpresaAtivacaoService;
use App\Support\FlexorcSuperficie;
use App\Support\ModelosComposicao;
use App\Support\OrcamentoAceiteFaixas;
use App\Support\TipoOperacaoSaida;
use App\Support\UrlArtePublica;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Aceite do cliente via link (ADR_ORC_LINK_APROVACAO / estudo 32).
 * Destinatário = contato oficial autorizado do cadastro.
 * Pós-aceite: adiantamento PIX quando política exige (ADR_ORC_ADIANTAMENTO_PIX).
 * E-mail: ADR_ORC_EMAIL_PROPOSTA · WhatsApp ViaZap: ADR_ORC_WHATSAPP_VIAZAP.
 */
class OrcamentoAprovacaoService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly OrcamentoService $orcamentoService,
        private readonly AdiantamentoService $adiantamento,
        private readonly EmpresaAtivacaoService $ativacao,
        private readonly OrcamentoPropostaEmailService $propostaEmail,
        private readonly OrcamentoPropostaWhatsAppService $propostaWhatsApp,
        private readonly DiasUteisService $diasUteis,
        private readonly OrcamentoContatoFicha $contatoFicha,
        private readonly ParceiroComplementoFiscalAceite $complementoFiscal,
        private readonly ParceiroPromocaoAceite $promocaoAceite,
    ) {}

    /**
     * Contatos do parceiro elegíveis para receber o link.
     *
     * @return array{
     *   destinatarios: list<array<string, mixed>>,
     *   aviso: string|null,
     *   parceiro_pronto: array{
     *     apto: bool,
     *     parceiro_id: int|null,
     *     pendencias: list<string>,
     *     bloqueios: array<string, list<string>>
     *   },
     *   cadastro_comercial: array{
     *     apto: bool,
     *     parceiro_id: int|null,
     *     pendencias: list<string>,
     *     bloqueios: array<string, list<string>>
     *   },
     *   orcamento_pronto: array{
     *     apto: bool,
     *     orcamento_id: int|null,
     *     pendencias: list<string>,
     *     bloqueios: array<string, list<string>>
     *   },
     *   parceiro_fiscal: array{
     *     apto_cadastro: bool,
     *     apto_emissao_nfe: bool,
     *     pendencias: list<string>,
     *     pendencias_emissao: list<string>,
     *     aviso: string|null
     *   },
     *   cadastro_aceite: array<string, mixed>
     * }
     */
    public function listarDestinatarios(Orcamento $orcamento): array
    {
        $parceiro = Parceiro::query()
            ->with(['contatos' => fn ($q) => $q->orderByDesc('autorizado_aprovar')->orderByDesc('principal')->orderBy('ordem')->orderBy('id')])
            ->find($orcamento->parceiro_id);

        $parceiroPronto = ParceiroProntidaoProposta::dtoEnvio($parceiro);
        $cadastroComercial = ParceiroProntidaoProposta::dto($parceiro);
        $orcamentoPronto = OrcamentoProntidaoProposta::dto($orcamento);
        $parceiroFiscal = $this->complementoFiscal->dtoInterno($parceiro);
        $cadastroAceite = $this->promocaoAceite->dtoPublico($parceiro);

        if ($parceiro === null) {
            return [
                'destinatarios' => [],
                'aviso' => 'Parceiro do orçamento não encontrado.',
                'parceiro_pronto' => $parceiroPronto,
                'cadastro_comercial' => $cadastroComercial,
                'orcamento_pronto' => $orcamentoPronto,
                'parceiro_fiscal' => $parceiroFiscal,
                'cadastro_aceite' => $cadastroAceite,
            ];
        }

        $destinatarios = [];
        foreach ($parceiro->contatos as $c) {
            $canal = $this->canalPreferido($c->whatsapp, $c->email, $c->telefone);
            if ($canal === null) {
                continue;
            }
            if (! $c->autorizado_aprovar && ! $c->principal) {
                continue;
            }
            $destinatarios[] = [
                'parceiro_contato_id' => $c->id,
                'nome' => $c->nome !== '' ? $c->nome : 'Contato',
                'funcao' => $c->funcao,
                'whatsapp' => $c->whatsapp ?: $parceiro->whatsapp,
                'email' => $c->email ?: $parceiro->email,
                'telefone' => $c->telefone ?: $parceiro->telefone,
                'canal' => $canal['canal'],
                'destino' => $canal['destino'],
                'autorizado_aprovar' => (bool) $c->autorizado_aprovar,
                'principal' => (bool) $c->principal,
                'legado' => false,
            ];
        }

        // Prioriza autorizados; se só houver principal sem flag (dados antigos), mantém.
        $autorizados = array_values(array_filter($destinatarios, fn ($d) => $d['autorizado_aprovar']));
        if ($autorizados !== []) {
            $destinatarios = $autorizados;
        }

        $aviso = null;
        if ($destinatarios === []) {
            $legado = $this->destinatarioLegado($parceiro);
            if ($legado !== null) {
                $destinatarios[] = $legado;
                $aviso = 'Nenhum contato com flag “autorizado a aprovar”. Usando dados principais do cadastro — cadastre um contato oficial quando possível.';
            } else {
                $aviso = 'Cadastre no parceiro um contato autorizado a aprovar (com WhatsApp ou e-mail) antes de enviar o link.';
            }
        } elseif ($autorizados === [] && $destinatarios !== []) {
            $aviso = 'Nenhum contato marcado como autorizado a aprovar — exibindo o principal. Marque o aprovador no cadastro do parceiro.';
        }

        return [
            'destinatarios' => $destinatarios,
            'aviso' => $aviso,
            'parceiro_pronto' => $parceiroPronto,
            'cadastro_comercial' => $cadastroComercial,
            'orcamento_pronto' => $orcamentoPronto,
            'parceiro_fiscal' => $parceiroFiscal,
            'cadastro_aceite' => $cadastroAceite,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function completarCadastroCliente(Orcamento $orcamento, array $data): array
    {
        $parceiro = $this->promocaoAceite->completarPeloComercial($orcamento, $data);

        return [
            'parceiro' => $parceiro,
            'destinatarios' => $this->listarDestinatarios($orcamento->fresh()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reabrirPreparacao(Orcamento $orcamento): array
    {
        $orcamento->loadMissing('parceiro');
        if (! $orcamento->aguardandoCliente()) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível voltar à preparação enquanto a proposta aguarda o cliente.'],
            ]);
        }
        if (! (bool) ($orcamento->parceiro?->is_prospect)) {
            throw ValidationException::withMessages([
                'parceiro' => ['Voltar à preparação neste ponto vale só para proposta enviada a cliente novo.'],
            ]);
        }

        DB::transaction(function () use ($orcamento) {
            $locked = Orcamento::query()->whereKey($orcamento->id)->lockForUpdate()->firstOrFail();
            $locked->loadMissing('parceiro');
            if (! $locked->aguardandoCliente()) {
                throw ValidationException::withMessages([
                    'status' => ['Só é possível voltar à preparação enquanto a proposta aguarda o cliente.'],
                ]);
            }
            if (! (bool) ($locked->parceiro?->is_prospect)) {
                throw ValidationException::withMessages([
                    'parceiro' => ['Voltar à preparação neste ponto vale só para proposta enviada a cliente novo.'],
                ]);
            }

            $before = ['status' => $locked->status];
            $link = OrcamentoLinkAprovacao::query()
                ->where('orcamento_id', $locked->id)
                ->lockForUpdate()
                ->first();
            if ($link) {
                $link->ativo = false;
                $link->save();
            }

            $locked->fill([
                'status' => Orcamento::STATUS_CALCULADO,
                'enviado_em' => null,
                'visualizado_em' => null,
            ]);
            $locked->save();

            $this->audit->log('REABRIR_PREPARACAO', 'Orcamento', $locked->id, $before, [
                'status' => Orcamento::STATUS_CALCULADO,
            ]);
        });

        return $this->orcamentoService->show($orcamento->fresh(['parceiro', 'empresa', 'linkAprovacao']));
    }

    /**
     * @param  array{parceiro_contato_id?: int|null, usar_contato_legado?: bool}  $opts
     * @return array{
     *   url: string,
     *   token: string,
     *   mensagem: string,
     *   canal_url: string|null,
     *   expira_em: string,
     *   reutilizado: bool,
     *   destinatario: array<string, mixed>,
     *   email_enviado: bool,
     *   email_destino: string|null,
     *   email_motivo: string|null,
     *   zap_enviado: bool,
     *   zap_destino: string|null,
     *   zap_motivo: string|null,
     *   orcamento: array<string, mixed>
     * }
     */
    public function enviarParaAprovacao(Orcamento $orcamento, array $opts = []): array
    {
        if (! $orcamento->isEnviavel()) {
            throw ValidationException::withMessages([
                'status' => [
                    'Só orçamentos em preparação (calculado), rejeitados ou já enviados (lembrete) podem gerar o link.',
                ],
            ]);
        }

        $orcamento->loadMissing('empresa');
        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
            if (! $this->ativacao->podeEnviarOrcamento($orcamento->empresa)) {
                throw ValidationException::withMessages(
                    $this->ativacao->errosBloqueioEnvio($orcamento->empresa),
                );
            }
        }

        // Envio: cliente completo ou prospect mínimo (ADR_ORC_LINK_APROVACAO).
        $parceiro = Parceiro::query()->find($orcamento->parceiro_id);
        ParceiroProntidaoProposta::assertEnvio($parceiro);

        // Documento comercial mínimo — 1º envio / reenvio após recusa. Lembrete não reaplica.
        OrcamentoProntidaoProposta::assertPronto($orcamento);

        $destinatario = $this->resolverDestinatario($orcamento, $opts);

        $dias = max(1, (int) $orcamento->validade_dias);
        $agora = now();
        $expiraEm = $agora->copy()->addDays($dias);
        $reutilizado = false;

        $link = DB::transaction(function () use ($orcamento, $destinatario, $agora, $expiraEm, &$reutilizado) {
            $orcamento->refresh();
            $existente = OrcamentoLinkAprovacao::query()
                ->where('orcamento_id', $orcamento->id)
                ->lockForUpdate()
                ->first();

            $mesmoDestino = $existente
                && (int) ($existente->parceiro_contato_id ?? 0) === (int) ($destinatario['parceiro_contato_id'] ?? 0)
                && (string) ($existente->destino_envio ?? '') === (string) $destinatario['destino'];

            if (
                $existente
                && $existente->ativo
                && $existente->usado_em === null
                && $existente->expira_em !== null
                && $existente->expira_em->isFuture()
                && $orcamento->aguardandoCliente()
                && $mesmoDestino
            ) {
                $existente->fill([
                    'enviado_em' => $agora,
                    'canal_envio' => $destinatario['canal'],
                    'destino_envio' => $destinatario['destino'],
                    'destino_nome' => $destinatario['nome'],
                    'destino_funcao' => $destinatario['funcao'],
                    'parceiro_contato_id' => $destinatario['parceiro_contato_id'],
                ]);
                $existente->save();
                $reutilizado = true;
                $link = $existente;
            } else {
                $token = $this->novoToken();
                $payload = [
                    'token' => $token,
                    'ativo' => true,
                    'expira_em' => $expiraEm,
                    'enviado_em' => $agora,
                    'canal_envio' => $destinatario['canal'],
                    'destino_envio' => $destinatario['destino'],
                    'destino_nome' => $destinatario['nome'],
                    'destino_funcao' => $destinatario['funcao'],
                    'parceiro_contato_id' => $destinatario['parceiro_contato_id'],
                    'visualizacoes' => 0,
                    'usado_em' => null,
                ];
                if ($existente) {
                    $existente->fill($payload);
                    $existente->save();
                    $link = $existente;
                } else {
                    $link = OrcamentoLinkAprovacao::query()->create(array_merge(
                        ['orcamento_id' => $orcamento->id],
                        $payload,
                    ));
                }
            }

            $before = ['status' => $orcamento->status];
            $lembrete = $orcamento->aguardandoCliente();

            $orcamento->fill([
                'status' => $lembrete ? $orcamento->status : Orcamento::STATUS_ENVIADO,
                'enviado_em' => $orcamento->enviado_em ?? $agora,
            ]);

            if (! $lembrete) {
                $orcamento->fill([
                    'status' => Orcamento::STATUS_ENVIADO,
                    'visualizado_em' => null,
                    'decidido_em' => null,
                    'canal_aprovacao' => null,
                    'aceite_nome_cliente' => null,
                    'aceite_faixa_index' => null,
                    'aceite_ip' => null,
                    'aceite_user_agent' => null,
                    'motivo_decisao' => null,
                ]);
            }

            $orcamento->save();
            if (! $lembrete) {
                OrcamentoAceiteFaixas::limpar($orcamento);
            }

            $this->audit->log('ENVIAR_APROVACAO', 'Orcamento', $orcamento->id, $before, [
                'status' => $orcamento->status,
                'token_suffix' => substr($link->token, -8),
                'expira_em' => $link->expira_em?->toIso8601String(),
                'reutilizado' => $reutilizado,
                'lembrete' => $lembrete,
                'destinatario' => $destinatario['nome'],
                'canal' => $destinatario['canal'],
                'parceiro_contato_id' => $destinatario['parceiro_contato_id'],
            ]);

            return $link;
        });

        $url = $this->publicUrl($link->token);
        $orcamento = $orcamento->fresh(['parceiro', 'empresa', 'linkAprovacao']);
        $mensagem = $this->mensagemPadrao($orcamento, $link, $url);
        $canalUrl = $this->canalDeepLink(
            (string) ($link->canal_envio ?? ''),
            (string) ($link->destino_envio ?? ''),
            $mensagem,
            $orcamento,
        );

        $emailMeta = ['enviado' => false, 'destino' => null, 'motivo' => 'sem_empresa'];
        if ($orcamento->empresa) {
            $emailMeta = $this->propostaEmail->tentarEnviarAposLink(
                $orcamento,
                $orcamento->empresa,
                $url,
                $destinatario,
                $link->expira_em?->toIso8601String(),
            );
        }

        $zapMeta = $this->propostaWhatsApp->tentarEnviarAposLink(
            $orcamento,
            $destinatario,
            $mensagem,
        );

        return [
            'url' => $url,
            'token' => $link->token,
            'mensagem' => $mensagem,
            'canal_url' => $canalUrl,
            'expira_em' => $link->expira_em?->toIso8601String(),
            'reutilizado' => $reutilizado,
            'destinatario' => [
                'parceiro_contato_id' => $link->parceiro_contato_id,
                'nome' => $link->destino_nome,
                'funcao' => $link->destino_funcao,
                'canal' => $link->canal_envio,
                'destino' => $link->destino_envio,
            ],
            'email_enviado' => (bool) $emailMeta['enviado'],
            'email_destino' => $emailMeta['destino'],
            'email_motivo' => $emailMeta['motivo'],
            'zap_enviado' => (bool) $zapMeta['enviado'],
            'zap_destino' => $zapMeta['destino'],
            'zap_motivo' => $zapMeta['motivo'],
            'orcamento' => $this->orcamentoService->show($orcamento),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function propostaPublica(string $token): array
    {
        $link = $this->findLinkOrFail($token);
        $orcamento = $link->orcamento;
        if ($orcamento === null || $orcamento->trashed()) {
            throw new HttpException(404, 'Proposta não encontrada.');
        }

        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
        }

        // Pós-aceite com PIX pendente (fatia completa com sinal).
        if (
            FlexorcSuperficie::emiteSinalNoAceite()
            && $orcamento->status === Orcamento::STATUS_APROVADO
            && $orcamento->financeiro_status === AdiantamentoService::FIN_AGUARDA_ADIANTAMENTO
            && $link->usado_em !== null
        ) {
            return $this->dtoPagamentoPublico($orcamento->fresh(['empresa', 'parceiro', 'adiantamentoTitulo.cobrancas']), $link);
        }

        // Pós-aceite: janela só para complemento fiscal ainda faltante (não reabre a proposta).
        if (
            $orcamento->status === Orcamento::STATUS_APROVADO
            && $link->usado_em !== null
            && $this->complementoFiscal->dtoPublico($orcamento->parceiro ?? $orcamento->fresh(['parceiro'])->parceiro)['precisa']
        ) {
            return $this->dtoComplementoPublico($orcamento->fresh(['empresa', 'parceiro']), $link);
        }

        if (
            $orcamento->status === Orcamento::STATUS_APROVADO
            && $orcamento->financeiro_status === AdiantamentoService::FIN_LIBERADO
            && $link->usado_em !== null
        ) {
            throw new HttpException(410, 'Pagamento confirmado. Esta proposta não está mais disponível.');
        }

        if (! $link->ativo || $link->usado_em !== null) {
            throw new HttpException(410, 'Esta proposta não está mais disponível.');
        }

        if (in_array($orcamento->status, [Orcamento::STATUS_APROVADO, Orcamento::STATUS_REPROVADO], true)) {
            throw new HttpException(410, 'Esta proposta não está mais disponível.');
        }

        $vencido = $link->expira_em === null || $link->expira_em->isPast();

        if (! $vencido && $orcamento->aguardandoCliente()) {
            DB::transaction(function () use ($link, $orcamento) {
                $link->increment('visualizacoes');
                if ($orcamento->status === Orcamento::STATUS_ENVIADO) {
                    $orcamento->status = Orcamento::STATUS_VISUALIZADO;
                    $orcamento->visualizado_em = $orcamento->visualizado_em ?? now();
                    $orcamento->save();
                }
            });
            $orcamento->refresh();
        }

        return $this->dtoComercial($orcamento->fresh(['empresa', 'parceiro']), $link->fresh(), $vencido);
    }

    /**
     * Prévia comercial autenticada (staff) — mesma visão do cliente, sem token e sem decidir.
     *
     * @return array<string, mixed>
     */
    public function propostaComercialInterna(Orcamento $orcamento): array
    {
        $orcamento->loadMissing(['empresa', 'parceiro']);

        return $this->dtoComercial($orcamento, null, false, 'preview');
    }

    /**
     * Polling do adiantamento após aceite.
     *
     * @return array<string, mixed>
     */
    public function adiantamentoPublico(string $token): array
    {
        $link = $this->findLinkOrFail($token);
        $orcamento = $link->orcamento;
        if ($orcamento === null || $orcamento->trashed()) {
            throw new HttpException(404, 'Proposta não encontrada.');
        }

        if ($orcamento->status !== Orcamento::STATUS_APROVADO) {
            throw new HttpException(409, 'Orçamento ainda não foi aprovado.');
        }

        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
        }

        $dto = $this->adiantamento->dtoPublico($orcamento->fresh(['empresa', 'adiantamentoTitulo.cobrancas']));

        return [
            'codigo' => $orcamento->codigo,
            'status' => $orcamento->status,
            'financeiro_status' => $orcamento->financeiro_status,
            'adiantamento' => $dto,
        ];
    }

    /**
     * @param  array{acao: string, faixa_index?: int, faixas_itens?: list<array{ordem: int, faixa_index: int}>, nome_cliente?: string, motivo?: string|null, cadastro?: array<string, mixed>}  $data
     * @return array<string, mixed>
     */
    public function decidirPeloLink(string $token, array $data, ?string $ip, ?string $userAgent): array
    {
        $acao = strtoupper((string) ($data['acao'] ?? ''));
        if (! in_array($acao, ['APROVAR', 'RECUSAR'], true)) {
            throw ValidationException::withMessages([
                'acao' => ['Informe APROVAR ou RECUSAR.'],
            ]);
        }

        $link = $this->findLinkOrFail($token);

        if (! $link->ativo || $link->usado_em !== null) {
            throw new HttpException(410, 'Esta proposta não está mais disponível.');
        }

        if ($link->expira_em === null || $link->expira_em->isPast()) {
            throw new HttpException(410, 'Proposta vencida — solicite atualização ao vendedor.');
        }

        $orcamento = $link->orcamento;
        if ($orcamento === null || $orcamento->trashed()) {
            throw new HttpException(404, 'Proposta não encontrada.');
        }

        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
        }

        if (in_array($orcamento->status, [Orcamento::STATUS_APROVADO, Orcamento::STATUS_REPROVADO], true)) {
            throw new HttpException(409, 'Proposta já decidida.');
        }

        if (! $orcamento->aguardandoCliente()) {
            throw new HttpException(409, 'Orçamento não está aguardando aprovação do cliente.');
        }

        $this->assertModelosDecididos($orcamento, $acao);

        if ($acao === 'APROVAR') {
            return $this->aprovar($orcamento, $link, $data, $ip, $userAgent);
        }

        return $this->recusar($orcamento, $link, $data, $ip, $userAgent);
    }

    /**
     * Aceite de um modelo. Não consome o link nem altera o status do orçamento.
     *
     * @param  array{acao: string, item_ordem?: int, modelo_ordem: int}  $data
     * @return array<string, mixed>
     */
    public function decidirModeloPeloLink(string $token, array $data, ?string $ip, ?string $userAgent): array
    {
        $verbo = strtoupper(trim((string) ($data['acao'] ?? '')));
        $acao = match ($verbo) {
            'APROVAR' => ModelosComposicao::DECISAO_APROVADO,
            'REPROVAR' => ModelosComposicao::DECISAO_REPROVADO,
            default => null,
        };
        if ($acao === null) {
            throw ValidationException::withMessages([
                'acao' => ['Informe APROVAR ou REPROVAR.'],
            ]);
        }

        $itemOrdem = max(1, (int) ($data['item_ordem'] ?? 1));
        $modeloOrdem = (int) ($data['modelo_ordem'] ?? 0);
        if ($modeloOrdem < 1) {
            throw ValidationException::withMessages([
                'modelo_ordem' => ['Informe o modelo.'],
            ]);
        }

        $link = $this->findLinkOrFail($token);

        if (! $link->ativo || $link->usado_em !== null) {
            throw new HttpException(410, 'Esta proposta não está mais disponível.');
        }

        if ($link->expira_em === null || $link->expira_em->isPast()) {
            throw new HttpException(410, 'Proposta vencida — solicite atualização ao vendedor.');
        }

        $orcamento = $link->orcamento;
        if ($orcamento === null || $orcamento->trashed()) {
            throw new HttpException(404, 'Proposta não encontrada.');
        }

        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
        }

        if (! $orcamento->aguardandoCliente()) {
            throw new HttpException(409, 'Orçamento não está aguardando aprovação do cliente.');
        }

        DB::transaction(function () use ($orcamento, $link, $itemOrdem, $modeloOrdem, $acao, $ip, $userAgent) {
            $orcamento->load('itens');
            $item = $orcamento->itens->first(fn ($row) => (int) $row->ordem === $itemOrdem);

            if ($orcamento->itens->isNotEmpty() && ! $item instanceof OrcamentoItem) {
                throw ValidationException::withMessages([
                    'item_ordem' => ['Posição não encontrada nesta proposta.'],
                ]);
            }

            $antes = null;
            if ($item instanceof OrcamentoItem) {
                $snap = is_array($item->input_snapshot) ? $item->input_snapshot : [];
                $antes = $this->decisaoNaComposicao($snap, $modeloOrdem);
                $snap['modelos_composicao'] = ModelosComposicao::aplicarDecisao(
                    is_array($snap['modelos_composicao'] ?? null) ? $snap['modelos_composicao'] : [],
                    $modeloOrdem,
                    $acao,
                );
                $item->input_snapshot = $snap;
                $item->save();
            }

            if ($itemOrdem === 1 || ! $item instanceof OrcamentoItem) {
                $header = is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : [];
                if (! $item instanceof OrcamentoItem) {
                    $antes = $this->decisaoNaComposicao($header, $modeloOrdem);
                }
                $header['modelos_composicao'] = ModelosComposicao::aplicarDecisao(
                    is_array($header['modelos_composicao'] ?? null) ? $header['modelos_composicao'] : [],
                    $modeloOrdem,
                    $acao,
                );
                $orcamento->input_snapshot = $header;
                $orcamento->save();
            }

            $this->audit->log('DECISAO_MODELO_CLIENTE', 'Orcamento', $orcamento->id, [
                'item_ordem' => $itemOrdem,
                'modelo_ordem' => $modeloOrdem,
                'decisao' => $antes,
            ], [
                'item_ordem' => $itemOrdem,
                'modelo_ordem' => $modeloOrdem,
                'decisao' => $acao,
                'destinatario' => $link->destino_nome,
                'ip' => $ip,
                'user_agent' => $userAgent ? mb_substr($userAgent, 0, 512) : null,
            ]);
        });

        $orcamento = $orcamento->fresh(['empresa', 'parceiro', 'itens']);

        return [
            'ok' => true,
            'item_ordem' => $itemOrdem,
            'modelo_ordem' => $modeloOrdem,
            'decisao' => $acao,
            'modelos_cliente' => ModelosComposicao::contarDecisoes($orcamento),
            'proposta' => $this->dtoComercial($orcamento, $link->fresh(), false),
        ];
    }

    /**
     * @param  array<string, mixed>  $snap
     */
    private function decisaoNaComposicao(array $snap, int $modeloOrdem): ?string
    {
        $rows = $snap['modelos_composicao'] ?? null;
        if (! is_array($rows)) {
            return null;
        }
        foreach (array_values($rows) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            if ((int) ($row['ordem'] ?? $i + 1) === $modeloOrdem) {
                return ModelosComposicao::normalizarDecisao($row['decisao'] ?? null);
            }
        }

        return null;
    }

    private function assertModelosDecididos(Orcamento $orcamento, string $acao): void
    {
        $contagem = ModelosComposicao::contarDecisoes($orcamento);
        if ($contagem['total'] === 0) {
            return;
        }
        if ($contagem['pendentes'] > 0) {
            throw ValidationException::withMessages([
                'modelos' => ['Aprove ou reprove cada modelo antes de decidir a proposta.'],
            ]);
        }
        if ($acao === 'APROVAR' && $contagem['reprovados'] > 0) {
            throw ValidationException::withMessages([
                'modelos' => ['Há modelo reprovado. Recuse a proposta para o comercial ajustar a arte.'],
            ]);
        }
    }

    /**
     * @param  array{parceiro_contato_id?: int|null, usar_contato_legado?: bool}  $opts
     * @return array{parceiro_contato_id: int|null, nome: string, funcao: string|null, canal: string, destino: string, email: string|null, legado: bool}
     */
    private function resolverDestinatario(Orcamento $orcamento, array $opts): array
    {
        $lista = $this->listarDestinatarios($orcamento);
        $destinatarios = $lista['destinatarios'];

        if ($destinatarios === []) {
            throw ValidationException::withMessages([
                'parceiro_contato_id' => [
                    $lista['aviso'] ?? 'Cadastre um contato autorizado a aprovar no parceiro (WhatsApp ou e-mail).',
                ],
            ]);
        }

        // Lembrete sem trocar destinatário: reusa o do link ativo se ainda elegível.
        if ($orcamento->aguardandoCliente() && empty($opts['parceiro_contato_id']) && empty($opts['usar_contato_legado'])) {
            $orcamento->loadMissing('linkAprovacao');
            $link = $orcamento->linkAprovacao;
            if ($link && $link->destino_nome && $link->destino_envio) {
                $base = [
                    'parceiro_contato_id' => $link->parceiro_contato_id,
                    'nome' => (string) $link->destino_nome,
                    'funcao' => $link->destino_funcao,
                    'canal' => (string) ($link->canal_envio ?: 'WHATSAPP'),
                    'destino' => (string) $link->destino_envio,
                    'legado' => $link->parceiro_contato_id === null,
                ];
                // Dual-canal: e-mail e WhatsApp resolvem pelo cadastro mesmo no lembrete.
                $base['email'] = $this->propostaEmail->resolverEmailDestino($orcamento, $base);
                $base['whatsapp'] = $this->propostaWhatsApp->resolverWhatsAppDestino($orcamento, $base);

                return $base;
            }
        }

        $contatoId = isset($opts['parceiro_contato_id']) ? (int) $opts['parceiro_contato_id'] : null;
        $usarLegado = (bool) ($opts['usar_contato_legado'] ?? false);

        if ($contatoId) {
            foreach ($destinatarios as $d) {
                if ((int) $d['parceiro_contato_id'] === $contatoId) {
                    return $this->destinatarioEnvioFromLista($d, false);
                }
            }
            throw ValidationException::withMessages([
                'parceiro_contato_id' => ['Contato inválido ou sem permissão/canal para aprovar este orçamento.'],
            ]);
        }

        if ($usarLegado) {
            foreach ($destinatarios as $d) {
                if (! empty($d['legado'])) {
                    return $this->destinatarioEnvioFromLista($d, true);
                }
            }
        }

        // Se só há um elegível, aceita implícito (UX).
        if (count($destinatarios) === 1) {
            $d = $destinatarios[0];

            return $this->destinatarioEnvioFromLista($d, (bool) ($d['legado'] ?? false));
        }

        throw ValidationException::withMessages([
            'parceiro_contato_id' => ['Selecione o contato oficial que receberá o link de aprovação.'],
        ]);
    }

    private function emailLimpo(mixed $email): ?string
    {
        $mail = trim((string) $email);

        return ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL)) ? $mail : null;
    }

    /**
     * Payload de envio com e-mail e WhatsApp do cadastro (dual-canal automático).
     *
     * @param  array<string, mixed>  $d
     * @return array{
     *   parceiro_contato_id: int|null,
     *   nome: string,
     *   funcao: string|null,
     *   canal: string,
     *   destino: string,
     *   email: string|null,
     *   whatsapp: string|null,
     *   legado: bool
     * }
     */
    private function destinatarioEnvioFromLista(array $d, bool $legado): array
    {
        $wa = preg_replace('/\D+/', '', (string) ($d['whatsapp'] ?? '')) ?: null;
        if ($wa !== null && strlen($wa) < 10) {
            $wa = null;
        }

        return [
            'parceiro_contato_id' => isset($d['parceiro_contato_id']) ? (int) $d['parceiro_contato_id'] : null,
            'nome' => (string) $d['nome'],
            'funcao' => $d['funcao'] ?? null,
            'canal' => (string) $d['canal'],
            'destino' => (string) $d['destino'],
            'email' => $this->emailLimpo($d['email'] ?? null),
            'whatsapp' => $wa,
            'legado' => $legado,
        ];
    }

    /**
     * @return array{parceiro_contato_id: null, nome: string, funcao: string|null, whatsapp: ?string, email: ?string, telefone: ?string, canal: string, destino: string, autorizado_aprovar: bool, principal: bool, legado: true}|null
     */
    private function destinatarioLegado(Parceiro $parceiro): ?array
    {
        $canal = $this->canalPreferido($parceiro->whatsapp, $parceiro->email, $parceiro->telefone);
        if ($canal === null) {
            return null;
        }
        $nome = trim((string) ($parceiro->contato_nome ?: $parceiro->razao_social));
        if ($nome === '') {
            $nome = 'Responsável';
        }

        return [
            'parceiro_contato_id' => null,
            'nome' => $nome,
            'funcao' => $parceiro->contato_funcao,
            'whatsapp' => $parceiro->whatsapp,
            'email' => $parceiro->email,
            'telefone' => $parceiro->telefone,
            'canal' => $canal['canal'],
            'destino' => $canal['destino'],
            'autorizado_aprovar' => true,
            'principal' => true,
            'legado' => true,
        ];
    }

    /**
     * @return array{canal: string, destino: string}|null
     */
    private function canalPreferido(?string $whatsapp, ?string $email, ?string $telefone): ?array
    {
        $wa = preg_replace('/\D+/', '', (string) $whatsapp) ?: null;
        $tel = preg_replace('/\D+/', '', (string) $telefone) ?: null;
        $mail = trim((string) $email) ?: null;

        if ($wa !== null && strlen($wa) >= 10) {
            return ['canal' => 'WHATSAPP', 'destino' => $wa];
        }
        if ($mail !== null && filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            return ['canal' => 'EMAIL', 'destino' => $mail];
        }
        if ($tel !== null && strlen($tel) >= 10) {
            return ['canal' => 'TELEFONE', 'destino' => $tel];
        }

        return null;
    }

    /**
     * Serializa decisão do cliente com “voltar à preparação”.
     */
    private function assertLinkAindaAberto(Orcamento $orcamento, OrcamentoLinkAprovacao $link): void
    {
        $lockedOrc = Orcamento::query()->whereKey($orcamento->id)->lockForUpdate()->first();
        $lockedLink = OrcamentoLinkAprovacao::query()->whereKey($link->id)->lockForUpdate()->first();
        if (
            $lockedOrc === null
            || $lockedLink === null
            || ! $lockedLink->ativo
            || $lockedLink->usado_em !== null
            || ! $lockedOrc->aguardandoCliente()
        ) {
            throw new HttpException(410, 'Esta proposta não está mais disponível.');
        }

        $orcamento->refresh();
        $link->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function aprovar(
        Orcamento $orcamento,
        OrcamentoLinkAprovacao $link,
        array $data,
        ?string $ip,
        ?string $userAgent,
    ): array {
        $nome = trim((string) ($data['nome_cliente'] ?? ''));
        if (mb_strlen($nome) < 2) {
            throw ValidationException::withMessages([
                'nome_cliente' => ['Informe seu nome para confirmar o aceite.'],
            ]);
        }

        $resolvido = OrcamentoAceiteFaixas::resolver($orcamento, $data);
        $faixaIndex = $resolvido['header'];
        $porOrdem = $resolvido['por_ordem'];

        $agora = now();
        $adiantamentoOut = null;
        $orcamento->loadMissing('parceiro');
        $parceiroAceite = $orcamento->parceiro;
        $cadastro = is_array($data['cadastro'] ?? null) ? $data['cadastro'] : [];
        if (ParceiroProntidaoProposta::precisaCadastroNoAceite($parceiroAceite) && $cadastro === []) {
            throw ValidationException::withMessages([
                'cadastro' => ['Informe CNPJ ou CPF e o endereço para aprovar esta proposta.'],
            ]);
        }

        DB::transaction(function () use (
            $orcamento,
            $link,
            $nome,
            $faixaIndex,
            $porOrdem,
            $data,
            $cadastro,
            $parceiroAceite,
            $ip,
            $userAgent,
            $agora,
            &$adiantamentoOut,
        ) {
            $this->assertLinkAindaAberto($orcamento, $link);

            if ($parceiroAceite !== null && ParceiroProntidaoProposta::precisaCadastroNoAceite($parceiroAceite)) {
                $this->promocaoAceite->promoverNoAceite($orcamento, $parceiroAceite, $cadastro);
                $orcamento->refresh();
            }

            $before = ['status' => $orcamento->status];
            $orcamento->fill([
                'status' => Orcamento::STATUS_APROVADO,
                'decidido_em' => $agora,
                'canal_aprovacao' => Orcamento::CANAL_LINK,
                'aceite_nome_cliente' => $nome,
                'aceite_faixa_index' => $faixaIndex,
                'aceite_ip' => $ip,
                'aceite_user_agent' => $userAgent ? mb_substr($userAgent, 0, 512) : null,
                'motivo_decisao' => isset($data['motivo']) ? (trim((string) $data['motivo']) ?: null) : null,
            ]);
            $orcamento->save();
            OrcamentoAceiteFaixas::persistir($orcamento, $porOrdem);

            $link->fill([
                'ativo' => false,
                'usado_em' => $agora,
            ]);
            $link->save();

            $orcamento->loadMissing(['empresa', 'parceiro']);
            $adiantamentoOut = null;
            $finStatus = AdiantamentoService::FIN_LIBERADO;
            if (FlexorcSuperficie::emiteSinalNoAceite()) {
                $emit = $this->adiantamento->emitirDoOrcamento($orcamento->fresh(['empresa', 'parceiro', 'itens']), $faixaIndex);
                $adiantamentoOut = $emit['adiantamento'] ?? null;
                $finStatus = $emit['financeiro_status'] ?? AdiantamentoService::FIN_LIBERADO;
            } else {
                $orcamento->financeiro_status = AdiantamentoService::FIN_LIBERADO;
                $orcamento->save();
            }

            $this->audit->log('APROVAR_LINK_CLIENTE', 'Orcamento', $orcamento->id, $before, [
                'status' => Orcamento::STATUS_APROVADO,
                'faixa_index' => $faixaIndex,
                'nome' => $nome,
                'destinatario' => $link->destino_nome,
                'financeiro_status' => $finStatus,
                'adiantamento' => $adiantamentoOut !== null,
            ]);
        });

        $orcamento->refresh();
        $mensagem = $adiantamentoOut !== null
            ? 'Proposta aceita. Conclua o pagamento do PIX abaixo — o orçamento fica aguardando pagamento até a confirmação.'
            : 'Proposta aprovada. Em breve a equipe dará andamento.';

        return [
            'ok' => true,
            'status' => Orcamento::STATUS_APROVADO,
            'status_exibicao' => $adiantamentoOut !== null
                ? 'AGUARDANDO_PAGAMENTO'
                : Orcamento::STATUS_APROVADO,
            'codigo' => $orcamento->codigo,
            'mensagem' => $mensagem,
            'financeiro_status' => $orcamento->financeiro_status,
            'adiantamento' => $adiantamentoOut,
            'complemento_fiscal' => $this->complementoFiscal->dtoPublico(
                $orcamento->fresh(['parceiro'])->parceiro
            ),
        ];
    }

    /**
     * Complemento fiscal pós-aceite. Não altera status do ORC nem reabre a decisão.
     *
     * @param  array{ie?: mixed, finalidade?: mixed, email_xml?: mixed}  $data
     * @return array<string, mixed>
     */
    public function complementarFiscalPeloLink(string $token, array $data): array
    {
        $link = $this->findLinkOrFail($token);
        $orcamento = $link->orcamento;
        if ($orcamento === null || $orcamento->trashed()) {
            throw new HttpException(404, 'Proposta não encontrada.');
        }

        if ($orcamento->empresa) {
            app()->instance('empresa', $orcamento->empresa);
        }

        if ($orcamento->status !== Orcamento::STATUS_APROVADO || $link->usado_em === null) {
            throw new HttpException(409, 'O complemento fiscal só fica disponível depois do aceite.');
        }

        $parceiro = $orcamento->parceiro ?? $orcamento->fresh(['parceiro'])->parceiro;
        if ($parceiro === null) {
            throw new HttpException(404, 'Cliente da proposta não encontrado.');
        }
        if ((int) $parceiro->empresa_id !== (int) $orcamento->empresa_id) {
            throw new HttpException(404, 'Cliente da proposta não encontrado.');
        }

        $dto = $this->complementoFiscal->aplicar($parceiro, $data);

        return [
            'ok' => true,
            'complemento_fiscal' => $dto,
            'mensagem' => $dto['precisa']
                ? 'Dados recebidos. Se ainda faltar algo, complete abaixo.'
                : 'Obrigado. Os dados para a nota fiscal foram registrados.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function recusar(
        Orcamento $orcamento,
        OrcamentoLinkAprovacao $link,
        array $data,
        ?string $ip,
        ?string $userAgent,
    ): array {
        $motivo = isset($data['motivo']) ? trim((string) $data['motivo']) : '';
        $agora = now();

        DB::transaction(function () use ($orcamento, $link, $motivo, $ip, $userAgent, $agora) {
            $this->assertLinkAindaAberto($orcamento, $link);
            $before = ['status' => $orcamento->status];
            $orcamento->fill([
                'status' => Orcamento::STATUS_REPROVADO,
                'decidido_em' => $agora,
                'canal_aprovacao' => Orcamento::CANAL_LINK,
                'motivo_decisao' => $motivo !== '' ? $motivo : 'Recusado pelo cliente no link',
                'aceite_ip' => $ip,
                'aceite_user_agent' => $userAgent ? mb_substr($userAgent, 0, 512) : null,
                'aceite_nome_cliente' => null,
                'aceite_faixa_index' => null,
            ]);
            $orcamento->save();
            OrcamentoAceiteFaixas::limpar($orcamento);

            $link->fill([
                'ativo' => false,
                'usado_em' => $agora,
            ]);
            $link->save();

            $this->audit->log('RECUSAR_LINK_CLIENTE', 'Orcamento', $orcamento->id, $before, [
                'status' => Orcamento::STATUS_REPROVADO,
                'motivo' => $orcamento->motivo_decisao,
                'destinatario' => $link->destino_nome,
            ]);
        });

        return [
            'ok' => true,
            'status' => Orcamento::STATUS_REPROVADO,
            'codigo' => $orcamento->codigo,
            'mensagem' => 'Proposta recusada. O comercial poderá revisar e enviar novamente.',
        ];
    }

    private function findLinkOrFail(string $token): OrcamentoLinkAprovacao
    {
        $token = trim($token);
        if ($token === '' || strlen($token) < 20) {
            throw new HttpException(404, 'Link inválido.');
        }

        $link = OrcamentoLinkAprovacao::query()
            ->with(['orcamento.empresa'])
            ->where('token', $token)
            ->first();

        if ($link === null) {
            throw new HttpException(404, 'Link inválido ou revogado.');
        }

        return $link;
    }

    private function novoToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    private function publicUrl(string $token): string
    {
        $base = rtrim((string) config('erp.orcamento_public_base_url'), '/');
        if ($base === '') {
            $base = rtrim((string) config('app.url'), '/');
        }

        return $base.'/p/'.$token;
    }

    private function mensagemPadrao(Orcamento $orcamento, OrcamentoLinkAprovacao $link, string $url): string
    {
        $empresa = $orcamento->empresa;
        $nomeEmpresa = $empresa?->nome_fantasia ?: ($empresa?->razao_social ?: 'nossa empresa');
        $validade = $link->expira_em
            ? $link->expira_em->format('d/m/Y')
            : '—';
        $contato = trim((string) ($link->destino_nome ?: 'olá'));
        $primeiro = explode(' ', $contato)[0] ?: $contato;

        // Fonte única Zap + clipboard + wa.me (ADR_ORC_WHATSAPP_VIAZAP).
        // URL sozinha na linha → WhatsApp vira link clicável; /p/{token} = ver/aprovar/recusar.
        return "Olá, {$primeiro}! 👋\n"
            ."\n"
            ."Encaminhamos a proposta comercial {$orcamento->codigo} (versão {$orcamento->versao}) da {$nomeEmpresa}.\n"
            ."\n"
            ."📄 No link abaixo, você poderá consultar todos os detalhes da proposta e também aprovar ou recusar.\n"
            ."\n"
            ."🔐 O acesso é pessoal. Por favor, não compartilhe este link.\n"
            ."\n"
            ."📅 Validade da proposta: {$validade}\n"
            ."\n"
            ."👉 Acesse a proposta:\n"
            ."{$url}\n"
            ."\n"
            ."Ficamos à disposição para qualquer dúvida!\n"
            ."{$nomeEmpresa}";
    }

    /**
     * Deep link do canal (WhatsApp / e-mail) com a mensagem já montada — UX do comercial.
     */
    private function canalDeepLink(string $canal, string $destino, string $mensagem, Orcamento $orcamento): ?string
    {
        $destino = trim($destino);
        if ($destino === '') {
            return null;
        }

        if ($canal === 'WHATSAPP') {
            $n = preg_replace('/\D+/', '', $destino) ?: '';
            if (strlen($n) < 10) {
                return null;
            }
            // BR sem DDI → assume 55 (cadastro costuma vir sem país).
            if (strlen($n) <= 11) {
                $n = '55'.$n;
            }

            return 'https://wa.me/'.$n.'?text='.rawurlencode($mensagem);
        }

        if ($canal === 'EMAIL' && filter_var($destino, FILTER_VALIDATE_EMAIL)) {
            $assunto = 'Proposta comercial '.$orcamento->codigo.' v'.$orcamento->versao;

            return 'mailto:'.$destino
                .'?subject='.rawurlencode($assunto)
                .'&body='.rawurlencode($mensagem);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function dtoComercial(
        Orcamento $orcamento,
        ?OrcamentoLinkAprovacao $link,
        bool $vencido,
        string $modo = 'proposta',
    ): array {
        $input = is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : [];
        $result = is_array($orcamento->result_snapshot) ? $orcamento->result_snapshot : [];
        $empresa = $orcamento->empresa;
        $orcamento->loadMissing(['itens', 'parceiro', 'origem:id,codigo']);
        $itensPersistidos = $orcamento->itens->sortBy('ordem')->values();
        $multiItem = $itensPersistidos->count() > 1;
        $facas = is_array($input['facas'] ?? null) ? $input['facas'] : [];
        if ($facas === [] && ! array_key_exists('facas', $input)) {
            $facas = \App\Support\FacasComposicao::fromLegacyScalars($input);
        }
        $valorFaca = \App\Support\FacasComposicao::somaValor($facas);
        if ($valorFaca <= 0.0) {
            $facaNovaFlag = (bool) ($result['faca_nova'] ?? $input['faca_nova'] ?? false);
            $valorFaca = $facaNovaFlag
                ? (float) ($result['valor_faca_nova'] ?? $input['valor_faca_nova'] ?? 0)
                : 0.0;
        }
        $facaNova = $valorFaca > 0.0 || \App\Support\FacasComposicao::temFacaNova($facas)
            || (bool) ($result['faca_nova'] ?? $input['faca_nova'] ?? false);
        $valorArtes = (float) ($result['valor_artes']
            ?? \App\Support\ModelosComposicao::somaValorArte($input['modelos_composicao'] ?? []));
        $somenteLeitura = $modo === 'preview' || $link === null;

        $faixas = $this->faixasComerciaisProposta($input, $result);

        $contatoFicha = $this->contatoFicha->resolver($orcamento);
        $destinoNome = $contatoFicha['nome'] ?? null;
        $destinoFuncao = $contatoFicha['funcao'] ?? null;
        // Cliente: só código de referência — sem jargão de linhagem (ADR_ORC_LINHAGEM_COMERCIAL).
        $origemRef = $orcamento->origem?->codigo;

        $dto = [
            'codigo' => $orcamento->codigo,
            'versao' => $orcamento->versao,
            'origem_ref' => $origemRef,
            'status' => $orcamento->status,
            'vencido' => $somenteLeitura ? false : $vencido,
            'disponivel' => $somenteLeitura
                ? false
                : (! $vencido && $link !== null && $link->ativo && $link->usado_em === null),
            'somente_leitura' => $somenteLeitura,
            'expira_em' => $somenteLeitura ? null : $link?->expira_em?->toIso8601String(),
            'cliente_nome' => $orcamento->cliente_nome,
            'cliente' => $this->clienteComercialOut($orcamento),
            'destinatario' => [
                'nome' => $destinoNome,
                'funcao' => $destinoFuncao,
                'instrucao' => $somenteLeitura
                    ? 'Prévia interna da proposta. Aprovar ou recusar só pelo link pessoal enviado ao destinatário.'
                    : ($destinoNome
                        ? 'Esta proposta foi enviada para aprovação de '.$destinoNome.'. Somente esta pessoa deve aprovar ou recusar.'
                        : 'Somente o destinatário deste link deve aprovar ou recusar a proposta.'),
            ],
            'empresa' => [
                'nome_fantasia' => $empresa?->nome_fantasia,
                'razao_social' => $empresa?->razao_social,
                'cnpj' => $empresa?->cnpj,
                'telefone' => $empresa?->telefone,
                'email' => $empresa?->email,
                'logradouro' => $empresa?->logradouro,
                'numero' => $empresa?->numero,
                'complemento' => $empresa?->complemento,
                'bairro' => $empresa?->bairro,
                'municipio' => $empresa?->municipio,
                'uf' => $empresa?->uf,
                'cep' => $empresa?->cep,
            ],
            'tipo_operacao' => TipoOperacaoSaida::fromInput(
                $input['tipo_operacao'] ?? $input['necessidade'] ?? null
            ),
            'descricao' => $this->descricaoComercialProposta($input, $facaNova, $facas, $link?->token),
            'prazo_entrega_dias' => $orcamento->prazo_entrega_dias,
            'validade_dias' => $orcamento->validade_dias,
            ...$this->diasUteis->previsaoParaOrcamento($orcamento),
            'tolerancia_qtd_pct' => (float) $orcamento->tolerancia_qtd_pct,
            'condicao_pagamento' => $this->nullIfEmptySnap($input['condicao_pagamento'] ?? null),
            'forma_pagamento' => $this->nullIfEmptySnap($input['forma_pagamento'] ?? null),
            'condicao_parcelas' => $this->condicaoParcelasPreview(
                $this->nullIfEmptySnap($input['condicao_pagamento'] ?? null)
            ),
            'frete' => $this->fretePublico($input, $result, $faixas),
            'valor_desconto' => round(max(0, (float) ($input['valor_desconto'] ?? 0)), 2),
            'cobra_matriz' => (bool) $orcamento->cobra_matriz,
            'valor_matriz' => (float) $orcamento->valor_matriz,
            'matriz_nota' => $orcamento->cobra_matriz ? 'Cobrado somente no 1º pedido deste modelo.' : null,
            'faixas' => $faixas,
            'url_arte' => $this->urlArtePublica($input),
            'observacao_comercial' => null,
            'modo' => $modo,
            'financeiro_status' => $orcamento->financeiro_status,
            'adiantamento' => null,
            'cadastro_aceite' => $somenteLeitura
                ? ['precisa' => false]
                : $this->promocaoAceite->dtoPublico($orcamento->parceiro),
        ];

        if ($multiItem) {
            $itensDto = [];
            $valorTotalDoc = 0.0;
            foreach ($itensPersistidos as $item) {
                $itemInput = is_array($item->input_snapshot) ? $item->input_snapshot : [];
                $itemResult = is_array($item->result_snapshot) ? $item->result_snapshot : [];
                $itemFacasSnap = is_array($itemInput['facas'] ?? null) ? $itemInput['facas'] : [];
                if ($itemFacasSnap === [] && ! array_key_exists('facas', $itemInput)) {
                    $itemFacasSnap = \App\Support\FacasComposicao::fromLegacyScalars($itemInput);
                }
                $itemFacaNova = \App\Support\FacasComposicao::temFacaNova($itemFacasSnap)
                    || (bool) ($itemResult['faca_nova'] ?? $itemInput['faca_nova'] ?? false);
                $itemFaixas = $this->faixasComerciaisProposta($itemInput, $itemResult);
                $itensDto[] = [
                    'ordem' => $item->ordem,
                    'rotulo' => $item->rotulo,
                    'descricao' => $this->descricaoComercialProposta($itemInput, $itemFacaNova, $itemFacasSnap, $link?->token),
                    'faixas' => $itemFaixas,
                ];
                if ($itemFaixas !== []) {
                    $valorTotalDoc += (float) ($itemFaixas[0]['valor_total'] ?? 0);
                }
            }
            $dto['itens'] = $itensDto;
            $dto['valor_total_documento_primeira_faixa'] = round($valorTotalDoc, 2);
        }

        $dto['aceite'] = $this->aceiteComercial(
            $orcamento,
            $multiItem,
            $faixas,
            is_array($dto['itens'] ?? null) ? $dto['itens'] : [],
        );

        return $dto;
    }

    /**
     * Eco comercial da decisão na ficha/prévia autenticada.
     * Sem IP, navegador, canal interno, custo ou gordura.
     * Nulo enquanto a proposta não foi decidida — o link público segue sem este bloco.
     *
     * @param  list<array<string, mixed>>  $faixasDoc
     * @param  list<array<string, mixed>>  $itensDto
     * @return array<string, mixed>|null
     */
    private function aceiteComercial(
        Orcamento $orcamento,
        bool $multiItem,
        array $faixasDoc,
        array $itensDto,
    ): ?array {
        if (! in_array($orcamento->status, [Orcamento::STATUS_APROVADO, Orcamento::STATUS_REPROVADO], true)) {
            return null;
        }

        $linhas = [];
        if ($orcamento->status === Orcamento::STATUS_APROVADO) {
            if ($multiItem) {
                $porOrdem = [];
                foreach ($itensDto as $row) {
                    if (is_array($row)) {
                        $porOrdem[(int) ($row['ordem'] ?? 0)] = $row;
                    }
                }
                foreach ($orcamento->itens->sortBy('ordem') as $item) {
                    $idx = $item->aceite_faixa_index;
                    $row = $porOrdem[(int) $item->ordem] ?? null;
                    $faixasItem = is_array($row) && is_array($row['faixas'] ?? null) ? $row['faixas'] : [];
                    $fx = $this->faixaComercialPorIndice($faixasItem, $idx !== null ? (int) $idx : null);
                    $linhas[] = [
                        'ordem' => (int) $item->ordem,
                        'rotulo' => $this->nullIfEmptySnap($item->rotulo),
                        'faixa_index' => $idx !== null ? (int) $idx : null,
                        'quantidade' => $fx !== null ? (int) ($fx['quantidade'] ?? 0) : null,
                        'valor_total' => $fx !== null ? round((float) ($fx['valor_total'] ?? 0), 2) : null,
                    ];
                }
            } elseif ($orcamento->aceite_faixa_index !== null) {
                $idx = (int) $orcamento->aceite_faixa_index;
                $fx = $this->faixaComercialPorIndice($faixasDoc, $idx);
                $linhas[] = [
                    'ordem' => 1,
                    'rotulo' => null,
                    'faixa_index' => $idx,
                    'quantidade' => $fx !== null ? (int) ($fx['quantidade'] ?? 0) : null,
                    'valor_total' => $fx !== null ? round((float) ($fx['valor_total'] ?? 0), 2) : null,
                ];
            }
        }

        $contato = $this->contatoFicha->resolver($orcamento);
        $assinado = $this->nullIfEmptySnap($orcamento->aceite_nome_cliente);
        $nomeContato = $contato['nome'] ?? null;
        $nome = $orcamento->status === Orcamento::STATUS_APROVADO
            ? ($assinado ?? $nomeContato)
            : null;
        $funcao = $nome !== null && $nomeContato !== null && $this->mesmoNomeComercial($nome, $nomeContato)
            ? ($contato['funcao'] ?? null)
            : null;

        return [
            'decidido_em' => $orcamento->decidido_em?->toIso8601String(),
            'nome' => $nome,
            'funcao' => $funcao,
            'motivo' => $this->nullIfEmptySnap($orcamento->motivo_decisao),
            'faixa_index' => $orcamento->status === Orcamento::STATUS_APROVADO && $orcamento->aceite_faixa_index !== null
                ? (int) $orcamento->aceite_faixa_index
                : null,
            'itens' => $linhas,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $faixas
     * @return array<string, mixed>|null
     */
    private function faixaComercialPorIndice(array $faixas, ?int $index): ?array
    {
        if ($index === null) {
            return null;
        }
        foreach ($faixas as $fx) {
            if (! is_array($fx)) {
                continue;
            }
            if ((int) ($fx['index'] ?? -1) === $index) {
                return $fx;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private function faixasComerciaisProposta(array $input, array $result): array
    {
        $facas = is_array($input['facas'] ?? null) ? $input['facas'] : [];
        if ($facas === [] && ! array_key_exists('facas', $input)) {
            $facas = \App\Support\FacasComposicao::fromLegacyScalars($input);
        }
        $valorFaca = \App\Support\FacasComposicao::somaValor($facas);
        if ($valorFaca <= 0.0) {
            $facaNovaFlag = (bool) ($result['faca_nova'] ?? $input['faca_nova'] ?? false);
            $valorFaca = $facaNovaFlag
                ? (float) ($result['valor_faca_nova'] ?? $input['valor_faca_nova'] ?? 0)
                : 0.0;
        }
        $facaNova = $valorFaca > 0.0 || \App\Support\FacasComposicao::temFacaNova($facas)
            || (bool) ($result['faca_nova'] ?? $input['faca_nova'] ?? false);
        $valorArtes = (float) ($result['valor_artes']
            ?? \App\Support\ModelosComposicao::somaValorArte($input['modelos_composicao'] ?? []));

        $faixas = [];
        foreach (($result['faixas'] ?? []) as $idx => $fx) {
            if (! is_array($fx)) {
                continue;
            }
            $qtd = (int) ($fx['quantidade'] ?? 0);
            $valorTotal = (float) ($fx['valor_total'] ?? 0);
            $valorEtiqueta = (float) ($fx['valor_etiqueta'] ?? 0);
            $rolos = (float) ($fx['rolos'] ?? 0);
            $fxNorm = $fx;
            $extras = $valorFaca + $valorArtes;
            if ($extras > 0 && ($fxNorm['valor_total_com_faca'] ?? null) === null) {
                $fxNorm['valor_total_com_faca'] = $valorTotal + $extras;
            }
            $totalProposta = (float) OrcamentoFreteEstimadoService::totalPropostaFaixa($fxNorm);

            $valorFrete = array_key_exists('valor_frete', $fx) && $fx['valor_frete'] !== null && $fx['valor_frete'] !== ''
                ? round((float) $fx['valor_frete'], 2)
                : null;
            $freteSomavel = (bool) ($fx['frete_somavel'] ?? false);

            $faixas[] = [
                'index' => (int) $idx,
                'quantidade' => $qtd,
                'valor_total' => round($totalProposta, 2),
                'valor_unitario' => $qtd > 0 ? round($valorEtiqueta / $qtd, 6) : null,
                'valor_etiqueta' => round($valorEtiqueta, 2),
                'valor_rolo' => $rolos > 0 ? round($valorTotal / $rolos, 2) : null,
                'rolos' => $rolos > 0 ? (int) round($rolos) : null,
                'valor_matriz' => round((float) ($fx['valor_matriz'] ?? 0), 2),
                'valor_faca_nova' => $facaNova ? round((float) ($fx['valor_faca_nova'] ?? $valorFaca), 2) : 0,
                'valor_artes' => round((float) ($fx['valor_artes'] ?? $valorArtes), 2),
                'valor_frete' => $valorFrete,
                'frete_somavel' => $freteSomavel,
            ];
        }

        return $faixas;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $facas
     * @return array<string, mixed>
     */
    private function descricaoComercialProposta(array $input, bool $facaNova, array $facas, ?string $token = null): array
    {
        return [
            'medida' => $input['medida'] ?? null,
            'papel' => $input['papel'] ?? null,
            'acabamento' => $input['acabamento'] ?? null,
            'tubete' => $input['tubete'] ?? null,
            'cores' => $input['cores'] ?? null,
            'etiq_por_rolo' => $input['etiq_por_rolo'] ?? null,
            'largura_cm' => $input['largura_cm'] ?? null,
            'puxada_cm' => $input['puxada_cm'] ?? null,
            'colunas' => isset($input['colunas']) && (int) $input['colunas'] >= 1
                ? (int) $input['colunas']
                : null,
            'formato_faca' => $input['formato_faca'] ?? null,
            'faca_nova' => $facaNova,
            'facas' => $facas,
            'faca_colunas_mapa' => $input['faca_colunas_mapa'] ?? null,
            'faca_posicao' => $input['faca_posicao'] ?? null,
            'saida_etiqueta' => $input['saida_etiqueta'] ?? null,
            'faca_contorno_svg' => $input['faca_contorno_svg'] ?? null,
            'faca_diametro_cm' => $input['faca_diametro_cm'] ?? null,
            'faca_tamanho_raw' => $input['faca_tamanho_raw'] ?? null,
            'modelos' => isset($input['modelos']) ? (int) $input['modelos'] : null,
            'modelos_composicao' => $this->modelosComposicaoPublica($input, $token),
            'modelos_composicao_quantidades' => $this->modelosComposicaoQuantidadesPublica($input),
            'tipo_servico' => $input['tipo_servico'] ?? null,
            'descricao_servico' => $input['descricao_servico'] ?? null,
            'material_cliente' => isset($input['material_cliente']) ? (bool) $input['material_cliente'] : null,
            'unidade' => $input['unidade'] ?? null,
            'necessidade' => $input['necessidade'] ?? null,
            'produto_codigo' => $input['produto_codigo'] ?? null,
            'produto_descricao' => $input['produto_descricao'] ?? null,
        ];
    }

    /**
     * CONSOLIDADO: modo + texto. Frete não soma no total (ADR_ORC_FRETE_ESTIMADO).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $result
     * @param  list<array<string, mixed>>  $faixas
     * @return array{modo: string, texto: string, somavel: bool}
     */
    private function fretePublico(array $input, array $result, array $faixas): array
    {
        $snap = is_array($result['frete'] ?? null) ? $result['frete'] : [];
        $freteSvc = app(OrcamentoFreteEstimadoService::class);
        $modo = $freteSvc->normalizarModo($snap['modo'] ?? $input['modo_entrega'] ?? null);

        if ($modo === OrcamentoFreteEstimadoService::MODO_RETIRAR) {
            return [
                'modo' => OrcamentoFreteEstimadoService::MODO_RETIRAR,
                'texto' => 'Retirada no local',
                'somavel' => false,
            ];
        }

        $partes = [
            $modo === OrcamentoFreteEstimadoService::MODO_ENTREGA_TERCEIROS
                ? 'Entrega por terceiros'
                : 'Entrega própria',
        ];

        if ($modo === OrcamentoFreteEstimadoService::MODO_ENTREGA_TERCEIROS) {
            $modFrete = $snap['mod_frete'] ?? $input['mod_frete'] ?? null;
            $modNorm = $freteSvc->normalizarModFreteTerceiros($modFrete);
            $modLabel = $freteSvc->modFreteLabel($modNorm);
            if ($modLabel !== null) {
                $partes[] = $modLabel;
            }
            $nome = trim((string) ($snap['transportador_nome'] ?? $input['transportador_nome'] ?? ''));
            $partes[] = $nome !== '' ? $nome : 'transportadora a definir';
        }

        $valor = null;
        foreach ($faixas as $fx) {
            if (($fx['valor_frete'] ?? null) !== null && $fx['valor_frete'] !== '') {
                $valor = $fx['valor_frete'];
                break;
            }
        }
        if ($valor === null && ($snap['valor_informado'] ?? null) !== null && $snap['valor_informado'] !== '') {
            $valor = $snap['valor_informado'];
        }

        if ($valor !== null && is_numeric($valor)) {
            $n = (float) $valor;
            if ($n <= 0) {
                $partes[] = 'sem cobrança de frete';
            } else {
                $partes[] = 'frete R$ '.number_format($n, 2, ',', '.');
            }
        } else {
            $partes[] = 'frete a definir';
        }

        return [
            'modo' => $modo,
            'texto' => implode(' · ', $partes),
            'somavel' => false,
            'mod_frete' => $modo === OrcamentoFreteEstimadoService::MODO_ENTREGA_TERCEIROS
                ? $freteSvc->normalizarModFreteTerceiros($snap['mod_frete'] ?? $input['mod_frete'] ?? null)
                : null,
            'transportador_nome' => $modo === OrcamentoFreteEstimadoService::MODO_ENTREGA_TERCEIROS
                ? (trim((string) ($snap['transportador_nome'] ?? $input['transportador_nome'] ?? '')) ?: null)
                : null,
        ];
    }

    private function mesmoNomeComercial(?string $a, ?string $b): bool
    {
        $na = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $a)));
        $nb = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $b)));

        return $na !== '' && $na === $nb;
    }

    private function nullIfEmptySnap(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }

    /**
     * Parcelas que o financeiro vai executar — mesma fonte do FAT (sem valor).
     *
     * @return list<array{parcela: int, dias: int, peso_pct: string, rotulo: string, sinal: bool}>|null
     */
    private function condicaoParcelasPreview(?string $condicao): ?array
    {
        if ($condicao === null || trim($condicao) === '') {
            return null;
        }
        $prev = (new CondicaoPagamentoParser)->preview($condicao);
        if (! $prev['reconhecida'] || $prev['parcelas'] === []) {
            return null;
        }

        return $prev['parcelas'];
    }

    /**
     * URL pública da prova de arte — só http(s); nunca proxy/embed no ERP.
     *
     * @param  array<string, mixed>  $input
     */
    private function urlArtePublica(array $input): ?string
    {
        return UrlArtePublica::normalize($input['url_arte'] ?? null);
    }

    /**
     * Composição de artes para a proposta ao cliente (só linhas com nome).
     *
     * @param  array<string, mixed>  $input
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas: list<string>}>|null
     */
    private function modelosComposicaoPublica(array $input, ?string $token = null): ?array
    {
        $raw = $input['modelos_composicao'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $artes = app(\App\Services\Comercial\OrcArteModeloService::class);
        $out = [];
        foreach (array_values($raw) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $nome = trim((string) ($row['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $arteRef = \App\Support\ArteModeloUrl::normalize($row['arte_url'] ?? null);
            $out[] = [
                'ordem' => (int) ($row['ordem'] ?? $i + 1),
                'nome' => $nome,
                'percentual' => round((float) ($row['percentual'] ?? 0), 4),
                'valor_arte' => round(max(0.0, (float) ($row['valor_arte'] ?? 0)), 2),
                'arte_url' => $artes->dtoArteUrl($arteRef, $token),
                'tintas' => \App\Support\ModelosComposicao::normalizeTintas($row['tintas'] ?? []),
                'decisao' => ModelosComposicao::normalizarDecisao($row['decisao'] ?? null),
                'decidido_em' => ($quando = trim((string) ($row['decidido_em'] ?? ''))) !== '' ? $quando : null,
            ];
        }

        return $out === [] ? null : $out;
    }

    /**
     * Matriz de quantidades por faixa (proposta / espelho comercial).
     *
     * @param  array<string, mixed>  $input
     * @return list<list<int>>|null
     */
    private function modelosComposicaoQuantidadesPublica(array $input): ?array
    {
        $raw = $input['modelos_composicao_quantidades'] ?? null;
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $out = [];
        foreach (array_values($raw) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[] = array_map(static fn ($q) => max(0, (int) floor((float) $q)), array_values($row));
        }

        return $out === [] ? null : $out;
    }

    /**
     * Identidade comercial do cliente (PAR) na proposta / ficha-cliente.
     * Espelho do detalhe PED — sem IE/IBGE/crédito (só o que o documento comercial precisa).
     *
     * @return array<string, mixed>|null
     */
    private function clienteComercialOut(Orcamento $orcamento): ?array
    {
        $par = $orcamento->relationLoaded('parceiro') ? $orcamento->parceiro : null;
        if ($par === null && $orcamento->parceiro_id) {
            $orcamento->loadMissing('parceiro');
            $par = $orcamento->parceiro;
        }
        if ($par === null) {
            $nome = trim((string) ($orcamento->cliente_nome ?? ''));

            return $nome !== ''
                ? [
                    'razao_social' => $nome,
                    'nome_fantasia' => null,
                    'codigo' => null,
                    'cnpj_cpf' => null,
                    'email' => null,
                    'telefone' => null,
                    'whatsapp' => null,
                    'logradouro' => null,
                    'numero' => null,
                    'complemento' => null,
                    'bairro' => null,
                    'municipio' => null,
                    'uf' => null,
                    'cep' => null,
                ]
                : null;
        }

        return [
            'id' => (int) $par->id,
            'codigo' => $par->codigo,
            'razao_social' => $par->razao_social ?: $orcamento->cliente_nome,
            'nome_fantasia' => $par->nome_fantasia,
            'cnpj_cpf' => $par->cnpj_cpf,
            'email' => $par->email,
            'telefone' => $par->telefone,
            'whatsapp' => $par->whatsapp,
            'logradouro' => $par->logradouro,
            'numero' => $par->numero,
            'complemento' => $par->complemento,
            'bairro' => $par->bairro,
            'municipio' => $par->municipio,
            'uf' => $par->uf,
            'cep' => $par->cep,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dtoPagamentoPublico(Orcamento $orcamento, OrcamentoLinkAprovacao $link): array
    {
        $empresa = $orcamento->empresa;
        $adi = $this->adiantamento->dtoPublico($orcamento);

        return [
            'modo' => 'pagamento',
            'codigo' => $orcamento->codigo,
            'versao' => $orcamento->versao,
            'status' => $orcamento->status,
            'vencido' => false,
            'disponivel' => false,
            'financeiro_status' => $orcamento->financeiro_status,
            'expira_em' => $link->expira_em?->toIso8601String(),
            'cliente_nome' => $orcamento->cliente_nome,
            'empresa' => [
                'nome_fantasia' => $empresa?->nome_fantasia,
                'razao_social' => $empresa?->razao_social,
                'cnpj' => $empresa?->cnpj,
                'telefone' => $empresa?->telefone,
                'email' => $empresa?->email,
                'municipio' => $empresa?->municipio,
                'uf' => $empresa?->uf,
            ],
            'adiantamento' => $adi,
            'mensagem' => ($adi['pago'] ?? false)
                ? 'Pagamento confirmado. Orçamento aprovado.'
                : 'Proposta aceita. Conclua o pagamento do PIX abaixo — o orçamento fica aguardando pagamento até a confirmação.',
            'status_exibicao' => ($adi['pago'] ?? false) ? 'APROVADO' : 'AGUARDANDO_PAGAMENTO',
            'complemento_fiscal' => $this->complementoFiscal->dtoPublico($orcamento->parceiro),
        ];
    }

    /**
     * Pós-aceite sem reabrir a proposta: só o cartão de dados para a NF.
     *
     * @return array<string, mixed>
     */
    private function dtoComplementoPublico(Orcamento $orcamento, OrcamentoLinkAprovacao $link): array
    {
        $empresa = $orcamento->empresa;

        return [
            'modo' => 'complemento',
            'codigo' => $orcamento->codigo,
            'versao' => $orcamento->versao,
            'status' => $orcamento->status,
            'vencido' => false,
            'disponivel' => false,
            'financeiro_status' => $orcamento->financeiro_status,
            'expira_em' => $link->expira_em?->toIso8601String(),
            'cliente_nome' => $orcamento->cliente_nome,
            'empresa' => [
                'nome_fantasia' => $empresa?->nome_fantasia,
                'razao_social' => $empresa?->razao_social,
                'cnpj' => $empresa?->cnpj,
                'telefone' => $empresa?->telefone,
                'email' => $empresa?->email,
                'municipio' => $empresa?->municipio,
                'uf' => $empresa?->uf,
            ],
            'mensagem' => 'Proposta aprovada. Em breve a equipe dará andamento.',
            'status_exibicao' => Orcamento::STATUS_APROVADO,
            'complemento_fiscal' => $this->complementoFiscal->dtoPublico($orcamento->parceiro),
        ];
    }
}
