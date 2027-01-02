<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\SetupFiscal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Setup fiscal da instalação (ADR-028).
 * Entrada: XML soberano. Saída: setup vigente + exceção do SKU.
 */
final class SetupFiscalService
{
    public const STATUS_ATIVO = 'ATIVO';

    public const STATUS_RASCUNHO = 'RASCUNHO';

    public const STATUS_ENCERRADO = 'ENCERRADO';

    public const NAT_OP_PADRAO = 'Venda de mercadoria adquirida de terceiros';

    public const OPERACAO_VENDA_REV = 'VENDA_REV';

    /** @var list<string> */
    public const CSOSN_PERMITIDOS = ['102', '103', '300', '400'];

    public function vigente(?Carbon $hoje = null): ?SetupFiscal
    {
        $hoje ??= now();
        $dia = $hoje->toDateString();

        return SetupFiscal::query()
            ->where('status', self::STATUS_ATIVO)
            ->where(function ($q) use ($dia) {
                $q->whereNull('vigente_de')->orWhereDate('vigente_de', '<=', $dia);
            })
            ->where(function ($q) use ($dia) {
                $q->whereNull('vigente_ate')->orWhereDate('vigente_ate', '>=', $dia);
            })
            ->orderByDesc('id')
            ->first();
    }

    public function rascunho(): ?SetupFiscal
    {
        return SetupFiscal::query()
            ->where('status', self::STATUS_RASCUNHO)
            ->orderByDesc('id')
            ->first();
    }

    public function garantirSeed(?Empresa $empresa): void
    {
        if (! $empresa || $empresa->crt === null) {
            return;
        }
        if ($this->vigente() || $this->rascunho()) {
            return;
        }

        $crt = (int) $empresa->crt;
        if (in_array($crt, [1, 4], true)) {
            SetupFiscal::query()->create($this->seedSimples($crt, self::STATUS_ATIVO));

            return;
        }

        SetupFiscal::query()->create($this->seedRascunhoRegime($crt));
    }

    public function apto(?Empresa $empresa): bool
    {
        try {
            $this->assertEmissao($empresa);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function assertEmissao(?Empresa $empresa): void
    {
        if (! $empresa || $empresa->crt === null) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'Cadastre o CRT da empresa antes de emitir.',
            ]);
        }

        $this->garantirSeed($empresa);
        $crt = (int) $empresa->crt;
        $vigente = $this->vigente();

