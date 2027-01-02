<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\SetupFiscal;
use App\Services\A1\CertificadoA1Service;
use App\Support\Cnpj;

/**
 * Foto só leitura do setup fiscal vigente.
 * Fonte da NF-e: SetupFiscalService::previaSaida + ProdutoFiscalResolver.
 * GET não grava seed, rascunho nem A1.
 */
final class FichaFiscalService
{
    private const EXCECAO_LIMITE = 8;

    public function __construct(
        private readonly SetupFiscalService $setups,
        private readonly CertificadoA1Service $a1,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(?Empresa $empresa): array
    {
        $crt = $empresa?->crt !== null ? (int) $empresa->crt : 0;
        $vigente = $this->setups->vigente();
        $rascunho = $this->setups->rascunho();
        $setupFaltantes = $this->faltantesSetup($empresa, $vigente);
        $previa = $this->setups->previaSaida($empresa);
        $a1 = $this->a1Publico($empresa);
        $faltantes = $this->faltantesEmissao($empresa, $setupFaltantes, $a1);
        $apto = $faltantes === [];
        $produtos = $this->produtos($vigente, $crt);

        return [
            'gerado_em' => now('America/Sao_Paulo')->toIso8601String(),
            'situacao' => [
                'apto' => $apto,
                'frase' => $apto
                    ? 'Pode emitir NF-e de saída. A compra continua copiando o XML.'
                    : 'Ainda não pode emitir. Falta: '.implode(' · ', $faltantes).'.',
                'faltantes' => $faltantes,
            ],
            'emitente' => $this->emitente($empresa),
            'setup' => [
                'status' => $vigente?->status,
                'vigente_de' => $vigente?->vigente_de?->toDateString(),
                'crt' => $vigente?->crt,
                'nat_op' => $this->setups->natOp(),
                'operacao' => 'Venda de mercadoria adquirida de terceiros',
                'rascunho_pendente' => (bool) $rascunho,
            ],
            'diagnostico_setup' => [
                'apto' => $setupFaltantes === [],
                'faltantes' => $setupFaltantes,
            ],
            'previa_saida' => $previa,
            'ibs_cbs' => $this->ibsCbs($crt, $previa),
            'compra' => [
                'xml_soberano' => true,
                'frase' => 'O imposto de entrada copia o XML do fornecedor. Este setup não recalcula a compra.',
            ],
            'produtos' => $produtos,
            'a1' => $a1,
            'limites' => $this->limites($crt),
            'leitura' => 'A tabela abaixo é o que a próxima NF leva. O cálculo é o mesmo da emissão. Campo preenchido no produto prevalece.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emitente(?Empresa $empresa): array
    {
        $cnpj = $empresa?->cnpj ? Cnpj::onlyDigits((string) $empresa->cnpj) : '';

        return [
            'codigo' => $empresa?->codigo,
            'razao_social' => $empresa?->razao_social,
            'nome_fantasia' => $empresa?->nome_fantasia,
            'cnpj' => $cnpj !== '' ? Cnpj::format($cnpj) : null,
            'ie' => $empresa?->ie,
            'cnae' => $empresa?->cnae,
            'municipio' => $empresa?->municipio,
            'uf' => $empresa?->uf,
            'crt' => $empresa?->crt !== null ? (int) $empresa->crt : null,
            'crt_rotulo' => $this->crtRotulo($empresa?->crt !== null ? (int) $empresa->crt : null),
        ];
    }

    /**
     * @param  list<string>  $setupFaltantes
     * @param  array<string, mixed>  $a1
     * @return list<string>
     */
    private function faltantesEmissao(?Empresa $empresa, array $setupFaltantes, array $a1): array
    {
        $faltantes = [];
        if (! $empresa) {
            return ['Cadastro da empresa'];
        }
        if (! filled($empresa->cnpj) || ! Cnpj::isValid((string) $empresa->cnpj)) {
            $faltantes[] = 'CNPJ';
        }
        if (! filled($empresa->razao_social)) {
            $faltantes[] = 'Razão social';
        }
        if ($empresa->crt === null) {
            $faltantes[] = 'CRT';
        }
        if (! filled($empresa->ie)) {
            $faltantes[] = 'IE';
        }
        if (! filled($empresa->logradouro) || ! filled($empresa->cep) || ! filled($empresa->uf)) {
            $faltantes[] = 'Endereço';
        }
        if (! filled($empresa->municipio_ibge)) {
            $faltantes[] = 'Município IBGE';
        }
        if (! filled($empresa->email)) {
            $faltantes[] = 'E-mail';
        }
        if (! filled($empresa->telefone)) {
            $faltantes[] = 'Telefone';
        }
        if (! ($empresa->serie_nfe_default > 0)) {
            $faltantes[] = 'Série NF-e';
        }
        foreach ($setupFaltantes as $item) {
            $faltantes[] = $item;
        }
        if (! ($a1['apto'] ?? false)) {
            $faltantes[] = 'Certificado A1';
        }

        return array_values(array_unique($faltantes));
    }

    /**
     * Espelha o diagnóstico do setup sem gravar seed.
     *
     * @return list<string>
     */
    private function faltantesSetup(?Empresa $empresa, ?SetupFiscal $vigente): array
    {
        $faltantes = [];
        $crtEmp = $empresa?->crt !== null ? (int) $empresa->crt : null;
        if ($crtEmp === null) {
            $faltantes[] = 'CRT da empresa';
        }
        if ($vigente && $crtEmp !== null && (int) $vigente->crt !== $crtEmp) {
            $faltantes[] = 'Setup com o CRT atual';
        }
        if ($crtEmp !== null && in_array($crtEmp, [1, 4], true) && ! $vigente) {
            $faltantes[] = 'Setup fiscal ativo';
        }
        if ($crtEmp !== null && in_array($crtEmp, [2, 3], true)) {
            if (! $vigente) {
                $faltantes[] = 'Setup fiscal ativo';
            }
        }
        if ($crtEmp === 1 && NfeSimplesIbsCbs::obrigatorio()) {
            if (! $vigente) {
                $faltantes[] = 'Setup fiscal ativo';
            } elseif (! filled($vigente->c_ativ_sn) || ! filled($vigente->cst_cbs) || ! filled($vigente->cclass_trib)
                || $vigente->aliquota_ibs_sn === null || $vigente->aliquota_cbs_sn === null) {
                $faltantes[] = 'cAtivSN, CST, cClassTrib e alíquotas efetivas do Simples';
            }
        }
        if ($crtEmp === 2 && NfeSimplesIbsCbs::obrigatorio()) {
            $faltantes[] = 'Leiaute CRT 2 a partir de 01/03/2027';
        }
        if ($crtEmp === 3 && $vigente) {
            if (! filled($vigente->cst_icms) || ! filled($vigente->cst_cbs) || ! filled($vigente->cclass_trib)) {
                $faltantes[] = 'CST e classificação do regime normal';
            }
        }

        return array_values(array_unique($faltantes));
    }

    /**
     * @return array<string, mixed>
     */
    private function a1Publico(?Empresa $empresa): array
    {
        $meta = $this->a1->resumoFicha($empresa);
        if (! $meta) {
            return [
                'presente' => false,
                'apto' => false,
                'status' => null,
                'valido_ate' => null,
                'cnpj_identico' => null,
                'frase' => 'Sem certificado A1 no cofre.',
            ];
        }

        $apto = $this->a1->aptoOperacional($empresa);
        $ate = isset($meta['valido_ate']) ? substr((string) $meta['valido_ate'], 0, 10) : null;
        $cnpjOk = $meta['cnpj_identico'] ?? null;
        $status = (string) ($meta['status'] ?? '');
        $frase = $apto
            ? 'A1 vigente até '.($ate ? $this->dataBr($ate) : '—').'. CNPJ confere com a empresa.'
            : 'A1 '.$this->statusA1($status).($cnpjOk === false ? '. CNPJ diverge da empresa.' : '.');

        return [
            'presente' => true,
            'apto' => $apto,
            'status' => $status !== '' ? $status : null,
            'valido_ate' => $ate,
            'cnpj_identico' => $cnpjOk,
            'frase' => $frase,
        ];
    }

    /**
     * @param  array<string, mixed>  $previa
     * @return array<string, mixed>
     */
    private function ibsCbs(int $crt, array $previa): array
    {
        $interna = is_array($previa['interna'] ?? null) ? $previa['interna'] : [];
        if ($crt === 4) {
            return [
                'entra_na_nf' => false,
                'frase' => 'MEI não informa IBS/CBS na NF-e.',
            ];
        }
        if ($crt === 1 && ! NfeSimplesIbsCbs::obrigatorio()) {
            return [
                'entra_na_nf' => false,
                'frase' => 'Até 28/02/2027 a NF do Simples sai sem IBS/CBS. Grave cAtivSN e as alíquotas efetivas antes de 01/03.',
            ];
        }
        if ($crt === 1) {
            $sn = is_array($interna['simples_sn'] ?? null) ? $interna['simples_sn'] : [];
            $pendente = (bool) ($sn['pendente'] ?? true);

            return [
                'entra_na_nf' => true,
                'frase' => $pendente
                    ? 'A partir de 01/03/2027 o Simples exige cAtivSN, CST, cClassTrib e alíquotas efetivas do contador. Fora do total a pagar.'
                    : 'NF leva o grupo do Simples (cAtivSN '.$this->dash($sn['c_ativ_sn'] ?? $interna['c_ativ_sn'] ?? null).'). Destaque no DAS, fora do total a pagar.',
            ];
        }
        if ($crt === 3) {
            $tab = NfeIbsCbs::tabela();

            return [
                'entra_na_nf' => true,
                'frase' => 'CRT 3 destaca IBS UF '.$tab['p_uf'].'%, município '.$tab['p_mun'].'% e CBS '.$tab['p_cbs'].'% ('.$tab['fonte'].'). Fora do total a pagar.',
            ];
        }
        if ($crt === 2) {
            return [
                'entra_na_nf' => false,
                'frase' => NfeSimplesIbsCbs::obrigatorio()
                    ? 'CRT 2 a partir de 01/03/2027 espera o leiaute de sublimite.'
                    : 'CRT 2: ICMS com CST; PIS/COFINS 07. IBS/CBS do sublimite ainda não entra nesta ficha.',
            ];
        }

        return [
            'entra_na_nf' => false,
            'frase' => 'Informe o CRT da empresa para ver a regra de IBS/CBS.',
        ];
    }

    /**
     * @return array{total: int, usam_setup: int, excecoes_total: int, excecoes: list<array{codigo: string, descricao: string, campos: string}>}
     */
    private function produtos(?SetupFiscal $setup, int $crt): array
    {
        $rows = Produto::query()->where('ativo', true)->orderBy('codigo')->get();
        $excecoes = [];
        foreach ($rows as $produto) {
            $campos = $this->camposExcecao($produto, $setup, $crt);
            if ($campos === []) {
                continue;
            }
            $excecoes[] = [
                'codigo' => (string) $produto->codigo,
                'descricao' => (string) $produto->descricao,
                'campos' => implode(', ', $campos),
            ];
        }

        $total = $rows->count();
        $n = count($excecoes);

        return [
            'total' => $total,
            'usam_setup' => $total - $n,
            'excecoes_total' => $n,
            'excecoes' => array_slice($excecoes, 0, self::EXCECAO_LIMITE),
        ];
    }

    /**
     * @return list<string>
     */
    private function camposExcecao(Produto $produto, ?SetupFiscal $setup, int $crt): array
    {
        $campos = [];
        $usaCsosn = in_array($crt, [1, 4], true);
        $this->diff($campos, 'CFOP', $produto->cfop_saida_padrao, $setup?->cfop_interna);
        if ($usaCsosn) {
            $this->diff($campos, 'CSOSN', $produto->csosn, $setup?->csosn ?: ProdutoFiscalResolver::CSOSN_DEFAULT);
        } else {
            $this->diff($campos, 'CST ICMS', $produto->cst_icms, $setup?->cst_icms);
            $this->diffAliq($campos, 'Alíq. ICMS', $produto->aliquota_icms, $setup?->aliquota_icms_interna);
        }
        $pisSetup = $usaCsosn || $crt === 2 ? ProdutoFiscalResolver::CST_PIS_SIMPLES : ($setup?->cst_pis);
        $cofinsSetup = $usaCsosn || $crt === 2 ? ProdutoFiscalResolver::CST_COFINS_SIMPLES : ($setup?->cst_cofins);
        $this->diff($campos, 'CST PIS', $produto->cst_pis, $pisSetup);
        $this->diff($campos, 'CST COFINS', $produto->cst_cofins, $cofinsSetup);
        if (! $usaCsosn && $crt !== 2) {
            $this->diffAliq($campos, 'Alíq. PIS', $produto->aliquota_pis, $setup?->aliquota_pis);
            $this->diffAliq($campos, 'Alíq. COFINS', $produto->aliquota_cofins, $setup?->aliquota_cofins);
        }
        $this->diff($campos, 'CST IBS/CBS', $produto->cst_cbs, $setup?->cst_cbs);
        $this->diff($campos, 'cClassTrib', $produto->cclass_trib, $setup?->cclass_trib);
        $this->diffAliq($campos, 'Alíq. CBS', $produto->aliquota_cbs, $setup?->aliquota_cbs);

        return $campos;
    }

    /**
     * @param  list<string>  $campos
     */
    private function diff(array &$campos, string $rotulo, mixed $sku, mixed $setup): void
    {
        $a = preg_replace('/\D/', '', (string) ($sku ?? '')) ?: '';
        if ($a === '') {
            return;
        }
        $b = preg_replace('/\D/', '', (string) ($setup ?? '')) ?: '';
        if ($a !== $b) {
            $campos[] = $rotulo.' '.$a;
        }
    }

    /**
     * @param  list<string>  $campos
     */
    private function diffAliq(array &$campos, string $rotulo, mixed $sku, mixed $setup): void
    {
        if ($sku === null || $sku === '') {
            return;
        }
        if (! is_numeric($sku)) {
            return;
        }
        $a = number_format((float) $sku, 4, '.', '');
        $b = ($setup === null || $setup === '') ? '' : number_format((float) $setup, 4, '.', '');
        if ($a !== $b) {
            $campos[] = $rotulo.' '.$a;
        }
    }

    /**
     * @return list<array{item: string, situacao: string}>
     */
    private function limites(int $crt): array
    {
        return [
            ['item' => 'ICMS-ST, DIFAL e FCP', 'situacao' => 'Não calculados neste setup'],
            ['item' => 'IPI tributado no total', 'situacao' => 'Bloqueado até o FAT alinhar'],
            ['item' => 'CFOP ou alíquota por UF', 'situacao' => 'Só mesma UF e outra UF'],
            ['item' => 'CRT 2 a partir de março', 'situacao' => 'Leiaute próprio ainda não entra'],
        ];
    }

    private function crtRotulo(?int $crt): string
    {
        return match ($crt) {
            1 => '1 — Simples Nacional',
            2 => '2 — Simples excesso sublimite',
            3 => '3 — Regime Normal',
            4 => '4 — MEI',
            default => 'CRT não informado',
        };
    }

    private function statusA1(string $status): string
    {
        return match ($status) {
            'VIGENTE' => 'vigente',
            'A_VENCER' => 'a vencer',
            'VENCIDO' => 'vencido',
            default => $status !== '' ? strtolower($status) : 'inapto',
        };
    }

    private function dataBr(string $ymd): string
    {
        $p = explode('-', $ymd);

        return count($p) === 3 ? $p[2].'/'.$p[1].'/'.$p[0] : $ymd;
    }

    private function dash(mixed $v): string
    {
        $s = trim((string) ($v ?? ''));

        return $s !== '' ? $s : '—';
    }
}
