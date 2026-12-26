<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OrcFacaAmolacao;
use App\Models\OrcMapaFaca;
use App\Models\Parceiro;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Services\Comercial\FacaAmolacaoService;
use App\Services\Fiscal\Sefaz\NfeAutorizacaoService;
use App\Services\Fiscal\Sefaz\NfeEventoService;
use App\Services\Fiscal\Sefaz\NfeNumeracaoService;
use App\Services\Fiscal\Sefaz\NfeSefazClient;
use App\Services\Fiscal\Sefaz\NfeSefazResultado;
use App\Services\Fiscal\Sefaz\NfeXmlSigner;
use App\Services\Cadastros\EmpresaCertificadoA1Materializer;
use App\Services\Cadastros\EmpresaCertificadoA1Service;
use App\Support\CatalogoOrcEmpresa;
use App\Support\PadraoDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Emite NF-e de remessa do envio AMO. Sem FAT, TIT, MOV ou OC.
 */
class FacaRemessaEmissaoService
{
    public function __construct(
        private readonly PerfilFiscalSeedService $seed,
        private readonly PerfilFiscalResolver $resolver,
        private readonly FacaRemessaNfeBuilder $builder,
        private readonly NfeNumeracaoService $numeracao,
        private readonly NfeAutorizacaoService $autorizacao,
        private readonly NfeSefazClient $sefaz,
        private readonly NfeXmlSigner $signer,
        private readonly EmpresaCertificadoA1Materializer $materializer,
        private readonly EmpresaCertificadoA1Service $a1,
        private readonly FacaAmolacaoService $amolacoes,
        private readonly XmlFiscalAcervo $acervoXml,
        private readonly NfeEventoService $eventos,
        private readonly NfeXmlDanfeReader $danfeXml,
    ) {}

    /** @return array<string, mixed> */
    public function preview(int $amolacaoId, array $data = []): array
    {
        $ctx = $this->contexto($amolacaoId, $data, false, false);

        return [
            'apto' => $ctx['pendencias'] === [],
            'pendencias' => $ctx['pendencias'],
            'cfop' => $ctx['trib']['cfop'] ?? null,
            'nat_op' => $ctx['trib']['nat_op'] ?? null,
            'parceiro' => $ctx['parceiro'] ? [
                'id' => $ctx['parceiro']->id,
                'codigo' => $ctx['parceiro']->codigo,
                'nome' => $ctx['parceiro']->razao_social,
                'uf' => $ctx['parceiro']->uf,
            ] : null,
            'ncm' => $ctx['ncm'],
            'valor' => $ctx['valor'],
            'ja_emitida' => $ctx['envio']->remessaAutorizada(),
            'remessa_nf_numero' => $ctx['envio']->remessa_nf_numero,
            'remessa_status' => $ctx['envio']->remessa_status,
            'avisos' => $ctx['avisos'],
        ];
    }