        if ($vigente && (int) $vigente->crt !== $crt) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'O CRT da empresa mudou. Ative um setup fiscal alinhado ao regime atual.',
            ]);
        }
        if ($vigente && ($vigente->ipi_modo ?? '') === 'tributado') {
            throw ValidationException::withMessages([
                'ipi_modo' => 'IPI tributado entra no total da NF e nos títulos. Ative um setup não tributado até o FAT alinhar.',
            ]);
        }

        if ($crt === 4) {
            return;
        }
        if ($crt === 1) {
            if (! NfeSimplesIbsCbs::obrigatorio()) {
                return;
            }
            if (! $vigente || $this->faltantesSimples($vigente) !== []) {
                throw ValidationException::withMessages([
                    'setup_fiscal' => 'A partir de 01/03/2027 o CRT 1 exige cAtivSN, CST IBS/CBS, cClassTrib e alíquotas efetivas do Simples confirmados pelo contador.',
                ]);
            }

            return;
        }
        if ($crt === 2 && NfeSimplesIbsCbs::obrigatorio()) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'CRT 2 a partir de 01/03/2027 exige o leiaute de sublimite, ainda fora desta onda.',
            ]);
        }

        if (! $vigente || ! $this->completo($vigente)) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'CRT '.$crt.' exige setup fiscal ativo com CST e alíquotas confirmados pelo contador.',
            ]);
        }
    }

    public function natOp(): string
    {
        $nat = trim((string) ($this->vigente()?->nat_op ?? ''));

        return $nat !== '' ? $nat : self::NAT_OP_PADRAO;
    }

    /**
     * @return array<string, mixed>
     */
    public function payloadTela(?Empresa $empresa): array
    {
        $this->garantirSeed($empresa);
        $vigente = $this->vigente();
        $rascunho = $this->rascunho();
        $edicao = $rascunho ?? $vigente;

        return [
            'crt_empresa' => $empresa?->crt,
            'vigente' => $vigente,
            'rascunho' => $rascunho,
            'edicao' => $edicao,
            'diagnostico' => $this->diagnostico($empresa),
            'previa_saida' => $this->previaSaida($empresa),
            'aliquotas_ibs_cbs' => NfeIbsCbs::tabela(),
            'simples_ibscbs' => [
                'inicio' => NfeSimplesIbsCbs::INICIO,
                'obrigatorio' => NfeSimplesIbsCbs::obrigatorio(),
                'mei_dispensado' => (int) ($empresa?->crt ?? 0) === 4,
            ],
        ];
    }

    /**
     * O que a próxima NF leva: mesmo resolvedor da emissão, sem SKU.
     *
     * @return array<string, mixed>
     */
    public function previaSaida(?Empresa $empresa): array
    {
        $crt = $empresa?->crt !== null ? (int) $empresa->crt : 0;
        $ufEmp = strtoupper(trim((string) ($empresa?->uf ?? '')));
        $ufOutra = $ufEmp === 'SP' ? 'MG' : 'SP';
        $rascunhoPendente = (bool) $this->rascunho();

        if ($crt < 1 || $ufEmp === '') {
            return [
                'fonte' => 'resolvedor_vigente',
                'nat_op' => $this->natOp(),
                'rascunho_pendente' => $rascunhoPendente,
                'sku_prevalece' => true,
                'interna' => null,
                'interestadual' => null,
                'aviso' => 'Informe CRT e UF da empresa para ver o que a próxima NF leva.',
            ];
        }

        return [
            'fonte' => 'resolvedor_vigente',
            'nat_op' => $this->natOp(),
            'rascunho_pendente' => $rascunhoPendente,
            'sku_prevalece' => true,
            'interna' => $this->linhaPrevia($crt, $ufEmp, $ufEmp),
            'interestadual' => $this->linhaPrevia($crt, $ufEmp, $ufOutra),
            'aviso' => $rascunhoPendente
                ? 'A próxima NF usa o setup ativo. O rascunho só entra depois de ativar.'
                : 'A próxima NF usa o setup ativo e o mesmo resolvedor da emissão. Campo preenchido no produto prevalece.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function linhaPrevia(int $crt, string $ufEmp, string $ufDest): array
    {
        $f = ProdutoFiscalResolver::resolverSaida(null, $crt, $ufEmp, $ufDest);

        return [
            'uf_dest' => $ufDest,
            'cfop' => $f['cfop'],
            'csosn' => $f['csosn'],
            'cst_icms' => $f['cst_icms'],
            'cst_pis' => $f['cst_pis'],
            'cst_cofins' => $f['cst_cofins'],
            'usa_csosn' => $f['usa_csosn'],
            'incluir_ipi' => $f['incluir_ipi'],
            'cst_ipi' => $f['cst_ipi'],
            'c_enq' => $f['c_enq'],
            'ipi_modo' => $f['ipi_modo'],
            'cst_cbs' => $f['cst_cbs'],
            'cclass_trib' => $f['cclass_trib'],
            'incluir_ibscbs' => $crt === 3,
            'incluir_simples_sn' => NfeSimplesIbsCbs::modoSaida($crt) === 'simples_sn',
            'c_ativ_sn' => $f['c_ativ_sn'] ?? null,
            'aliquota_cbs' => $f['aliquota_cbs'] ?? null,
            'aliquota_ibs_sn' => $f['aliquota_ibs_sn'] ?? null,
            'aliquota_cbs_sn' => $f['aliquota_cbs_sn'] ?? null,
            'ibs_cbs' => $crt === 3 ? $this->previaIbsCbs($f) : null,
            'simples_sn' => NfeSimplesIbsCbs::modoSaida($crt) === 'simples_sn' ? $this->previaSimples($f) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array<string, mixed>
     */
    private function previaIbsCbs(array $fiscal): array
    {
        $tab = NfeIbsCbs::tabela();
        $base = [
            'p_uf' => $tab['p_uf'],
            'p_mun' => $tab['p_mun'],
            'p_cbs' => $tab['p_cbs'],
            'fonte' => $tab['fonte'],
            'ano' => $tab['ano'],
            'entra_no_total' => NfeIbsCbs::ibsCbsEntraNoTotalAPagar(),
        ];
        try {
            $calc = NfeIbsCbs::calcular(
                '100.00',
                $fiscal['aliquota_cbs'] ?? null,
                isset($fiscal['cst_cbs']) ? (string) $fiscal['cst_cbs'] : null,
                isset($fiscal['cclass_trib']) ? (string) $fiscal['cclass_trib'] : null,
            );
        } catch (ValidationException) {
            return $base + [
                'cst' => $fiscal['cst_cbs'] ?? null,
                'cclass_trib' => $fiscal['cclass_trib'] ?? null,
                'pendente' => true,
            ];
        }

        return $base + [
            'cst' => $calc['cst'],
            'cclass_trib' => $calc['cclass_trib'],
            'p_cbs' => $calc['p_cbs'],
            'p_efet_uf' => $calc['p_efet_uf'],
            'p_efet_mun' => $calc['p_efet_mun'],
            'p_efet_cbs' => $calc['p_efet_cbs'],
            'p_red_ibs' => $calc['p_red_ibs'],
            'p_red_cbs' => $calc['p_red_cbs'],
            'pendente' => false,
        ];
    }

    /**
     * @return array{apto: bool, crt_divergente: bool, faltantes: list<string>, mensagem: string}
     */
    public function diagnostico(?Empresa $empresa): array
    {
        $faltantes = [];
        $crtEmp = $empresa?->crt !== null ? (int) $empresa->crt : null;
        $vigente = $this->vigente();
        $divergente = (bool) ($vigente && $crtEmp !== null && (int) $vigente->crt !== $crtEmp);

        if ($crtEmp === null) {
            $faltantes[] = 'CRT da empresa';
        }
        if ($divergente) {
            $faltantes[] = 'Setup com o CRT atual';
        }
        if ($crtEmp !== null && in_array($crtEmp, [2, 3], true)) {
            if (! $vigente) {
                $faltantes[] = 'Setup fiscal ativo';
            } elseif (! $this->completo($vigente)) {
                $faltantes = array_merge($faltantes, $this->faltantes($vigente));
            }
        }
        if ($crtEmp === 1 && NfeSimplesIbsCbs::obrigatorio()) {
            if (! $vigente) {
                $faltantes[] = 'Setup fiscal ativo';
            } else {
                $faltantes = array_merge($faltantes, $this->faltantesSimples($vigente));
            }
        }
        if ($crtEmp === 2 && NfeSimplesIbsCbs::obrigatorio()) {
            $faltantes[] = 'Leiaute CRT 2 a partir de 01/03/2027';
        }

        $apto = $faltantes === [] && $this->apto($empresa);

        return [
            'apto' => $apto,
            'crt_divergente' => $divergente,
            'faltantes' => array_values(array_unique($faltantes)),
            'mensagem' => $apto
                ? 'Setup fiscal apto para emitir NF-e de saída. A entrada continua copiando o XML.'
                : 'Complete o setup fiscal com o contador antes de emitir.',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function salvarRascunho(array $input, Empresa $empresa): SetupFiscal
    {
        if ($empresa->crt === null) {
            throw ValidationException::withMessages(['crt' => 'Informe o CRT da empresa na aba Identificação.']);
        }

        $payload = $this->normalizar($input, (int) $empresa->crt);
        $payload['status'] = self::STATUS_RASCUNHO;
        $payload['crt'] = (int) $empresa->crt;
        $payload['vigente_de'] = null;
        $payload['vigente_ate'] = null;
        $payload['ativado_em'] = null;

        return DB::transaction(function () use ($payload) {
            $rascunho = $this->rascunho();
            if ($rascunho) {
                $rascunho->fill($payload);
                $rascunho->save();

                return $rascunho->fresh();
            }

            return SetupFiscal::query()->create($payload);
        });
    }

    public function ativar(Empresa $empresa): SetupFiscal
    {
        if ($empresa->crt === null) {
            throw ValidationException::withMessages(['crt' => 'Informe o CRT da empresa na aba Identificação.']);
        }

        $rascunho = $this->rascunho();
        if (! $rascunho) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'Salve o rascunho do setup fiscal antes de ativar.',
            ]);
        }
        if ((int) $rascunho->crt !== (int) $empresa->crt) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'O rascunho está em outro CRT. Salve de novo com o regime atual da empresa.',
            ]);
        }
        if (($rascunho->ipi_modo ?? '') === 'tributado') {
            throw ValidationException::withMessages([
                'ipi_modo' => 'IPI tributado entra no total da NF e nos títulos. Ative o setup não tributado; o destaque de IPI espera o FAT, os títulos e o checkout alinhados.',
            ]);
        }
        $faltantes = $this->faltantes($rascunho);
        if ($faltantes !== []) {
            throw ValidationException::withMessages([
                'setup_fiscal' => 'Setup incompleto: '.implode(', ', $faltantes).'.',
            ]);
        }

        return DB::transaction(function () use ($rascunho) {
            $hoje = now()->toDateString();
            $vigente = $this->vigente();
            if ($vigente) {
                $vigente->status = self::STATUS_ENCERRADO;
                $vigente->vigente_ate = $hoje;
                $vigente->save();
            }

            $rascunho->status = self::STATUS_ATIVO;
            $rascunho->vigente_de = $hoje;
            $rascunho->vigente_ate = null;
            $rascunho->ativado_em = now();
            $rascunho->save();

            return $rascunho->fresh();
        });
    }

    public function completo(SetupFiscal $setup): bool
    {
        return $this->faltantes($setup) === [];
    }

    /**
     * @return list<string>
     */
    public function faltantes(SetupFiscal $setup): array
    {
        $falt = [];
        $crt = (int) $setup->crt;
        if (trim((string) $setup->nat_op) === '') {
            $falt[] = 'natureza da operação';
        }
        if (strlen(preg_replace('/\D/', '', (string) $setup->cfop_interna) ?: '') !== 4) {
            $falt[] = 'CFOP interno';
        }
        if (strlen(preg_replace('/\D/', '', (string) $setup->cfop_interestadual) ?: '') !== 4) {
            $falt[] = 'CFOP interestadual';
        }

        if (in_array($crt, [1, 4], true)) {
            $csosn = preg_replace('/\D/', '', (string) $setup->csosn) ?: '';
            if (! in_array($csosn, self::CSOSN_PERMITIDOS, true)) {
                $falt[] = 'CSOSN';
            }
            if ($crt === 1 && NfeSimplesIbsCbs::obrigatorio()) {
                $falt = array_merge($falt, $this->faltantesSimples($setup));
            }

            return $falt;
        }

        $cstIcms = str_pad(substr(preg_replace('/\D/', '', (string) $setup->cst_icms) ?: '', 0, 2), 2, '0', STR_PAD_LEFT);
        if ($cstIcms === '00' && ($setup->icms_modo ?? '') === 'beneficio') {
            $falt[] = 'CST ICMS de benefício';
        }
        if (($setup->icms_modo ?? 'tributado') === 'tributado') {
            if ($setup->aliquota_icms_interna === null || $setup->aliquota_icms_interna === '') {
                $falt[] = 'alíquota ICMS interna';
            }
            if ($setup->aliquota_icms_interestadual === null || $setup->aliquota_icms_interestadual === '') {
                $falt[] = 'alíquota ICMS interestadual';
            }
        }
        if (($setup->icms_modo ?? '') === 'beneficio' && trim((string) $setup->base_legal_icms) === '') {
            $falt[] = 'base legal do ICMS';
        }

        if ($crt === 3) {
            $cstPis = str_pad(substr(preg_replace('/\D/', '', (string) $setup->cst_pis) ?: '', 0, 2), 2, '0', STR_PAD_LEFT);
            $cstCof = str_pad(substr(preg_replace('/\D/', '', (string) $setup->cst_cofins) ?: '', 0, 2), 2, '0', STR_PAD_LEFT);
            if (in_array($cstPis, ['01', '02'], true) && ($setup->aliquota_pis === null || $setup->aliquota_pis === '')) {
                $falt[] = 'alíquota PIS';
            }
            if (in_array($cstCof, ['01', '02'], true) && ($setup->aliquota_cofins === null || $setup->aliquota_cofins === '')) {
                $falt[] = 'alíquota COFINS';
            }

            $cstIpi = str_pad(substr(preg_replace('/\D/', '', (string) $setup->cst_ipi) ?: '', 0, 2), 2, '0', STR_PAD_LEFT);
            $cEnq = preg_replace('/\D/', '', (string) $setup->c_enq) ?: '';
            if (strlen(preg_replace('/\D/', '', (string) $setup->cst_ipi) ?: '') !== 2) {
                $falt[] = 'CST IPI';
            } elseif (($setup->ipi_modo ?? 'nao_tributado') === 'nao_tributado' && ! in_array($cstIpi, NfeIpiSaida::CST_NT, true)) {
                $falt[] = 'CST IPI não tributado';
            } elseif (($setup->ipi_modo ?? '') === 'tributado' && ! in_array($cstIpi, NfeIpiSaida::CST_TRIB, true)) {
                $falt[] = 'CST IPI tributado';
            }
            if (strlen($cEnq) !== 3) {
                $falt[] = 'código de enquadramento IPI';
            }
            if (($setup->ipi_modo ?? '') === 'tributado' && ($setup->aliquota_ipi === null || $setup->aliquota_ipi === '')) {
                $falt[] = 'alíquota IPI';
            }

            try {
                NfeIbsCbs::classificar(
                    $setup->cst_cbs !== null ? (string) $setup->cst_cbs : null,
                    $setup->cclass_trib !== null ? (string) $setup->cclass_trib : null,
                );
            } catch (ValidationException $e) {
                $msgs = $e->errors();
                if (isset($msgs['cst_cbs'])) {
                    $falt[] = 'CST IBS/CBS';
                }
                if (isset($msgs['cclass_trib'])) {
                    $falt[] = 'cClassTrib';
                }
            }
        }

        return $falt;
    }

    /**
     * @return array<string, mixed>
     */
    private function seedSimples(int $crt, string $status): array
    {
        $row = [
            'status' => $status,
            'crt' => $crt,
            'operacao' => self::OPERACAO_VENDA_REV,
            'nat_op' => self::NAT_OP_PADRAO,
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '102',
            'icms_modo' => 'csosn',
            'cst_pis' => '07',
            'cst_cofins' => '07',
            'pis_cofins_modo' => 'simples',
            'ipi_modo' => 'nao_tributado',
        ];
        if ($status === self::STATUS_ATIVO) {
            $row['vigente_de'] = now()->toDateString();
            $row['ativado_em'] = now();
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function seedRascunhoRegime(int $crt): array
    {
        return [
            'status' => self::STATUS_RASCUNHO,
            'crt' => $crt,
            'operacao' => self::OPERACAO_VENDA_REV,
            'nat_op' => self::NAT_OP_PADRAO,
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'cst_icms' => '00',
            'icms_modo' => 'tributado',
            'cst_pis' => $crt === 2 ? '07' : '01',
            'cst_cofins' => $crt === 2 ? '07' : '01',
            'pis_cofins_modo' => $crt === 2 ? 'simples' : null,
            'ipi_modo' => 'nao_tributado',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizar(array $input, int $crt): array
    {
        $nat = trim((string) ($input['nat_op'] ?? self::NAT_OP_PADRAO));
        $cfopInt = $this->cfop4($input['cfop_interna'] ?? '5102', '5102');
        $cfopExt = $this->cfop4($input['cfop_interestadual'] ?? '6102', '6102');
        $ipiModo = (string) ($input['ipi_modo'] ?? 'nao_tributado');
        if (! in_array($ipiModo, ['nao_tributado', 'tributado'], true)) {
            $ipiModo = 'nao_tributado';
        }

        $base = [
            'operacao' => self::OPERACAO_VENDA_REV,
            'nat_op' => $nat !== '' ? mb_substr($nat, 0, 60) : self::NAT_OP_PADRAO,
            'cfop_interna' => $cfopInt,
            'cfop_interestadual' => $cfopExt,
            'ipi_modo' => $ipiModo,
            'cst_ipi' => $this->cst2($input['cst_ipi'] ?? null),
            'c_enq' => $this->digits($input['c_enq'] ?? null, 3),
            'aliquota_ipi' => $this->aliquota($input['aliquota_ipi'] ?? null),
            'cst_cbs' => $this->digits($input['cst_cbs'] ?? null, 3),
            'cclass_trib' => $this->digits($input['cclass_trib'] ?? null, 6),
            'aliquota_cbs' => $this->aliquota($input['aliquota_cbs'] ?? null),
            'c_ativ_sn' => $this->cAtivSn($input['c_ativ_sn'] ?? null),
            'aliquota_ibs_sn' => $this->aliquota($input['aliquota_ibs_sn'] ?? null),
            'aliquota_cbs_sn' => $this->aliquota($input['aliquota_cbs_sn'] ?? null),
        ];

        if (in_array($crt, [1, 4], true)) {
            $csosn = preg_replace('/\D/', '', (string) ($input['csosn'] ?? '102')) ?: '102';
            if (! in_array($csosn, self::CSOSN_PERMITIDOS, true)) {
                $csosn = '102';
            }

            return array_merge($base, [
                'csosn' => $csosn,
                'cst_icms' => null,
                'icms_modo' => 'csosn',
                'aliquota_icms_interna' => null,
                'aliquota_icms_interestadual' => null,
                'base_legal_icms' => null,
                'cst_pis' => '07',
                'cst_cofins' => '07',
                'pis_cofins_modo' => 'simples',
                'aliquota_pis' => null,
                'aliquota_cofins' => null,
            ]);
        }

        $icmsModo = (string) ($input['icms_modo'] ?? 'tributado');
        if (! in_array($icmsModo, ['tributado', 'beneficio'], true)) {
            $icmsModo = 'tributado';
        }
        $cstIcms = $this->cst2($input['cst_icms'] ?? null) ?? ($icmsModo === 'beneficio' ? '40' : '00');
        if ($icmsModo === 'tributado') {
            $cstIcms = $this->cst2($input['cst_icms'] ?? '00') ?? '00';
        }

        $pisModo = (string) ($input['pis_cofins_modo'] ?? ($crt === 2 ? 'simples' : ''));
        if ($crt === 2) {
            $pisModo = 'simples';
        }
        $cstPis = '07';
        $cstCof = '07';
        $aliqPis = null;
        $aliqCof = null;
        if ($crt === 3) {
            if ($pisModo === 'simples') {
                $pisModo = 'nao_cumulativo';
            }
            $cstPis = $this->cst2($input['cst_pis'] ?? '01') ?? '01';
            $cstCof = $this->cst2($input['cst_cofins'] ?? '01') ?? '01';
            $aliqPis = $this->aliquota($input['aliquota_pis'] ?? null);
            $aliqCof = $this->aliquota($input['aliquota_cofins'] ?? null);
            if (! in_array($pisModo, ['cumulativo', 'nao_cumulativo'], true)) {
                $pisModo = null;
            }
        }

        return array_merge($base, [
            'csosn' => null,
            'cst_icms' => $cstIcms,
            'icms_modo' => $icmsModo,
            'aliquota_icms_interna' => $icmsModo === 'tributado' ? $this->aliquota($input['aliquota_icms_interna'] ?? null) : null,
            'aliquota_icms_interestadual' => $icmsModo === 'tributado' ? $this->aliquota($input['aliquota_icms_interestadual'] ?? null) : null,
            'base_legal_icms' => $icmsModo === 'beneficio' ? $this->nullable(mb_substr(trim((string) ($input['base_legal_icms'] ?? '')), 0, 255)) : null,
            'cst_pis' => $cstPis,
            'cst_cofins' => $cstCof,
            'pis_cofins_modo' => $pisModo !== '' ? $pisModo : null,
            'aliquota_pis' => $aliqPis,
            'aliquota_cofins' => $aliqCof,
        ]);
    }

    private function cfop4(mixed $v, string $padrao): string
    {
        $d = preg_replace('/\D/', '', (string) $v) ?: '';

        return strlen($d) === 4 ? $d : $padrao;
    }

    private function cst2(mixed $v): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($v ?? '')) ?: '';
        if ($d === '') {
            return null;
        }

        return str_pad(substr($d, 0, 2), 2, '0', STR_PAD_LEFT);
    }

    private function digits(mixed $v, int $len): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($v ?? '')) ?: '';
        if ($d === '') {
            return null;
        }

        return str_pad(substr($d, 0, $len), $len, '0', STR_PAD_LEFT);
    }

    private function aliquota(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v)) {
            return null;
        }

        return number_format((float) $v, 4, '.', '');
    }

    private function nullable(?string $v): ?string
    {
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    /**
     * @return list<string>
     */
    private function faltantesSimples(SetupFiscal $setup): array
    {
        $falt = [];
        try {
            NfeSimplesIbsCbs::cAtivSn($setup->c_ativ_sn !== null ? (string) $setup->c_ativ_sn : null);
        } catch (ValidationException) {
            $falt[] = 'código de atividade do Simples';
        }
        try {
            NfeIbsCbs::classificar(
                $setup->cst_cbs !== null ? (string) $setup->cst_cbs : null,
                $setup->cclass_trib !== null ? (string) $setup->cclass_trib : null,
            );
        } catch (ValidationException $e) {
            $msgs = $e->errors();
            if (isset($msgs['cst_cbs'])) {
                $falt[] = 'CST IBS/CBS';
            }
            if (isset($msgs['cclass_trib'])) {
                $falt[] = 'cClassTrib';
            }
        }
        if ($setup->aliquota_ibs_sn === null || $setup->aliquota_ibs_sn === '') {
            $falt[] = 'alíquota efetiva do IBS do Simples';
        }
        if ($setup->aliquota_cbs_sn === null || $setup->aliquota_cbs_sn === '') {
            $falt[] = 'alíquota efetiva da CBS do Simples';
        }

        return $falt;
    }

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array<string, mixed>
     */
    private function previaSimples(array $fiscal): array
    {
        try {
            $calc = NfeSimplesIbsCbs::calcular(
                '100.00',
                $fiscal['aliquota_ibs_sn'] ?? null,
                $fiscal['aliquota_cbs_sn'] ?? null,
                isset($fiscal['cst_cbs']) ? (string) $fiscal['cst_cbs'] : null,
                isset($fiscal['cclass_trib']) ? (string) $fiscal['cclass_trib'] : null,
                isset($fiscal['c_ativ_sn']) ? (string) $fiscal['c_ativ_sn'] : null,
            );
        } catch (ValidationException) {
            return [
                'pendente' => true,
                'c_ativ_sn' => $fiscal['c_ativ_sn'] ?? null,
                'cst' => $fiscal['cst_cbs'] ?? null,
                'cclass_trib' => $fiscal['cclass_trib'] ?? null,
                'entra_no_total' => false,
            ];
        }

        return [
            'pendente' => false,
            'c_ativ_sn' => $calc['c_ativ_sn'],
            'cst' => $calc['cst'],
            'cclass_trib' => $calc['cclass_trib'],
            'p_ibs_sn' => $calc['p_ibs_sn'],
            'p_cbs_sn' => $calc['p_cbs_sn'],
            'entra_no_total' => false,
        ];
    }

    private function cAtivSn(mixed $v): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($v ?? '')) ?: '';
        if ($d === '') {
            return null;
        }
        $codigo = str_pad(substr($d, 0, 2), 2, '0', STR_PAD_LEFT);

        return in_array($codigo, NfeSimplesIbsCbs::C_ATIV_SN, true) ? $codigo : null;
    }
}
