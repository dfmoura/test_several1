<?php

namespace App\Services\Fiscal;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\FaturamentoItem;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Services\Codigo\CodigoGenerator;
use App\Services\Estoque\EstoqueSaidaVendaService;
use App\Support\PadraoDecimal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Planeja e emite NF-e do FAT via SEFAZ + A1 (ADR_EMISSAO_NFE_SEFAZ_DIRETO).
 * HTTP só depois do FAT commit. Numeração no ERP. Focus legado não é chamado.
 * Local: stub se permitido na NF-e. NFS-e segue ADR_NFSE_NACIONAL_E_CAIXA (driver off permanece planejada).
 */
class EmissaoFiscalService
{
    public function __construct(
        private readonly FiscalHubResolver $hubs,
        private readonly FocusNfeClient $client,
        private readonly FiscalEmissorStub $stub,
        private readonly FiscalEmissorPolicy $emissorPolicy,
        private readonly FocusPayloadBuilder $payloads,
        private readonly EmissaoFiscalChecklist $checklist,
        private readonly CodigoGenerator $codigos,
        private readonly EstoqueSaidaVendaService $saidaVenda,
        private readonly \App\Services\Fiscal\Sefaz\NfeAutorizacaoService $nfeSefaz,
        private readonly \App\Services\Fiscal\Sefaz\NfeEventoService $nfeEventos,
        private readonly \App\Services\Fiscal\Nfse\NfseEmissaoService $nfse,
        private readonly \App\Services\Fiscal\Nfse\NfseCancelamentoService $nfseCancelamento,
        private readonly PerfilFiscalResolver $perfilFiscal,
        private readonly NfeIcmsSaidaCalculo $icmsCalculo,
        private readonly NfeIpiSaida $ipiSaida,
        private readonly NfePisCofinsSaida $pisCofins,
        private readonly XmlFiscalAcervo $acervoXml,
    ) {}

    public function checklist(): EmissaoFiscalChecklist
    {
        return $this->checklist;
    }

    /**
     * Cria documentos PLANEJADO na mesma transação do FAT.
     * Já grava o JSON Focus (prévia) — sem POST, sem chave/número.
     */
    public function planejar(Empresa $empresa, Faturamento $fat): void
    {
        $fat->loadMissing([
            'itens.pedidoItem.produtoPa',
            'itens.pedidoItem.ordensProducao',
            'pedido',
            'parceiro',
            'titulos',
            'empresa',
        ]);

        try {
            $grupos = $this->agruparItens($fat);
        } catch (ValidationException $e) {
            // Divergência de modelos é só fiscal: FAT/TIT/COB já podem ter cobrado no banco.
            // Não rebentar a transação do faturar — DFS em ERRO até o fecho bater.
            $msgs = $e->errors()['nfe_modelos'] ?? [];
            if ($msgs === []) {
                throw $e;
            }
            $this->planejarNfeErroModelos($empresa, $fat, implode(' ', $msgs));
            $this->sincronizarNfStatus($fat);

            return;
        }

        foreach ($grupos as $tipo => $itens) {
            if ($itens === []) {
                continue;
            }
            $existe = DocumentoFiscalSaida::query()
                ->where('faturamento_id', $fat->id)
                ->where('tipo', $tipo)
                ->exists();
            if ($existe) {
                continue;
            }

            $valor = '0.00';
            foreach ($itens as $i) {
                $valor = bcadd($valor, (string) $i['valor'], PadraoDecimal::SCALE_MONEY);
            }
            $valor = PadraoDecimal::roundHalfUp($valor, PadraoDecimal::SCALE_MONEY);
            $descontoFat = PadraoDecimal::roundHalfUp(
                (string) ($fat->valor_desconto ?? '0'),
                PadraoDecimal::SCALE_MONEY
            );
            if (bccomp($descontoFat, '0', PadraoDecimal::SCALE_MONEY) > 0) {
                $brutoFat = PadraoDecimal::roundHalfUp((string) $fat->valor_bruto, PadraoDecimal::SCALE_MONEY);
                $parcela = \App\Support\DescontoDocumento::parcelaSobreBase($descontoFat, $valor, $brutoFat);
                $valor = PadraoDecimal::roundHalfUp(
                    bcsub($valor, $parcela, PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );
            }

            $ano = (int) now()->year;
            $ref = $this->ref($empresa, $fat, $tipo);
            $doc = DocumentoFiscalSaida::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $this->codigos->nextCode($empresa->id, 'DFS-'.$ano, 5),
                'faturamento_id' => $fat->id,
                'pedido_id' => $fat->pedido_id,
                'parceiro_id' => $fat->parceiro_id,
                'tipo' => $tipo,
                'modelo' => $tipo === DocumentoFiscalSaida::TIPO_NFSE
                    ? DocumentoFiscalSaida::MODELO_NFSE
                    : DocumentoFiscalSaida::MODELO_NFE,
                'status' => DocumentoFiscalSaida::STATUS_PLANEJADO,
                'ref' => $ref,
                'valor' => $valor,
                'criado_por' => Auth::id(),
            ]);
            $this->persistirPrevista($empresa, $fat, $doc);
        }