    /**
     * Prévia do DANFE a partir do XML que seria emitido. Não reserva nNF, não fala com SEFAZ.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function previaDanfe(int $amolacaoId, array $data = []): array
    {
        $ctx = $this->contexto($amolacaoId, $data, true, true);
        if ($ctx['pendencias'] !== []) {
            throw ValidationException::withMessages([
                'remessa' => $ctx['pendencias'],
            ]);
        }

        $envio = $ctx['envio'];
        $built = $this->builder->montar(
            $ctx['empresa'],
            $ctx['parceiro'],
            $envio,
            $ctx['trib'],
            $ctx['itens'],
            $ctx['ncm'],
            [
                'serie' => FiscalSaidaDefaults::SERIE_NFE,
                'numero' => 0,
            ],
            $this->autorizacao->tpAmb(),
        );

        try {
            $lido = $this->danfeXml->ler($built['xml']);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'danfe' => [$e->getMessage()],
            ]);
        }

        $previa = $lido['previa'];
        $previa['oficial'] = false;
        $previa['simulada'] = false;
        $previa['cancelada'] = false;
        $previa['aviso'] = 'Prévia da remessa — ainda sem autorização SEFAZ. Sem valor fiscal. Numeração só depois da emissão.';
        $previa['chave'] = null;
        $previa['protocolo'] = null;
        $previa['numero'] = null;
        $previa['serie_envio'] = null;
        $previa['faturamento'] = $envio->codigo;

        return [
            'amolacao_id' => (int) $envio->id,
            'codigo' => $envio->codigo,
            'xml_disponivel' => false,
            'previa' => true,
            'documento' => [
                'id' => (int) $envio->id,
                'codigo' => $envio->codigo,
                'tipo' => 'NFE',
                'modelo' => '55',
                'status' => 'PLANEJADO',
                'autorizacao_origem' => null,
                'ambiente' => $this->autorizacao->tpAmb() === 1 ? 'producao' : 'homologacao',
                'ref' => $envio->codigo,
                'serie' => null,
                'numero' => null,
                'chave' => null,
                'protocolo' => null,
                'mensagem' => $previa['aviso'],
                'valor' => (string) ($previa['valor_total'] ?? $ctx['valor'] ?? '0.00'),
                'xml_disponivel' => false,
                'previa' => $previa,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function emitir(int $amolacaoId, array $data): array
    {
        $this->travarEmissao($amolacaoId);

        try {
            return $this->emitirTravado($amolacaoId, $data);
        } catch (\Throwable $e) {
            $this->soltarTrava($amolacaoId);
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function emitirTravado(int $amolacaoId, array $data): array
    {
        $ctx = $this->contexto($amolacaoId, $data, true, true);
        if ($ctx['pendencias'] !== []) {
            throw ValidationException::withMessages([
                'remessa' => $ctx['pendencias'],
            ]);
        }

        $envio = $ctx['envio'];
        $empresa = $ctx['empresa'];
        $dest = $ctx['parceiro'];
        $trib = $ctx['trib'];
        $num = $this->numeracao->reservar($empresa);
        $built = $this->builder->montar(
            $empresa,
            $dest,
            $envio,
            $trib,
            $ctx['itens'],
            $ctx['ncm'],
            $num,
            $this->autorizacao->tpAmb(),
        );

        $driver = strtolower((string) config('erp.nfe.driver', 'sefaz'));
        $material = null;
        try {
            if ($driver === 'fake') {
                $assinado = $built['xml'];
                $cert = ['path' => '', 'senha' => ''];
            } else {
                if (! $this->autorizacao->sefazDisponivel()) {
                    throw ValidationException::withMessages([
                        'remessa' => 'Emissão SEFAZ indisponível neste ambiente.',
                    ]);
                }
                if (! $this->a1->aptoParaOperar($empresa)) {
                    throw ValidationException::withMessages([
                        'remessa' => 'Certificado A1 desta empresa não está apto para emissão NF-e.',
                    ]);
                }
                $material = $this->materializer->materializar($empresa);
                $cert = ['path' => $material['path'], 'senha' => $material['senha']];
                $assinado = $this->signer->assinarNfe($built['xml'], $cert);
            }

            $resultado = $this->sefaz->autorizar(
                strtoupper(trim((string) $empresa->uf)),
                $this->autorizacao->tpAmb(),
                $assinado,
                $cert,
            );
        } finally {
            $this->materializer->liberar($material);
        }

        if ($resultado->status !== NfeSefazResultado::STATUS_AUTORIZADO) {
            throw ValidationException::withMessages([
                'remessa' => $resultado->mensagem ?: 'SEFAZ não autorizou a remessa.',
            ]);
        }

        $xml = $resultado->xmlNfe ?: $built['xml'];
        $chave = (string) ($resultado->chave ?: $built['chave']);
        $path = 'faca-remessas/'.$empresa->id.'/'.$envio->codigo.'-'.$chave.'.xml';
        Storage::disk((string) config('erp.dfe.xml_disk', 'local'))->put($path, $xml);
        $this->acervoXml->guardarNfeSaida((int) $empresa->id, $chave, $xml);

        $envio->parceiro_id = $dest->id;
        $envio->remessa_nf_numero = (string) ($resultado->numero ?: $num['numero']);
        $envio->remessa_emitida_em = now('America/Sao_Paulo')->toDateString();
        $envio->remessa_chave = $chave;
        $envio->remessa_protocolo = $resultado->protocolo;
        $envio->remessa_serie = $resultado->serie ?: $num['serie'];
        $envio->remessa_status = OrcFacaAmolacao::REMESSA_AUTORIZADO;
        $envio->remessa_autorizada_em = now();
        $envio->remessa_cancelada_em = null;
        $envio->remessa_cancel_protocolo = null;
        $envio->remessa_cancel_justificativa = null;
        $envio->remessa_xml_path = $path;
        $envio->remessa_ncm = $ctx['ncm'];
        $envio->remessa_valor = $ctx['valor'];
        $envio->save();

        return $this->amolacoes->find((int) $envio->id);
    }

    public function downloadXml(int $amolacaoId): StreamedResponse
    {
        $envio = $this->envioDaEmpresa($amolacaoId);
        $chave = preg_replace('/\D/', '', (string) $envio->remessa_chave) ?: '';
        $xml = $this->xmlDaRemessa($envio);

        return response()->streamDownload(
            static function () use ($xml): void {
                echo $xml;
            },
            'NFe-'.$chave.'.xml',
            ['Content-Type' => 'application/xml; charset=utf-8']
        );
    }

    /**
     * DANFE da remessa: eco do XML autorizado. Sem FAT e sem DocumentoFiscalSaida.
     *
     * @return array<string, mixed>
     */
    public function danfe(int $amolacaoId): array
    {
        $envio = $this->envioDaEmpresa($amolacaoId);
        $xml = $this->xmlDaRemessa($envio);
        try {
            $lido = $this->danfeXml->ler($xml);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'danfe' => [$e->getMessage()],
            ]);
        }

        $chaveEnvio = preg_replace('/\D/', '', (string) $envio->remessa_chave) ?: '';
        $chaveXml = preg_replace('/\D/', '', (string) ($lido['chave'] ?? '')) ?: '';
        if ($chaveXml !== '' && $chaveEnvio !== '' && $chaveXml !== $chaveEnvio) {
            throw ValidationException::withMessages([
                'danfe' => ['XML da remessa não confere com a chave deste envio.'],
            ]);
        }

        $protocolo = (string) ($lido['protocolo'] ?: $envio->remessa_protocolo ?: '');
        $simulada = $this->remessaSimulada($protocolo, (string) ($lido['ver_aplic'] ?? ''));
        $cancelada = $envio->remessa_status === OrcFacaAmolacao::REMESSA_CANCELADO;
        $oficial = ! $simulada && ! $cancelada && strlen($chaveEnvio) === 44;
        $tpAmb = (string) ($lido['tp_amb'] ?? '');
        $ambiente = $tpAmb === '1' ? 'producao' : 'homologacao';

        if ($cancelada) {
            $aviso = 'NF-e cancelada na SEFAZ. DANFE auxiliar com a mesma chave — consulte autenticidade no portal nacional.';
        } elseif ($oficial) {
            $aviso = 'Nota autorizada na SEFAZ via certificado A1 da empresa. Numeração e chave oficiais.';
        } elseif ($simulada) {
            $aviso = 'Autorização de teste — sem SEFAZ e sem valor fiscal. Em homolog/produção a emissão usa o A1 da empresa.';
        } else {
            $aviso = 'DANFE da remessa a partir do XML autorizado.';
        }

        $previa = $lido['previa'];
        $previa['oficial'] = $oficial || $cancelada;
        $previa['simulada'] = $simulada && ! $cancelada;
        $previa['cancelada'] = $cancelada;
        $previa['aviso'] = $aviso;
        $previa['chave'] = $chaveEnvio !== '' ? $chaveEnvio : ($previa['chave'] ?? null);
        $previa['protocolo'] = $protocolo !== '' ? $protocolo : ($previa['protocolo'] ?? null);
        $previa['faturamento'] = $envio->codigo;
        if (($previa['impostos']['v_nf_tot'] ?? '') === '' || ($previa['impostos']['v_nf_tot'] ?? '0.00') === '0.00') {
            $previa['impostos']['v_nf_tot'] = NfeIbsCbs::vItem(
                (string) ($previa['valor_total'] ?? '0'),
                (string) ($previa['impostos']['v_ibs_uf'] ?? '0'),
                (string) ($previa['impostos']['v_cbs'] ?? '0'),
            );
        }

        $status = $cancelada ? 'CANCELADO' : 'AUTORIZADO';

        return [
            'amolacao_id' => (int) $envio->id,
            'codigo' => $envio->codigo,
            'xml_disponivel' => true,
            'documento' => [
                'id' => (int) $envio->id,
                'codigo' => $envio->codigo,
                'tipo' => 'NFE',
                'modelo' => '55',
                'status' => $status,
                'autorizacao_origem' => $simulada ? 'STUB' : 'SEFAZ',
                'ambiente' => $ambiente,
                'ref' => $envio->codigo,
                'serie' => $lido['serie'] ?? $envio->remessa_serie,
                'numero' => $lido['numero'] ?? (int) preg_replace('/\D/', '', (string) $envio->remessa_nf_numero),
                'chave' => $chaveEnvio,
                'protocolo' => $protocolo !== '' ? $protocolo : null,
                'mensagem' => $aviso,
                'valor' => (string) ($previa['valor_total'] ?? $envio->remessa_valor ?? '0.00'),
                'xml_disponivel' => true,
                'previa' => $previa,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function cancelar(int $amolacaoId, string $justificativa): array
    {
        $envio = $this->envioDaEmpresa($amolacaoId);
        if (! $envio->remessaAutorizada()) {
            throw ValidationException::withMessages([
                'remessa' => ['Só NF-e de remessa autorizada pelo ERP pode ser cancelada.'],
            ]);
        }

        $empresa = Empresa::query()->findOrFail((int) $envio->empresa_id);
        $autorizadoEm = $envio->remessa_autorizada_em ?? $envio->updated_at;
        $resultado = $this->eventos->cancelarPorChave(
            $empresa,
            (string) $envio->remessa_chave,
            (string) $envio->remessa_protocolo,
            $autorizadoEm,
            $justificativa,
        );
        if (! in_array($resultado->status, [NfeSefazResultado::STATUS_AUTORIZADO, NfeSefazResultado::STATUS_CANCELADO], true)) {
            throw ValidationException::withMessages([
                'justificativa' => $resultado->mensagem ?: 'SEFAZ não registrou o cancelamento da remessa.',
            ]);
        }

        $envio->remessa_status = OrcFacaAmolacao::REMESSA_CANCELADO;
        $envio->remessa_cancelada_em = now();
        $envio->remessa_cancel_protocolo = $resultado->protocolo;
        $envio->remessa_cancel_justificativa = mb_substr(trim($justificativa), 0, 255);
        $envio->save();

        return $this->amolacoes->find((int) $envio->id);
    }

    private function travarEmissao(int $amolacaoId): void
    {
        DB::transaction(function () use ($amolacaoId) {
            $envio = OrcFacaAmolacao::query()
                ->where('empresa_id', CatalogoOrcEmpresa::id())
                ->whereKey($amolacaoId)
                ->lockForUpdate()
                ->first();
            if (! $envio) {
                abort(404, 'Envio de amolação não encontrado.');
            }
            if ($envio->remessaAutorizada()) {
                throw ValidationException::withMessages([
                    'remessa' => 'Este envio já tem NF-e de remessa '.$envio->remessa_nf_numero.'.',
                ]);
            }
            $stale = $envio->remessa_status === OrcFacaAmolacao::REMESSA_EMITINDO
                && $envio->updated_at
                && $envio->updated_at->lt(now()->subMinutes(5));
            if ($envio->remessa_status === OrcFacaAmolacao::REMESSA_EMITINDO && ! $stale) {
                throw ValidationException::withMessages([
                    'remessa' => 'Emissão da remessa já está em andamento neste envio.',
                ]);
            }
            $envio->remessa_status = OrcFacaAmolacao::REMESSA_EMITINDO;
            $envio->save();
        });
    }

    private function soltarTrava(int $amolacaoId): void
    {
        $envio = OrcFacaAmolacao::query()
            ->where('empresa_id', CatalogoOrcEmpresa::id())
            ->whereKey($amolacaoId)
            ->first();
        if (! $envio || $envio->remessa_status !== OrcFacaAmolacao::REMESSA_EMITINDO) {
            return;
        }
        $envio->remessa_status = filled($envio->remessa_cancelada_em)
            ? OrcFacaAmolacao::REMESSA_CANCELADO
            : null;
        $envio->save();
    }

    private function envioDaEmpresa(int $amolacaoId): OrcFacaAmolacao
    {
        $envio = OrcFacaAmolacao::query()
            ->where('empresa_id', CatalogoOrcEmpresa::id())
            ->whereKey($amolacaoId)
            ->first();
        if (! $envio) {
            abort(404, 'Envio de amolação não encontrado.');
        }

        return $envio;
    }

    private function xmlDaRemessa(OrcFacaAmolacao $envio): string
    {
        $chave = preg_replace('/\D/', '', (string) $envio->remessa_chave) ?: '';
        if (strlen($chave) !== 44) {
            throw ValidationException::withMessages([
                'xml' => ['Este envio não tem XML de remessa emitido pelo ERP.'],
            ]);
        }

        $xml = $this->acervoXml->lerNfeSaida((int) $envio->empresa_id, $chave);
        if ($xml === null && filled($envio->remessa_xml_path)) {
            $disk = (string) config('erp.dfe.xml_disk', 'local');
            $lido = Storage::disk($disk)->get((string) $envio->remessa_xml_path);
            $xml = is_string($lido) && trim($lido) !== '' ? trim($lido) : null;
        }
        if ($xml === null) {
            throw ValidationException::withMessages([
                'xml' => ['XML da remessa não está no acervo.'],
            ]);
        }

        return $xml;
    }

    private function remessaSimulada(string $protocolo, string $verAplic): bool
    {
        $driver = strtolower((string) config('erp.nfe.driver', 'sefaz'));
        if ($driver === 'fake') {
            return true;
        }
        $prot = strtoupper($protocolo);
        $ver = strtoupper($verAplic);

        return str_starts_with($prot, 'FAKE') || str_starts_with($prot, 'SIM') || $ver === 'FAKE';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *   envio: OrcFacaAmolacao,
     *   empresa: Empresa,
     *   parceiro: ?Parceiro,
     *   trib: ?array<string, mixed>,
     *   itens: list<array{c_prod: string, x_prod: string, qtde: string, v_un: string, v_prod: string}>,
     *   ncm: ?string,
     *   valor: ?string,
     *   pendencias: list<string>,
     *   avisos: list<string>
     * }
     */
    private function contexto(int $amolacaoId, array $data, bool $exigirValor, bool $duranteEmissao = false): array
    {
        $empresaId = CatalogoOrcEmpresa::id();
        $empresa = Empresa::query()->findOrFail($empresaId);
        $this->seed->ensureCanonicos($empresa);

        $envio = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresa->id)
            ->with(['itens.faca', 'parceiro'])
            ->whereKey($amolacaoId)
            ->first();
        if (! $envio) {
            abort(404, 'Envio de amolação não encontrado.');
        }

        $pendencias = [];
        $avisos = [];
        $empEval = EmpresaFiscalRules::evaluate($empresa->attributesToFiscalArray());
        if (! ($empEval['apto_emissao_nfe'] ?? false)) {
            foreach (array_merge($empEval['pendencias'] ?? [], $empEval['pendencias_emissao'] ?? []) as $p) {
                $pendencias[] = 'Emitente: '.$p;
            }
        }
        if ($envio->situacao === OrcFacaAmolacao::SITUACAO_CANCELADA) {
            $pendencias[] = 'Envio cancelado não emite remessa.';
        }
        if ($envio->remessaAutorizada()) {
            $pendencias[] = 'Este envio já tem NF-e de remessa '.$envio->remessa_nf_numero.'.';
        }
        if (! $duranteEmissao && $envio->remessa_status === OrcFacaAmolacao::REMESSA_EMITINDO) {
            $pendencias[] = 'Emissão da remessa já está em andamento neste envio.';
        }
        if (
            filled($envio->remessa_nf_numero)
            && ! filled($envio->remessa_chave)
            && $envio->remessa_status !== OrcFacaAmolacao::REMESSA_CANCELADO
        ) {
            $pendencias[] = 'Remessa já registrada como emitida fora (NF '.$envio->remessa_nf_numero.').';
        }

        $parceiro = $this->resolverParceiro($empresa->id, $envio, $data);
        if ($parceiro !== null) {
            $envio->setRelation('parceiro', $parceiro);
        }
        if ($parceiro === null) {
            $pendencias[] = 'Vincule o prestador a um parceiro fornecedor com UF e endereço.';
        } else {
            if (! filled($parceiro->uf)) {
                $pendencias[] = 'Parceiro do prestador sem UF.';
            }
            $end = NfeEnderecoSchema::paraXml(NfeEnderecoSchema::ler($parceiro));
            if ($end === null) {
                $pendencias[] = NfeEnderecoSchema::mensagemBloqueio($parceiro, 'destinatário');
            }
            $parEval = ParceiroFiscalRules::evaluate($parceiro->attributesToFiscalArray());
            if (! ($parEval['apto_emissao_nfe'] ?? false)) {
                foreach (array_merge($parEval['pendencias'] ?? [], $parEval['pendencias_emissao'] ?? []) as $p) {
                    $pendencias[] = 'Destinatário: '.$p;
                }
            }
            if (
                strlen(preg_replace('/\D/', '', (string) $parceiro->cnpj_cpf) ?: '') === 14
                && ParceiroFiscalRules::normalizeIe($parceiro->ie) === null
            ) {
                $avisos[] = 'IE do prestador em branco: o cadastro trata como não contribuinte. Confirme no parceiro se houver inscrição estadual.';
            }
        }

        $trib = null;
        if ($parceiro && filled($parceiro->uf)) {
            $trib = $this->resolver->paraRemessa($empresa, (string) $empresa->uf, (string) $parceiro->uf);
            if ($trib === null) {
                $pendencias[] = 'Perfil fiscal da remessa de conserto pendente — Empresas → Perfil fiscal. O ERP não inventa CST, CSOSN nem alíquota.';
            } else {
                $crt = (int) ($empresa->crt ?? 0);
                if (EmpresaFiscalRules::isCrtRegimeNormal($crt)) {
                    if (empty($trib['cst_icms']) || empty($trib['cst_pis']) || empty($trib['cst_cofins']) || empty($trib['cst_ipi']) || empty($trib['c_enq'])) {
                        $pendencias[] = 'Perfil da remessa incompleto (CST ICMS, PIS/COFINS e IPI).';
                    }
                } elseif (empty($trib['csosn'])) {
                    $pendencias[] = 'Perfil da remessa no Simples exige CSOSN próprio — não usar o CSOSN de venda.';
                } elseif (! in_array((string) $trib['csosn'], ['102', '103', '300', '400'], true)) {
                    $pendencias[] = 'CSOSN da remessa exige grupo ICMS ainda não coberto. O ERP não substitui pelo CSOSN 102 da venda.';
                }
            }
        }

        $ncm = preg_replace('/\D/', '', (string) ($data['ncm'] ?? $envio->remessa_ncm ?? '')) ?: '';
        if (strlen($ncm) !== 8) {
            $ncm = $this->ncmSugerido($empresa->id, $envio) ?? '';
        }
        if (strlen($ncm) !== 8) {
            $pendencias[] = 'Informe o NCM de 8 dígitos da faca. O XML de retorno da EMP usa o NCM do bem remetido.';
            $ncm = null;
        }

        $valor = null;
        if (isset($data['valor']) && $data['valor'] !== '' && $data['valor'] !== null) {
            $valor = PadraoDecimal::roundHalfUp((string) $data['valor'], PadraoDecimal::SCALE_MONEY);
        } elseif ($envio->remessa_valor !== null) {
            $valor = PadraoDecimal::roundHalfUp((string) $envio->remessa_valor, PadraoDecimal::SCALE_MONEY);
        }
        if ($exigirValor && ($valor === null || bccomp($valor, '0', 2) <= 0)) {
            $pendencias[] = 'Informe o valor da remessa. Não é venda; o valor acompanha o bem enviado.';
        }

        $itens = [];
        $facas = $envio->itens->values();
        $nFacas = max(1, $facas->count());
        $unit = $valor !== null
            ? PadraoDecimal::roundHalfUp(bcdiv($valor, (string) $nFacas, 8), PadraoDecimal::SCALE_MONEY)
            : '0.00';
        $acumulado = '0.00';
        foreach ($facas as $idx => $item) {
            $faca = $item->faca;
            $vItem = $unit;
            if ($valor !== null && $idx === $facas->count() - 1) {
                $vItem = PadraoDecimal::roundHalfUp(bcsub($valor, $acumulado, 8), PadraoDecimal::SCALE_MONEY);
            }
            $acumulado = PadraoDecimal::roundHalfUp(bcadd($acumulado, $vItem, 8), PadraoDecimal::SCALE_MONEY);
            $itens[] = [
                'c_prod' => 'FACA-'.$item->mapa_faca_id,
                'x_prod' => $this->descricaoFaca($faca),
                'qtde' => '1.0000',
                'v_un' => $vItem,
                'v_prod' => $vItem,
            ];
        }
        if ($itens === []) {
            $pendencias[] = 'Envio sem facas.';
        }

        return [
            'envio' => $envio,
            'empresa' => $empresa,
            'parceiro' => $parceiro,
            'trib' => $trib,
            'itens' => $itens,
            'ncm' => $ncm ?: null,
            'valor' => $valor,
            'pendencias' => array_values(array_unique($pendencias)),
            'avisos' => array_values(array_unique($avisos)),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function resolverParceiro(int $empresaId, OrcFacaAmolacao $envio, array $data): ?Parceiro
    {
        $id = (int) ($data['parceiro_id'] ?? $envio->parceiro_id ?? 0);
        if ($id > 0) {
            return Parceiro::query()->where('empresa_id', $empresaId)->whereKey($id)->first();
        }

        $nome = trim((string) $envio->prestador);
        if ($nome === '') {
            return null;
        }

        return Parceiro::query()
            ->where('empresa_id', $empresaId)
            ->where(function ($q) use ($nome) {
                $q->where('razao_social', $nome)
                    ->orWhere('nome_fantasia', $nome)
                    ->orWhere('razao_social', 'like', $nome.'%');
            })
            ->orderBy('id')
            ->first();
    }

    private function ncmSugerido(int $empresaId, OrcFacaAmolacao $envio): ?string
    {
        $docs = \App\Models\DfeDocumento::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('xml_path')
            ->orderByDesc('id')
            ->limit(40)
            ->get();
        foreach ($docs as $doc) {
            if (! $this->retornoDoPrestador($doc, $envio)) {
                continue;
            }
            $xml = Storage::disk((string) config('erp.dfe.xml_disk', 'local'))->get((string) $doc->xml_path);
            if (! is_string($xml) || ! \App\Support\FacaRetornoConserto::xmlEhRetorno($xml)) {
                continue;
            }
            $ncm = \App\Support\FacaRetornoConserto::snapshot($xml)['ncm'] ?? null;
            if (is_string($ncm) && strlen(preg_replace('/\D/', '', $ncm) ?: '') === 8) {
                return preg_replace('/\D/', '', $ncm);
            }
        }

        return null;
    }

    private function retornoDoPrestador(\App\Models\DfeDocumento $doc, OrcFacaAmolacao $envio): bool
    {
        $cnpjDoc = preg_replace('/\D/', '', (string) $doc->emit_cnpj) ?: '';
        $cnpjPar = preg_replace('/\D/', '', (string) ($envio->parceiro?->cnpj_cpf ?? '')) ?: '';
        if ($cnpjPar !== '' && $cnpjDoc !== '') {
            return $cnpjDoc === $cnpjPar;
        }

        $emit = $this->nomeFiscal((string) $doc->emit_nome);
        $nomes = array_filter([
            $this->nomeFiscal((string) $envio->prestador),
            $this->nomeFiscal((string) ($envio->parceiro?->razao_social ?? '')),
            $this->nomeFiscal((string) ($envio->parceiro?->nome_fantasia ?? '')),
        ]);
        if ($emit === '' || $nomes === []) {
            return false;
        }
        foreach ($nomes as $nome) {
            if ($nome !== '' && (str_contains($emit, $nome) || str_contains($nome, $emit))) {
                return true;
            }
        }

        return false;
    }

    private function nomeFiscal(string $nome): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim($nome))) ?: '';
    }

    private function descricaoFaca(?OrcMapaFaca $faca): string
    {
        if ($faca === null) {
            return 'FACA PARA AMOLACAO';
        }
        $partes = array_filter([
            'FACA PARA AMOLACAO',
            $faca->medida,
            $faca->formato,
            $faca->n_facas ? 'N='.$faca->n_facas : null,
        ]);

        return implode(' ', $partes);
    }
}