        $this->sincronizarNfStatus($fat);
    }

    /**
     * FAT commitável; NF-e fica ERRO até quantidades por modelo baterem com o faturável.
     */
    private function planejarNfeErroModelos(Empresa $empresa, Faturamento $fat, string $mensagem): void
    {
        $precisaNfe = false;
        $valor = '0.00';
        foreach ($fat->itens as $i) {
            $fam = $i->familia_fiscal ?: $i->pedidoItem?->familia_fiscal;
            if (FiscalSaidaDefaults::tipoDeFamilia($fam) !== 'NFE') {
                continue;
            }
            if (FaturamentoItem::eLinhaDeSetup((string) $i->descricao)) {
                continue;
            }
            $precisaNfe = true;
            $valor = bcadd($valor, (string) $i->valor, PadraoDecimal::SCALE_MONEY);
        }
        if (! $precisaNfe) {
            return;
        }
        $existe = DocumentoFiscalSaida::query()
            ->where('faturamento_id', $fat->id)
            ->where('tipo', DocumentoFiscalSaida::TIPO_NFE)
            ->exists();
        if ($existe) {
            return;
        }

        $ano = (int) now()->year;
        DocumentoFiscalSaida::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => $this->codigos->nextCode($empresa->id, 'DFS-'.$ano, 5),
            'faturamento_id' => $fat->id,
            'pedido_id' => $fat->pedido_id,
            'parceiro_id' => $fat->parceiro_id,
            'tipo' => DocumentoFiscalSaida::TIPO_NFE,
            'modelo' => DocumentoFiscalSaida::MODELO_NFE,
            'status' => DocumentoFiscalSaida::STATUS_ERRO,
            'ref' => $this->ref($empresa, $fat, DocumentoFiscalSaida::TIPO_NFE),
            'valor' => PadraoDecimal::roundHalfUp($valor, PadraoDecimal::SCALE_MONEY),
            'mensagem' => mb_substr($mensagem, 0, 500),
            'criado_por' => Auth::id(),
        ]);
    }

    /**
     * POST Focus se o hub estiver habilitado e o checklist passar.
     * Nunca lança para o faturamento — registra ERRO no documento.
     */
    public function emitirSeApto(Empresa $empresa, Faturamento $fat): void
    {
        try {
            $this->emitir($empresa, $fat, false);
        } catch (Throwable $e) {
            Log::warning('Emissão fiscal falhou após FAT', [
                'faturamento_id' => $fat->id,
                'empresa_id' => $empresa->id,
                'erro' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function emitir(Empresa $empresa, Faturamento $fat, bool $forcar = true): array
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['itens.pedidoItem.produtoPa', 'pedido.parceiro', 'parceiro', 'titulos', 'documentosFiscais']);

        if ($fat->documentosFiscais->isEmpty()) {
            $this->planejar($empresa, $fat);
            $fat->load('documentosFiscais');
        }

        $check = $this->checklist->paraFaturamento($empresa, $fat);
        $sefazApto = (bool) ($check['sefaz']['apto'] ?? false);
        $stubAtivo = $this->emissorPolicy->ativoNaAusenciaDoSefaz($sefazApto);

        foreach ($fat->documentosFiscais as $doc) {
            if ($doc->status === DocumentoFiscalSaida::STATUS_CANCELADO) {
                continue;
            }
            if ($doc->eOficial()) {
                continue;
            }
            if ($doc->tipo === DocumentoFiscalSaida::TIPO_NFSE) {
                if ($this->nfse->driver() === 'off' && $stubAtivo) {
                    $cadastro = $check['pendencias_cadastro'] ?? [];
                    if ($cadastro !== []) {
                        $doc->mensagem = implode(' ', $cadastro);
                        $doc->save();

                        continue;
                    }
                    $this->autorizarStub($empresa, $fat, $doc);

                    continue;
                }
                $this->emitirNfse($empresa, $fat, $doc);

                continue;
            }
            if ($doc->eSimulado() && ! $sefazApto) {
                continue;
            }
            if ($doc->status === DocumentoFiscalSaida::STATUS_PROCESSANDO && ! $forcar) {
                continue;
            }
            if (! $doc->podeEnviar() && $doc->status !== DocumentoFiscalSaida::STATUS_PROCESSANDO) {
                continue;
            }

            if ($sefazApto) {
                $cadastro = $check['pendencias_cadastro'] ?? [];
                $estoque = array_values(array_filter(
                    $check['pendencias'] ?? [],
                    fn ($p) => str_contains((string) $p, 'Estoque') || str_contains((string) $p, 'inventário') || str_contains((string) $p, 'Inventário')
                ));
                // Bloqueia POST se cadastro ou estoque; outras pendências de NFS-e não afetam NFE
                if ($cadastro !== [] || $estoque !== []) {
                    $doc->mensagem = implode(' ', array_merge($cadastro, $estoque));
                    $doc->save();

                    continue;
                }
                $this->enviarDocumentoSefaz($empresa, $fat, $doc);

                continue;
            }

            if ($stubAtivo) {
                $cadastro = $check['pendencias_cadastro'] ?? [];
                if ($cadastro !== []) {
                    $doc->mensagem = implode(' ', $cadastro);
                    $doc->save();

                    continue;
                }
                $this->autorizarStub($empresa, $fat, $doc);

                continue;
            }

            $doc->mensagem = implode(' ', $check['pendencias'] ?: ['Canal SEFAZ/A1 não apto e stub indisponível.']);
            $doc->save();
        }

        $this->sincronizarNfStatus($fat);

        return $this->documentosOut($fat->fresh(['documentosFiscais']));
    }

    /**
     * @return array<string, mixed>
     */
    public function consultar(Empresa $empresa, Faturamento $fat): array
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['documentosFiscais']);

        foreach ($fat->documentosFiscais as $doc) {
            if ($doc->tipo !== DocumentoFiscalSaida::TIPO_NFE) {
                continue;
            }
            if (! in_array($doc->status, [
                DocumentoFiscalSaida::STATUS_PROCESSANDO,
                DocumentoFiscalSaida::STATUS_ERRO,
            ], true)) {
                continue;
            }
            if ($doc->eSimulado()) {
                continue;
            }
            if (! $this->nfeSefaz->sefazDisponivel()) {
                continue;
            }
            $resultado = $this->nfeSefaz->consultarProcessando($empresa, $doc);
            $this->aplicarResultado($doc, $resultado, null, $empresa, $fat);
        }

        $this->sincronizarNfStatus($fat);

        return $this->documentosOut($fat->fresh(['documentosFiscais']));
    }

    /**
     * Cancelamento SEFAZ (110111) + estorno SAIDA_VENDA.
     *
     * @return array<string, mixed>
     */
    public function cancelarNfe(Empresa $empresa, Faturamento $fat, string $justificativa): array
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['documentosFiscais']);
        $doc = $fat->documentosFiscais->first(
            fn (DocumentoFiscalSaida $d) => $d->tipo === DocumentoFiscalSaida::TIPO_NFE && $d->eOficial()
        );
        if ($doc === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'documento' => ['Não há NF-e oficial autorizada para cancelar.'],
            ]);
        }

        $out = $this->nfeEventos->cancelar($empresa, $doc, $justificativa);
        $resultado = $out['resultado'];
        if (($resultado['status'] ?? '') === 'cancelado' || ($resultado['status_focus'] ?? '') === 'cancelado') {
            $doc->status = DocumentoFiscalSaida::STATUS_CANCELADO;
            $doc->mensagem = mb_substr((string) ($resultado['mensagem'] ?? 'Cancelada na SEFAZ'), 0, 500);
            $doc->response_json = array_merge(
                is_array($doc->response_json) ? $doc->response_json : [],
                ['cancelamento' => $resultado]
            );
            $doc->save();
            $this->saidaVenda->estornaSeHouver($empresa, $doc);
            $fat->nf_status = Faturamento::NF_CANCELADA;
            $fat->save();
        }

        return [
            'documentos' => $this->documentosOut($fat->fresh(['documentosFiscais'])),
            'evento' => $out['evento'],
        ];
    }

    /**
     * Cancelamento SEFIN (e101101). Não baixa nem devolve estoque.
     *
     * @return array<string, mixed>
     */
    public function cancelarNfse(Empresa $empresa, Faturamento $fat, string $motivo, string $codigo): array
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['documentosFiscais']);
        $doc = $fat->documentosFiscais->first(
            fn (DocumentoFiscalSaida $d) => $this->nfseCancelamento->elegivel($d)
        );
        if (! $doc instanceof DocumentoFiscalSaida) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'documento' => ['Não há NFS-e autorizada na SEFIN para cancelar.'],
            ]);
        }

        try {
            $resultado = $this->nfseCancelamento->cancelar($empresa, $doc, $motivo, $codigo);
        } catch (\RuntimeException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'motivo' => [$e->getMessage()],
            ]);
        }
        if ($resultado['ok']) {
            $doc->status = DocumentoFiscalSaida::STATUS_CANCELADO;
            $doc->mensagem = $resultado['mensagem'];
            $doc->response_json = array_merge(
                is_array($doc->response_json) ? $doc->response_json : [],
                ['cancelamento' => [
                    'tipo' => 'e101101',
                    'sequencial' => $resultado['sequencial'],
                    'mensagem' => $resultado['mensagem'],
                ]]
            );
            $doc->save();
            $fat->nf_status = Faturamento::NF_CANCELADA;
            $fat->save();
        } else {
            $doc->mensagem = $resultado['mensagem'];
            $doc->save();
        }

        return [
            'documentos' => $this->documentosOut($fat->fresh(['documentosFiscais'])),
            'evento' => $resultado,
        ];
    }

    /**
     * Carta de correção (110110).
     *
     * @return array<string, mixed>
     */
    public function cartaCorrecao(Empresa $empresa, Faturamento $fat, string $texto, ?int $nSeq = null): array
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['documentosFiscais']);
        $doc = $fat->documentosFiscais->first(
            fn (DocumentoFiscalSaida $d) => $d->tipo === DocumentoFiscalSaida::TIPO_NFE && $d->eOficial()
        );
        if ($doc === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'documento' => ['Não há NF-e oficial autorizada para carta de correção.'],
            ]);
        }

        $out = $this->nfeEventos->cartaCorrecao($empresa, $doc, $texto, $nSeq);

        return [
            'documentos' => $this->documentosOut($fat->fresh(['documentosFiscais'])),
            'evento' => $out['evento'],
        ];
    }

    public function cancelarPlanejados(Faturamento $fat): void
    {
        DocumentoFiscalSaida::query()
            ->where('faturamento_id', $fat->id)
            ->where(function ($q) {
                $q->whereIn('status', [
                    DocumentoFiscalSaida::STATUS_PLANEJADO,
                    DocumentoFiscalSaida::STATUS_ERRO,
                    DocumentoFiscalSaida::STATUS_REJEITADO,
                ])->orWhere(function ($q2) {
                    $q2->where('status', DocumentoFiscalSaida::STATUS_AUTORIZADO)
                        ->where('autorizacao_origem', DocumentoFiscalSaida::ORIGEM_STUB);
                });
            })
            ->update([
                'status' => DocumentoFiscalSaida::STATUS_CANCELADO,
                'mensagem' => 'Cancelado com o estorno do faturamento.',
            ]);
    }

    public function sincronizarNfStatus(Faturamento $fat): void
    {
        $docs = DocumentoFiscalSaida::query()
            ->where('faturamento_id', $fat->id)
            ->where('status', '!=', DocumentoFiscalSaida::STATUS_CANCELADO)
            ->get();

        $nf = Faturamento::NF_PENDENTE;
        if ($docs->isNotEmpty()) {
            if ($docs->contains(fn ($d) => $d->status === DocumentoFiscalSaida::STATUS_PROCESSANDO)
                || ($docs->contains(fn ($d) => $d->status === DocumentoFiscalSaida::STATUS_AUTORIZADO)
                    && $docs->contains(fn ($d) => $d->status !== DocumentoFiscalSaida::STATUS_AUTORIZADO))) {
                $nf = Faturamento::NF_PROCESSANDO;
            } elseif ($docs->every(fn ($d) => $d->status === DocumentoFiscalSaida::STATUS_AUTORIZADO)) {
                $nf = Faturamento::NF_AUTORIZADA;
            } elseif ($docs->contains(fn ($d) => $d->status === DocumentoFiscalSaida::STATUS_REJEITADO)
                && ! $docs->contains(fn ($d) => in_array($d->status, [
                    DocumentoFiscalSaida::STATUS_AUTORIZADO,
                    DocumentoFiscalSaida::STATUS_PROCESSANDO,
                ], true))) {
                $nf = Faturamento::NF_REJEITADA;
            }
        }

        if ($fat->nf_status !== $nf) {
            $fat->nf_status = $nf;
            $fat->save();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function documentosOut(?Faturamento $fat): array
    {
        if ($fat === null) {
            return [];
        }
        $fat->loadMissing(['documentosFiscais.saidaEstoque.itens.produto', 'empresa', 'parceiro', 'itens.pedidoItem.produtoPa', 'titulos']);
        // show() projeta pedido:id,codigo,status. A prévia precisa do snapshot inteiro (m², frete).
        if ($fat->pedido_id) {
            $fat->unsetRelation('pedido');
            $fat->load('pedido.parceiro');
        }
        $empresa = $fat->empresa;
        if ($empresa instanceof Empresa) {
            foreach ($fat->documentosFiscais as $d) {
                $this->garantirPrevista($empresa, $fat, $d);
            }
        }

        return $fat->documentosFiscais->map(fn (DocumentoFiscalSaida $d) => $this->documentoOut($d, $fat))->all();
    }

    /**
     * Stream do nfeProc já guardado na autorização — sem remontar XML nem falar com SEFAZ.
     * Espelha o download da NF-e de entrada (cofre / response_json.xml_nfe).
     */
    public function downloadXmlNfe(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): StreamedResponse
    {
        $this->assertEmpresa($empresa, $fat);
        if ($doc->empresa_id !== $empresa->id || (int) $doc->faturamento_id !== (int) $fat->id) {
            abort(404);
        }

        $xml = $doc->xmlNfe();
        if ($xml === null) {
            throw ValidationException::withMessages([
                'xml' => ['Esta NF-e não tem XML oficial armazenado.'],
            ]);
        }

        $chave = preg_replace('/\D/', '', (string) ($doc->chave ?? '')) ?: null;
        $filename = $chave !== null && strlen($chave) === 44
            ? 'NFe-'.$chave.'.xml'
            : 'NFe-'.$doc->codigo.'.xml';

        return response()->streamDownload(
            static function () use ($xml): void {
                echo $xml;
            },
            $filename,
            ['Content-Type' => 'application/xml; charset=utf-8']
        );
    }

    /**
     * @param  array{hub: \App\Models\FiscalHub, ambiente: string, base_url: string, token: string, provedor: string}  $runtime
     * @deprecated Focus — mantido só para compat; não chamado no caminho NF-e.
     */
    private function enviarDocumento(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc, array $runtime): void
    {
        $this->enviarDocumentoSefaz($empresa, $fat, $doc);
    }

    private function emitirNfse(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): void
    {
        try {
            $resultado = $this->nfse->emitir($empresa, $fat, $doc);
        } catch (Throwable $e) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
            $doc->mensagem = mb_substr($e->getMessage(), 0, 500);
            $doc->fiscal_hub_id = null;
            $doc->save();
            Log::warning('Emissão NFS-e falhou', [
                'faturamento_id' => $fat->id,
                'documento_id' => $doc->id,
                'erro' => $e->getMessage(),
            ]);

            return;
        }

        if ($resultado === null) {
            return;
        }

        $this->aplicarResultado($doc->fresh() ?? $doc, $resultado, null, $empresa, $fat);
    }

    private function enviarDocumentoSefaz(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): void
    {
        $parceiro = $fat->parceiro ?? $fat->pedido?->parceiro;
        if ($parceiro === null) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
            $doc->mensagem = 'Faturamento sem destinatário.';
            $doc->save();

            return;
        }

        try {
            $resultado = $this->nfeSefaz->emitir($empresa, $fat, $doc, $parceiro);
            $this->aplicarResultado($doc->fresh(), $resultado, null, $empresa, $fat);
        } catch (Throwable $e) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
            $doc->mensagem = mb_substr($e->getMessage(), 0, 500);
            $doc->fiscal_hub_id = null;
            $doc->save();
            Log::warning('Emissão SEFAZ NF-e falhou', [
                'faturamento_id' => $fat->id,
                'documento_id' => $doc->id,
                'erro' => $e->getMessage(),
            ]);
        }
    }

    private function autorizarStub(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): void
    {
        $parceiro = $fat->parceiro ?? $fat->pedido?->parceiro;
        if ($parceiro === null) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
            $doc->mensagem = 'Faturamento sem destinatário.';
            $doc->save();

            return;
        }

        $built = $this->montarPayload($empresa, $fat, $doc, $parceiro);
        if ($built === null) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
            $doc->mensagem = 'Não foi possível montar o payload fiscal.';
            $doc->save();

            return;
        }

        $doc->payload_json = $built['payload'];
        $doc->fiscal_hub_id = null;
        $doc->ambiente = 'local';
        $doc->enviado_em = now();
        $doc->save();

        $this->aplicarResultado($doc, $this->stub->autorizar($empresa, $doc), null, $empresa, $fat);
    }

    /**
     * @param  array<string, mixed>  $resultado
     * @param  array{hub: \App\Models\FiscalHub, ambiente: string}|null  $runtime
     */
    private function aplicarResultado(
        DocumentoFiscalSaida $doc,
        array $resultado,
        ?array $runtime,
        Empresa $empresa,
        Faturamento $fat
    ): void {
        $focus = (string) ($resultado['status_focus'] ?? '');
        $doc->response_json = $resultado['body'] ?? null;
        $doc->mensagem = mb_substr((string) ($resultado['mensagem'] ?? ''), 0, 500);
        if (! empty($resultado['chave'])) {
            $doc->chave = (string) $resultado['chave'];
        }
        if (! empty($resultado['numero']) && ctype_digit((string) $resultado['numero'])) {
            $doc->numero = (int) $resultado['numero'];
        }
        if (! empty($resultado['serie']) && ctype_digit((string) $resultado['serie'])) {
            $doc->serie = (int) $resultado['serie'];
        }
        if (! empty($resultado['protocolo'])) {
            $doc->protocolo = (string) $resultado['protocolo'];
        }
        if (! empty($resultado['numero_dps'])) {
            $pj = is_array($doc->payload_json) ? $doc->payload_json : [];
            $pj['_n_dps'] = (string) $resultado['numero_dps'];
            $doc->payload_json = $pj;
        }
        if ($runtime !== null) {
            $doc->fiscal_hub_id = $runtime['hub']->id;
            $doc->ambiente = $runtime['ambiente'];
        }

        $origem = strtoupper((string) ($resultado['origem'] ?? ''));
        if ($origem === DocumentoFiscalSaida::ORIGEM_STUB) {
            $doc->autorizacao_origem = DocumentoFiscalSaida::ORIGEM_STUB;
            $doc->ambiente = 'local';
            $doc->fiscal_hub_id = null;
        } elseif ($origem === DocumentoFiscalSaida::ORIGEM_SEFIN) {
            $doc->autorizacao_origem = DocumentoFiscalSaida::ORIGEM_SEFIN;
            $doc->fiscal_hub_id = null;
        } elseif ($focus === 'autorizado' || $origem === DocumentoFiscalSaida::ORIGEM_SEFAZ || $origem === 'SEFAZ') {
            $doc->autorizacao_origem = DocumentoFiscalSaida::ORIGEM_SEFAZ;
            $doc->fiscal_hub_id = null;
        } elseif ($origem === DocumentoFiscalSaida::ORIGEM_FOCUS) {
            $doc->autorizacao_origem = DocumentoFiscalSaida::ORIGEM_FOCUS;
        }

        if (! empty($resultado['xml_nfe']) && is_array($doc->response_json)) {
            $doc->response_json = array_merge($doc->response_json, ['xml_nfe' => $resultado['xml_nfe']]);
        } elseif (! empty($resultado['xml_nfe'])) {
            $doc->response_json = array_merge(
                is_array($doc->response_json) ? $doc->response_json : [],
                ['xml_nfe' => $resultado['xml_nfe']]
            );
        }
        if (! empty($resultado['xml_nfe']) && is_string($resultado['xml_nfe'])) {
            $chaveXml = preg_replace('/\D/', '', (string) ($doc->chave ?? '')) ?: '';
            $this->acervoXml->guardarNfeSaida((int) $empresa->id, $chaveXml, $resultado['xml_nfe']);
        }

        // Não guardar XML assinado gigante no payload após decisão final
        if (is_array($doc->payload_json) && isset($doc->payload_json['_xml_assinado'])
            && in_array($focus, ['autorizado', 'cancelado', 'rejeitado'], true)) {
            $pj = $doc->payload_json;
            unset($pj['_xml_assinado']);
            $doc->payload_json = $pj;
        }

        if ($focus === 'autorizado') {
            $doc->status = DocumentoFiscalSaida::STATUS_AUTORIZADO;
            $doc->autorizado_em = now();
        } elseif ($focus === 'processando_autorizacao') {
            $doc->status = DocumentoFiscalSaida::STATUS_PROCESSANDO;
        } elseif ($focus === 'cancelado') {
            $doc->status = DocumentoFiscalSaida::STATUS_CANCELADO;
        } elseif (($resultado['http_status'] ?? 0) >= 500 || ($resultado['http_status'] ?? 0) === 0) {
            $doc->status = DocumentoFiscalSaida::STATUS_ERRO;
        } else {
            $doc->status = DocumentoFiscalSaida::STATUS_REJEITADO;
        }
        $doc->save();
        $this->saidaVenda->baixarSeOficial($empresa, $fat, $doc);
    }

    /**
     * @return array<string, mixed>
     */
    private function documentoOut(DocumentoFiscalSaida $d, Faturamento $fat): array
    {
        $payload = is_array($d->payload_json) ? $d->payload_json : [];

        return [
            'id' => $d->id,
            'codigo' => $d->codigo,
            'tipo' => $d->tipo,
            'modelo' => $d->modelo,
            'status' => $d->status,
            'autorizacao_origem' => $d->autorizacao_origem,
            'ambiente' => $d->ambiente,
            'ref' => $d->ref,
            'serie' => $d->serie,
            'numero' => $d->numero,
            'chave' => $d->chave,
            'protocolo' => $d->protocolo,
            'mensagem' => $d->mensagem,
            'valor' => (string) $d->valor,
            'enviado_em' => optional($d->enviado_em)?->toIso8601String(),
            'autorizado_em' => optional($d->autorizado_em)?->toIso8601String(),
            'saida_estoque' => $this->saidaVenda->movimentoOut($d),
            'xml_disponivel' => $d->temXmlNfe(),
            'previa' => $this->previaDe($d, $fat, $payload),
            'envio_hub' => $payload === [] ? null : $this->payloads->paraEnvio($payload),
        ];
    }

    private function garantirPrevista(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): void
    {
        if ($doc->eOficial() || $doc->eCanceladaOficial() || $doc->status === DocumentoFiscalSaida::STATUS_PROCESSANDO) {
            return;
        }
        if (! $doc->podeEnviar()) {
            return;
        }
        // Prévia rejeitada/planejada acompanha a descrição e os tributos atuais.
        $this->persistirPrevista($empresa, $fat, $doc);
    }

    private function persistirPrevista(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc): void
    {
        $parceiro = $fat->parceiro ?? $fat->pedido?->parceiro;
        if ($parceiro === null) {
            return;
        }
        $built = $this->montarPayload($empresa, $fat, $doc, $parceiro);
        if ($built === null) {
            return;
        }
        $doc->payload_json = $built['payload'];
        $doc->save();
    }

    /**
     * Regenera a prévia Focus dos documentos ainda editáveis (após ajuste de transporte).
     */
    public function rebuildPrevistas(Empresa $empresa, Faturamento $fat): void
    {
        $this->assertEmpresa($empresa, $fat);
        $fat->loadMissing(['documentosFiscais', 'parceiro', 'pedido.parceiro', 'itens.pedidoItem.produtoPa', 'titulos', 'transportador']);
        foreach ($fat->documentosFiscais as $doc) {
            if ($doc->status === DocumentoFiscalSaida::STATUS_CANCELADO) {
                continue;
            }
            if ($doc->eOficial() || $doc->status === DocumentoFiscalSaida::STATUS_PROCESSANDO) {
                continue;
            }
            if ($doc->tipo !== DocumentoFiscalSaida::TIPO_NFE) {
                continue;
            }
            $this->persistirPrevista($empresa, $fat, $doc);
        }
    }

    /**
     * @return array{payload: array<string, mixed>, http: array<string, mixed>}|null
     */
    private function montarPayload(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc, Parceiro $parceiro): ?array
    {
        $itens = $this->itensDoTipo($fat, $doc->tipo);
        if ($itens === []) {
            return null;
        }

        return $doc->tipo === DocumentoFiscalSaida::TIPO_NFSE
            ? $this->payloads->nfse($empresa, $parceiro, $fat, $itens, (string) $doc->ref)
            : $this->payloads->nfe($empresa, $parceiro, $fat, $itens, (string) $doc->ref);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function previaDe(DocumentoFiscalSaida $d, Faturamento $fat, array $payload): array
    {
        $oficial = $d->eOficial();
        $simulada = $d->eSimulado();
        $canceladaOficial = $d->eCanceladaOficial() || $d->eCanceladaNfse();
        $canceladaNfse = $d->tipo === DocumentoFiscalSaida::TIPO_NFSE
            && $d->status === DocumentoFiscalSaida::STATUS_CANCELADO;
        $cancelada = $canceladaOficial || $canceladaNfse;
        // Layout cheio (chave/número) só com autorização ou cancelamento oficial. A marca CANCELADA é à parte.
        $layoutOficial = $oficial || $canceladaOficial;
        $comNumeracao = $d->temNumeracaoFiscal();
        $nfse = $d->tipo === DocumentoFiscalSaida::TIPO_NFSE;
        $empresa = $fat->empresa;
        $parceiro = $fat->parceiro ?? $fat->pedido?->parceiro;

        if ($nfse) {
            $motivo = trim((string) $d->mensagem);
            if ($d->eCanceladaNfse()) {
                $aviso = 'NFS-e cancelada na SEFIN Nacional. A chave permanece para consulta. Este documento não vale como nota autorizada.';
            } elseif ($canceladaNfse) {
                $aviso = 'NFS-e cancelada. Este documento não vale como nota autorizada.';
            } elseif ($this->danfseLayoutOficial($d)) {
                $aviso = 'NFS-e autorizada na SEFIN Nacional. DANFSe no padrão nacional.';
            } elseif ($simulada || $this->danfseEnsaio($d)) {
                $aviso = 'DANFSe de teste — sem SEFIN e sem valor fiscal. O desenho segue o padrão nacional.';
            } else {
                $aviso = $motivo !== ''
                    ? 'Prévia — '.$motivo
                    : 'Prévia do DANFSe — a SEFIN só recebe com certificado A1 em homologação ou produção.';
            }
        } elseif ($cancelada) {
            $aviso = 'NF-e cancelada na SEFAZ. DANFE auxiliar com a mesma chave — consulte autenticidade no portal nacional.';
        } elseif ($oficial) {
            $aviso = 'Nota autorizada na SEFAZ via certificado A1 da empresa. Numeração e chave oficiais.';
        } elseif ($simulada) {
            $aviso = 'Autorização de teste — sem SEFAZ e sem valor fiscal. Em homolog/produção a emissão usa o A1 da empresa.';
        } else {
            $motivo = trim((string) $d->mensagem);
            $aviso = $motivo !== ''
                ? 'Prévia — '.$motivo
                : 'Prévia — cadastro do destinatário ou emitente incompleto. A1 da empresa já está no cofre; a SEFAZ só recebe depois do checklist.';
        }

        $destNome = (string) ($payload['nome_destinatario'] ?? $payload['nome_tomador'] ?? $parceiro?->razao_social ?? '');
        $destDoc = (string) ($payload['cnpj_destinatario'] ?? $payload['cpf_destinatario'] ?? $payload['cnpj_tomador'] ?? $payload['cpf_tomador'] ?? '');
        $destMun = (string) ($payload['municipio_destinatario'] ?? '');
        $destUf = (string) ($payload['uf_destinatario'] ?? $payload['uf_tomador'] ?? '');
        $destEnd = trim(implode(', ', array_filter([
            (string) ($payload['logradouro_destinatario'] ?? $payload['logradouro_tomador'] ?? ''),
            (string) ($payload['numero_destinatario'] ?? $payload['numero_tomador'] ?? ''),
            (string) ($payload['bairro_destinatario'] ?? $payload['bairro_tomador'] ?? ''),
        ])));

        $itens = [];
        if ($nfse) {
            $itens[] = [
                'numero' => 1,
                'codigo' => null,
                'descricao' => (string) ($payload['descricao_servico'] ?? ''),
                'ncm' => (string) ($payload['codigo_nbs'] ?? ''),
                'cfop' => (string) ($payload['codigo_tributacao_nacional_iss'] ?? ''),
                'unidade' => 'UN',
                'quantidade' => '1',
                'valor_unitario' => (string) ($payload['valor_servico'] ?? $d->valor),
                'valor' => (string) ($payload['valor_servico'] ?? $d->valor),
            ];
        } else {
            $ufEmp = strtoupper(trim((string) ($empresa?->uf ?? '')));
            $ufDest = strtoupper(trim((string) ($destUf !== '' ? $destUf : ($parceiro?->uf ?? ''))));
            foreach (($payload['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $infAdProd = trim((string) ($item['informacoes_adicionais_produto'] ?? ''));
                $vBruto = PadraoDecimal::roundHalfUp((string) ($item['valor_bruto'] ?? '0'), PadraoDecimal::SCALE_MONEY);
                $vDesc = PadraoDecimal::roundHalfUp((string) ($item['valor_desconto'] ?? '0'), PadraoDecimal::SCALE_MONEY);
                $baseIbs = PadraoDecimal::roundHalfUp(
                    bcsub($vBruto, $vDesc, PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );
                $ibs = NfeIbsCbs::calcular($baseIbs);
                $produto = $this->produtoPreviaItem($empresa, $item);
                $familia = (string) ($item['familia_fiscal'] ?? $produto?->familia ?? 'PA-ETQ');
                $trib = $empresa !== null
                    ? $this->perfilFiscal->paraItem($empresa, $familia, $produto, $ufEmp, $ufDest !== '' ? $ufDest : $ufEmp)
                    : null;
                $csosnPayload = preg_replace('/\D/', '', (string) ($item['icms_situacao_tributaria'] ?? '')) ?: null;
                $icms = $empresa !== null && $trib !== null
                    ? $this->icmsCalculo->valores($empresa, $trib, $baseIbs, $csosnPayload ?: ($trib['csosn'] ?? null))
                    : [
                        'v_bc' => '0.00',
                        'v_icms' => '0.00',
                        'p_icms' => '0.00',
                        'cst_ou_csosn' => $csosnPayload ?: FiscalSaidaDefaults::CSOSN_SIMPLES,
                    ];
                $ipi = $trib !== null
                    ? $this->ipiSaida->doPerfil($trib, $baseIbs)
                    : null;
                $pis = $trib !== null
                    ? $this->pisCofins->pis(
                        (string) ($trib['cst_pis'] ?? FiscalSaidaDefaults::CST_PIS),
                        (string) ($trib['p_pis'] ?? '0'),
                        $baseIbs,
                    )
                    : null;
                $cofins = $trib !== null
                    ? $this->pisCofins->cofins(
                        (string) ($trib['cst_cofins'] ?? FiscalSaidaDefaults::CST_COFINS),
                        (string) ($trib['p_cofins'] ?? '0'),
                        $baseIbs,
                    )
                    : null;
                $baseIbsAjustada = $baseIbs;
                if ($icms && $pis && $cofins) {
                    $baseIbsAjustada = PadraoDecimal::roundHalfUp(
                        bcsub(
                            bcsub(
                                bcsub($baseIbs, (string) $icms['v_icms'], PadraoDecimal::SCALE_MONEY + 2),
                                (string) $pis['v_pis'],
                                PadraoDecimal::SCALE_MONEY + 2
                            ),
                            (string) $cofins['v_cofins'],
                            PadraoDecimal::SCALE_MONEY + 2
                        ),
                        PadraoDecimal::SCALE_MONEY
                    );
                    if (bccomp($baseIbsAjustada, '0', PadraoDecimal::SCALE_MONEY) < 0) {
                        $baseIbsAjustada = '0.00';
                    }
                    $ibs = NfeIbsCbs::calcular($baseIbsAjustada);
                }
                $itens[] = [
                    'numero' => $item['numero_item'] ?? count($itens) + 1,
                    'codigo' => $item['codigo_produto'] ?? null,
                    'descricao' => (string) ($item['descricao'] ?? ''),
                    'ncm' => (string) ($item['codigo_ncm'] ?? ''),
                    'cfop' => (string) ($trib['cfop'] ?? $item['cfop'] ?? ''),
                    'csosn' => $icms['cst_ou_csosn'],
                    'origem' => (int) ($item['icms_origem'] ?? $produto?->origem ?? 0),
                    'cst_pis' => (string) ($trib['cst_pis'] ?? $item['pis_situacao_tributaria'] ?? FiscalSaidaDefaults::CST_PIS),
                    'cst_cofins' => (string) ($trib['cst_cofins'] ?? $item['cofins_situacao_tributaria'] ?? FiscalSaidaDefaults::CST_COFINS),
                    'bc_icms' => $icms['v_bc'],
                    'v_icms' => $icms['v_icms'],
                    'p_icms' => $icms['p_icms'],
                    'v_ipi' => $ipi['v_ipi'] ?? '0.00',
                    'p_ipi' => $ipi['p_ipi'] ?? '0.00',
                    'cst_ipi' => $ipi['cst'] ?? null,
                    'p_ibs_uf' => $ibs['p_uf'],
                    'p_ibs_mun' => $ibs['p_mun'],
                    'p_cbs' => $ibs['p_cbs'],
                    'v_ibs_uf' => $ibs['vuf'],
                    'v_ibs_mun' => $ibs['vmun'],
                    'v_cbs' => $ibs['vcbs'],
                    'unidade' => (string) ($item['unidade_comercial'] ?? ''),
                    'quantidade' => (string) ($item['quantidade_comercial'] ?? ''),
                    'valor_unitario' => (string) ($item['valor_unitario_comercial'] ?? ''),
                    'valor' => $vBruto,
                    'valor_desconto' => $vDesc,
                    // Eco DANFE: infAdProd (bobinas/comp) — ADR_PA_EMBALAGEM_BOBINA_CAIXA
                    'informacoes_adicionais' => $infAdProd !== '' ? $infAdProd : null,
                ];
            }
        }

        $duplicatas = [];
        foreach (($payload['duplicatas'] ?? []) as $dup) {
            if (! is_array($dup)) {
                continue;
            }
            $duplicatas[] = [
                'numero' => (string) ($dup['numero'] ?? count($duplicatas) + 1),
                'vencimento' => (string) ($dup['data_vencimento'] ?? ''),
                'valor' => (string) ($dup['valor'] ?? ''),
            ];
        }

        $seriePrevista = $comNumeracao
            ? null
            : (isset($payload['serie']) ? (int) $payload['serie'] : (isset($payload['serie_dps']) ? (int) $payload['serie_dps'] : null));

        $emitEnd = trim(implode(', ', array_filter([
            (string) ($empresa?->logradouro ?? ''),
            (string) ($empresa?->numero ?? ''),
            (string) ($empresa?->bairro ?? ''),
        ])));

        return [
            'oficial' => $layoutOficial,
            'simulada' => $simulada,
            'cancelada' => $cancelada,
            'formato_envio' => 'json_focus',
            'rotulo' => $nfse ? 'NFS-e (serviço)' : 'NF-e (produto)',
            'modelo' => $nfse ? 'NFS-e Nacional' : '55',
            'aviso' => $aviso,
            'natureza' => (string) ($payload['natureza_operacao'] ?? ($nfse ? 'Prestação de serviço' : '')),
            'informacoes_adicionais' => (string) ($payload['informacoes_adicionais_contribuinte'] ?? $payload['informacoes_complementares'] ?? ''),
            'data_emissao' => (string) ($payload['data_emissao'] ?? $payload['data_competencia'] ?? ''),
            'data_saida' => $this->previaDataSaida($d, $payload),
            'hora_saida' => $this->previaHoraSaida($d, $payload),
            'competencia' => (string) ($payload['data_competencia'] ?? ''),
            'serie_envio' => $comNumeracao ? $d->serie : $seriePrevista,
            'numero' => $comNumeracao ? $d->numero : null,
            'chave' => $comNumeracao ? $d->chave : null,
            'protocolo' => $comNumeracao ? $d->protocolo : null,
            'emitente' => [
                'nome' => $empresa?->razao_social,
                'nome_fantasia' => $empresa?->nome_fantasia,
                'cnpj' => (string) ($payload['cnpj_emitente'] ?? $payload['cnpj_prestador'] ?? $empresa?->cnpj ?? ''),
                'ie' => $empresa?->ie,
                'im' => $empresa?->im,
                'logradouro' => $empresa?->logradouro,
                'numero' => $empresa?->numero,
                'bairro' => $empresa?->bairro,
                'endereco' => $emitEnd !== '' ? $emitEnd : null,
                'municipio' => $empresa?->municipio,
                'uf' => $empresa?->uf,
                'cep' => $empresa?->cep,
                'telefone' => $empresa?->telefone,
                'crt' => $empresa?->crt,
            ],
            'destinatario' => [
                'nome' => $destNome,
                'documento' => $destDoc,
                'endereco' => $destEnd !== '' ? $destEnd : null,
                'bairro' => (string) ($payload['bairro_destinatario'] ?? $payload['bairro_tomador'] ?? $parceiro?->bairro ?? ''),
                'municipio' => $destMun !== '' ? $destMun : $parceiro?->municipio,
                'uf' => $destUf !== '' ? $destUf : $parceiro?->uf,
                'cep' => (string) ($payload['cep_destinatario'] ?? $payload['cep_tomador'] ?? $parceiro?->cep ?? ''),
                'email' => (string) ($payload['email_destinatario'] ?? $payload['email_tomador'] ?? ''),
                'ie' => (string) ($payload['inscricao_estadual_destinatario'] ?? $parceiro?->ie ?? ''),
            ],
            'itens' => $itens,
            'duplicatas' => $duplicatas,
            'volumes' => $this->previaVolumes($payload),
            'transporte' => $nfse ? null : $this->previaTransporte($payload),
            'valor_produtos' => (string) ($payload['valor_produtos'] ?? $payload['valor_servico'] ?? $d->valor),
            'valor_desconto' => PadraoDecimal::roundHalfUp(
                (string) ($payload['valor_desconto'] ?? $payload['desconto_incondicionado'] ?? $fat->valor_desconto ?? '0'),
                PadraoDecimal::SCALE_MONEY
            ),
            'valor_total' => (string) ($payload['valor_total'] ?? $payload['valor_servico'] ?? $d->valor),
            'impostos' => $this->previaImpostos($itens, (string) ($payload['valor_total'] ?? $payload['valor_servico'] ?? $d->valor)),
            'pedido' => $fat->pedido?->codigo,
            'pedido_cliente' => $fat->pedido?->pedido_cliente,
            'faturamento' => $fat->codigo,
            'danfse' => $nfse ? $this->previaDanfse($d, $payload, $empresa, $parceiro, $emitEnd, $destNome, $destDoc, $destEnd) : null,
        ];
    }

    private function danfseLayoutOficial(DocumentoFiscalSaida $d): bool
    {
        if ($d->tipo !== DocumentoFiscalSaida::TIPO_NFSE || (! $d->eOficial() && ! $d->eCanceladaNfse())) {
            return false;
        }
        if ($this->danfseEnsaio($d)) {
            return false;
        }
        $chave = preg_replace('/\D/', '', (string) $d->chave) ?: '';

        return strlen($chave) === 50
            && in_array((string) $d->ambiente, ['homolog', 'production'], true);
    }

    private function danfseEnsaio(DocumentoFiscalSaida $d): bool
    {
        $protocolo = (string) $d->protocolo;

        return $d->eSimulado()
            || str_starts_with($protocolo, 'FAKE-')
            || str_starts_with($protocolo, 'SIM-');
    }

    /**
     * Espelho das faixas do DANFSe nacional v2 (NT 008). Não inventa ISS nem chave da SEFIN.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function previaDanfse(
        DocumentoFiscalSaida $d,
        array $payload,
        ?Empresa $empresa,
        ?Parceiro $parceiro,
        string $emitEnd,
        string $destNome,
        string $destDoc,
        string $destEnd,
    ): array {
        $layout = $this->danfseLayoutOficial($d);
        $ensaio = $this->danfseEnsaio($d);
        $comNumero = $layout || $ensaio;
        $chave = preg_replace('/\D/', '', (string) $d->chave) ?: '';
        $chave50 = strlen($chave) === 50 ? $chave : null;
        $qr = null;
        if ($layout && $chave50 !== null) {
            $host = $d->ambiente === 'production'
                ? 'https://www.nfse.gov.br'
                : 'https://www.producaorestrita.nfse.gov.br';
            $qr = $host.'/ConsultaPublica/?tpc=1&chave='.$chave50;
        }
        $opSimp = (string) ($payload['codigo_opcao_simples_nacional'] ?? '1');
        $simples = match ($opSimp) {
            '2' => 'Optante - Microempreendedor Individual (MEI)',
            '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
            default => 'Não Optante',
        };
        $tribIss = (string) ($payload['tributacao_iss'] ?? '1');
        $tribLabel = match ($tribIss) {
            '2' => 'Imunidade',
            '3' => 'Exportação de serviço',
            '4' => 'Não Incidência',
            default => 'Operação tributável',
        };
        $munPrest = trim((string) ($empresa?->municipio ?? ''));
        $ufPrest = strtoupper(trim((string) ($empresa?->uf ?? '')));
        $local = $munPrest !== '' ? ($ufPrest !== '' ? $munPrest.' - '.$ufPrest : $munPrest) : '';
        $dh = $d->autorizado_em?->timezone('America/Sao_Paulo')->toIso8601String()
            ?: (string) ($payload['data_emissao'] ?? '');
        $cTrib = preg_replace('/\D/', '', (string) ($payload['codigo_tributacao_nacional_iss'] ?? '')) ?: '';
        $nbs = preg_replace('/\D/', '', (string) ($payload['codigo_nbs'] ?? '')) ?: '';
        $numero = $comNumero && $d->numero !== null ? (string) $d->numero : null;
        $serie = (string) ($d->serie ?: ($payload['serie_dps'] ?? ''));
        $nDps = isset($payload['_n_dps']) ? (string) $payload['_n_dps'] : null;

        return [
            'versao' => '1.01',
            'layout_oficial' => $layout,
            'cancelada' => $d->status === DocumentoFiscalSaida::STATUS_CANCELADO,
            'chave' => $layout ? $chave50 : ($ensaio ? ($d->chave ?: null) : null),
            'qr_url' => $qr,
            'numero_nfse' => $numero,
            'numero_dps' => $nDps,
            'serie_dps' => $serie !== '' ? $serie : null,
            'competencia' => (string) ($payload['data_competencia'] ?? ''),
            'dh_nfse' => $dh,
            'dh_dps' => (string) ($payload['data_emissao'] ?? ''),
            'prefeitura' => $munPrest !== '' ? 'Prefeitura Municipal de '.$munPrest : '',
            'prestador' => [
                'nome' => $empresa?->razao_social,
                'documento' => (string) ($payload['cnpj_prestador'] ?? $empresa?->cnpj ?? ''),
                'im' => (string) ($payload['inscricao_municipal_prestador'] ?? $empresa?->im ?? ''),
                'telefone' => (string) ($empresa?->telefone ?? ''),
                'email' => (string) ($empresa?->email ?? ''),
                'endereco' => $emitEnd,
                'municipio' => $local,
                'cep' => (string) ($empresa?->cep ?? ''),
                'simples' => $simples,
                'regime_sn' => '',
            ],
            'tomador' => [
                'nome' => $destNome,
                'documento' => $destDoc,
                'im' => (string) ($payload['inscricao_municipal_tomador'] ?? $parceiro?->im ?? ''),
                'telefone' => (string) ($parceiro?->telefone ?? ''),
                'email' => (string) ($payload['email_tomador'] ?? ''),
                'endereco' => $destEnd,
                'municipio' => trim(implode(' - ', array_filter([
                    (string) ($parceiro?->municipio ?? ''),
                    strtoupper(trim((string) ($payload['uf_tomador'] ?? $parceiro?->uf ?? ''))),
                ]))),
                'cep' => (string) ($payload['cep_tomador'] ?? $parceiro?->cep ?? ''),
            ],
            'servico' => [
                'codigo_tributacao' => strlen($cTrib) === 6
                    ? substr($cTrib, 0, 2).'.'.substr($cTrib, 2, 2).'.'.substr($cTrib, 4, 2)
                    : $cTrib,
                'codigo_municipal' => '',
                'local' => $local,
                'pais' => 'Brasil',
                'descricao' => (string) ($payload['descricao_servico'] ?? ''),
                'nbs' => strlen($nbs) === 9
                    ? $nbs[0].'.'.substr($nbs, 1, 4).'.'.substr($nbs, 5, 2).'.'.substr($nbs, 7, 2)
                    : $nbs,
            ],
            'tributacao' => [
                'issqn' => $tribLabel,
                'pais_resultado' => $tribIss === '3' ? '' : 'Brasil',
                'incidencia' => $local,
                'regime_especial' => '',
                'imunidade' => '',
                'suspensao' => '',
                'processo' => '',
                'beneficio' => '',
                'retencao_iss' => 'Não Retido',
                'retencao_pis_cofins' => '',
            ],
            'valores' => [
                'servico' => (string) ($payload['valor_servico'] ?? $d->valor),
                'desconto_incondicionado' => PadraoDecimal::roundHalfUp(
                    (string) ($payload['desconto_incondicionado'] ?? '0'),
                    PadraoDecimal::SCALE_MONEY
                ),
                'deducoes' => '0.00',
                'calculo_bm' => '0.00',
                'desconto_condicionado' => '0.00',
                'liquido' => PadraoDecimal::roundHalfUp(
                    bcsub(
                        (string) ($payload['valor_servico'] ?? $d->valor),
                        (string) ($payload['desconto_incondicionado'] ?? '0'),
                        PadraoDecimal::SCALE_MONEY + 2
                    ),
                    PadraoDecimal::SCALE_MONEY
                ),
            ],
            'complemento' => (string) ($payload['informacoes_complementares'] ?? ''),
        ];
    }

    /**
     * SKU da prévia pelo cProd do payload — mesma EMP do FAT.
     *
     * @param  array<string, mixed>  $item
     */
    private function produtoPreviaItem(?Empresa $empresa, array $item): ?Produto
    {
        if ($empresa === null) {
            return null;
        }
        $codigo = trim((string) ($item['codigo_produto'] ?? ''));
        if ($codigo === '') {
            return null;
        }

        return Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('codigo', $codigo)
            ->first();
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array{
     *   v_bc_icms: string,
     *   v_icms: string,
     *   v_ipi: string,
     *   v_ibs_uf: string,
     *   v_ibs_mun: string,
     *   v_cbs: string,
     *   v_nf_tot: string
     * }
     */
    private function previaImpostos(array $itens, string $vNf): array
    {
        $uf = '0.00';
        $mun = '0.00';
        $cbs = '0.00';
        $bcIcms = '0.00';
        $vIcms = '0.00';
        $vIpi = '0.00';
        foreach ($itens as $it) {
            $bcIcms = PadraoDecimal::roundHalfUp(bcadd($bcIcms, (string) ($it['bc_icms'] ?? '0'), 8), PadraoDecimal::SCALE_MONEY);
            $vIcms = PadraoDecimal::roundHalfUp(bcadd($vIcms, (string) ($it['v_icms'] ?? '0'), 8), PadraoDecimal::SCALE_MONEY);
            $vIpi = PadraoDecimal::roundHalfUp(bcadd($vIpi, (string) ($it['v_ipi'] ?? '0'), 8), PadraoDecimal::SCALE_MONEY);
            if (! isset($it['v_ibs_uf'])) {
                continue;
            }
            $uf = PadraoDecimal::roundHalfUp(bcadd($uf, (string) $it['v_ibs_uf'], 8), PadraoDecimal::SCALE_MONEY);
            $mun = PadraoDecimal::roundHalfUp(bcadd($mun, (string) $it['v_ibs_mun'], 8), PadraoDecimal::SCALE_MONEY);
            $cbs = PadraoDecimal::roundHalfUp(bcadd($cbs, (string) $it['v_cbs'], 8), PadraoDecimal::SCALE_MONEY);
        }
        $base = PadraoDecimal::roundHalfUp($vNf, PadraoDecimal::SCALE_MONEY);
        $vIbs = PadraoDecimal::roundHalfUp(bcadd($uf, $mun, 8), PadraoDecimal::SCALE_MONEY);

        return [
            'v_bc_icms' => $bcIcms,
            'v_icms' => $vIcms,
            'v_ipi' => $vIpi,
            'v_ibs_uf' => $uf,
            'v_ibs_mun' => $mun,
            'v_cbs' => $cbs,
            // Espelha vNFTot do XML (NT 2025.002 VB01-10 / W60-10). Em 2026 = vNF (sem cobrar IBS/CBS).
            'v_nf_tot' => NfeIbsCbs::vItem($base, $vIbs, $cbs),
        ];
    }

    /**
     * Grupo transporta da prévia DANFE — mesmos campos do payload Focus/SEFAZ.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     mod_frete: string,
     *     mod_frete_label: ?string,
     *     nome: ?string,
     *     documento: ?string,
     *     ie: ?string,
     *     endereco: ?string,
     *     municipio: ?string,
     *     uf: ?string
     * }
     */
    private function previaTransporte(array $payload): array
    {
        $modRaw = $payload['modalidade_frete'] ?? null;
        $mod = $modRaw === null || $modRaw === '' ? Faturamento::MOD_FRETE_SEM : (string) $modRaw;
        if (! in_array($mod, Faturamento::MOD_FRETES, true)) {
            $mod = Faturamento::MOD_FRETE_SEM;
        }

        $doc = preg_replace('/\D/', '', (string) ($payload['cnpj_transportador'] ?? '')) ?: '';
        if ($doc === '') {
            $doc = preg_replace('/\D/', '', (string) ($payload['cpf_transportador'] ?? '')) ?: '';
        }

        $texto = static function (mixed $value): ?string {
            $t = trim((string) ($value ?? ''));

            return $t !== '' ? $t : null;
        };

        return [
            'mod_frete' => $mod,
            'mod_frete_label' => Faturamento::modFreteLabel($mod),
            'nome' => $texto($payload['nome_transportador'] ?? null),
            'documento' => $doc !== '' ? $doc : null,
            'ie' => $texto($payload['inscricao_estadual_transportador'] ?? null),
            'endereco' => $texto($payload['endereco_transportador'] ?? null),
            'municipio' => $texto($payload['municipio_transportador'] ?? null),
            'uf' => $texto($payload['uf_transportador'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, string>>
     */
    private function previaVolumes(array $payload): array
    {
        $out = [];
        foreach (($payload['volumes'] ?? []) as $vol) {
            if (! is_array($vol)) {
                continue;
            }
            $q = trim((string) ($vol['quantidade'] ?? ''));
            $esp = trim((string) ($vol['especie'] ?? ''));
            $marca = trim((string) ($vol['marca'] ?? ''));
            $numeracao = trim((string) ($vol['numeracao'] ?? ''));
            $pesoL = trim((string) ($vol['peso_liquido'] ?? ''));
            $pesoB = trim((string) ($vol['peso_bruto'] ?? ''));
            if ($q === '' && $esp === '' && $marca === '' && $numeracao === '' && $pesoL === '' && $pesoB === '') {
                continue;
            }
            $out[] = array_filter([
                'quantidade' => $q !== '' ? $q : null,
                'especie' => $esp !== '' ? $esp : null,
                'marca' => $marca !== '' ? $marca : null,
                'numeracao' => $numeracao !== '' ? $numeracao : null,
                'peso_liquido' => $pesoL !== '' ? $pesoL : null,
                'peso_bruto' => $pesoB !== '' ? $pesoB : null,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * Instantâneo de saída/entrada para DANFE (dhSaiEnt).
     * Sem campo próprio: usa autorização / envio / emissão (padrão operacional).
     *
     * @param  array<string, mixed>  $payload
     */
    private function momentoSaidaDanfe(DocumentoFiscalSaida $d, array $payload): ?Carbon
    {
        $raw = $payload['data_saida'] ?? $payload['data_saida_entrada'] ?? $payload['dh_sai_ent'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return Carbon::parse($raw)->timezone('America/Sao_Paulo');
            } catch (Throwable) {
                // segue fallback
            }
        }
        foreach ([$d->autorizado_em, $d->enviado_em] as $ts) {
            if ($ts !== null) {
                return Carbon::parse($ts)->timezone('America/Sao_Paulo');
            }
        }
        $emi = $payload['data_emissao'] ?? $payload['data_competencia'] ?? null;
        if (is_string($emi) && trim($emi) !== '') {
            try {
                return Carbon::parse($emi)->timezone('America/Sao_Paulo');
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function previaDataSaida(DocumentoFiscalSaida $d, array $payload): string
    {
        $m = $this->momentoSaidaDanfe($d, $payload);

        return $m ? $m->format('Y-m-d') : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function previaHoraSaida(DocumentoFiscalSaida $d, array $payload): string
    {
        if (isset($payload['hora_saida']) && is_string($payload['hora_saida']) && trim($payload['hora_saida']) !== '') {
            return trim($payload['hora_saida']);
        }
        $m = $this->momentoSaidaDanfe($d, $payload);

        return $m ? $m->format('H:i:s') : '';
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function agruparItens(Faturamento $fat): array
    {
        $grupos = ['NFE' => [], 'NFSE' => []];
        foreach ($this->payloads->itensFiscaisParaPayload($fat->itens) as $linha) {
            $tipo = FiscalSaidaDefaults::tipoDeFamilia($linha['familia_fiscal'] ?? null);
            $grupos[$tipo][] = $linha;
        }

        return $grupos;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function itensDoTipo(Faturamento $fat, string $tipo): array
    {
        $out = [];
        foreach ($this->payloads->itensFiscaisParaPayload($fat->itens) as $linha) {
            if (FiscalSaidaDefaults::tipoDeFamilia($linha['familia_fiscal'] ?? null) === $tipo) {
                $out[] = $linha;
            }
        }

        return $out;
    }

    private function ref(Empresa $empresa, Faturamento $fat, string $tipo): string
    {
        $emp = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $empresa->codigo) ?: 'EMP';
        $fatCod = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $fat->codigo) ?: 'FAT';

        return mb_substr($emp.'-'.$fatCod.'-'.$tipo, 0, 80);
    }

    private function assertEmpresa(Empresa $empresa, Faturamento $fat): void
    {
        if ($fat->empresa_id !== $empresa->id) {
            abort(404);
        }
    }
}
