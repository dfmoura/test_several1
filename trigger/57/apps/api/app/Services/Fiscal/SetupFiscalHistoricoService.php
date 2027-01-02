<?php

namespace App\Services\Fiscal;

use App\Models\AuditoriaEvento;
use App\Models\SetupFiscal;
use Illuminate\Support\Carbon;

/**
 * Histórico só leitura do setup fiscal.
 * Fonte: auditoria_eventos (setup_fiscal.*) e vigências sem evento (seed).
 * GET não grava seed, rascunho nem auditoria. Não devolve JSON bruto.
 */
final class SetupFiscalHistoricoService
{
    public const ACAO_RASCUNHO = 'setup_fiscal.rascunho';

    public const ACAO_ATIVAR = 'setup_fiscal.ativar';

    /** @var list<string> */
    public const CAMPOS_AUDITORIA = [
        'crt',
        'status',
        'nat_op',
        'cfop_interna',
        'cfop_interestadual',
        'csosn',
        'cst_icms',
        'icms_modo',
        'aliquota_icms_interna',
        'aliquota_icms_interestadual',
        'base_legal_icms',
        'cst_pis',
        'cst_cofins',
        'pis_cofins_modo',
        'aliquota_pis',
        'aliquota_cofins',
        'ipi_modo',
        'cst_ipi',
        'c_enq',
        'aliquota_ipi',
        'cst_cbs',
        'cclass_trib',
        'aliquota_cbs',
        'c_ativ_sn',
        'aliquota_ibs_sn',
        'aliquota_cbs_sn',
        'vigente_de',
    ];

    /** @var list<string> */
    private const CAMPOS_CODIGO = [
        'crt',
        'nat_op',
        'cfop_interna',
        'cfop_interestadual',
        'csosn',
        'cst_icms',
        'icms_modo',
        'aliquota_icms_interna',
        'aliquota_icms_interestadual',
        'cst_pis',
        'cst_cofins',
        'pis_cofins_modo',
        'aliquota_pis',
        'aliquota_cofins',
        'ipi_modo',
        'cst_ipi',
        'c_enq',
        'aliquota_ipi',
        'cst_cbs',
        'cclass_trib',
        'aliquota_cbs',
        'c_ativ_sn',
        'aliquota_ibs_sn',
        'aliquota_cbs_sn',
    ];

    private const LIMITE_EVENTOS = 80;

    /**
     * @return array<string, mixed>
     */
    public static function recorteAuditoria(SetupFiscal $setup): array
    {
        $recorte = [];
        foreach (self::CAMPOS_AUDITORIA as $campo) {
            $valor = $setup->getAttribute($campo);
            if ($valor instanceof Carbon) {
                $recorte[$campo] = $valor->toDateString();

                continue;
            }
            $recorte[$campo] = $valor;
        }

        return $recorte;
    }

    /**
     * @return array{linhas: list<array<string, mixed>>, aviso: string|null}
     */
    public function listar(): array
    {
        $setups = SetupFiscal::query()->orderBy('id')->get()->keyBy('id');
        $eventos = AuditoriaEvento::query()
            ->whereIn('acao', [self::ACAO_RASCUNHO, self::ACAO_ATIVAR])
            ->orderByDesc('id')
            ->limit(self::LIMITE_EVENTOS)
            ->get();

        $ativacoesComEvento = [];
        $linhas = [];

        foreach ($eventos as $evento) {
            $alvoId = $evento->alvo_id !== null ? (int) $evento->alvo_id : 0;
            if ($evento->acao === self::ACAO_ATIVAR && $alvoId > 0) {
                $ativacoesComEvento[$alvoId] = true;
            }

            $depois = is_array($evento->after) ? $evento->after : [];
            $antes = is_array($evento->before) ? $evento->before : null;
            if ($evento->acao === self::ACAO_ATIVAR && $alvoId > 0 && $setups->has($alvoId)) {
                $depois = $this->completarAtivacao($depois, $setups->get($alvoId));
            }

            $quando = $evento->created_at?->toIso8601String() ?? '';
            $linhas[] = [
                'id' => 'evt-'.$evento->id,
                'quando' => $quando,
                'o_que' => $evento->acao === self::ACAO_ATIVAR ? 'Ativou o setup' : 'Salvou rascunho',
                'quem' => $this->quem($evento->actor_email),
                'resumo' => $this->resumo($depois, $antes, $evento->acao === self::ACAO_RASCUNHO && $antes === null),
                '_ordem' => $evento->created_at?->getTimestamp() ?? 0,
                '_seq' => (int) $evento->id,
            ];
        }

        foreach ($setups as $setup) {
            if (! in_array($setup->status, [SetupFiscalService::STATUS_ATIVO, SetupFiscalService::STATUS_ENCERRADO], true)) {
                continue;
            }
            if (isset($ativacoesComEvento[(int) $setup->id])) {
                continue;
            }

            $quandoFonte = $setup->ativado_em ?? $setup->created_at;
            $linhas[] = [
                'id' => 'vig-'.$setup->id,
                'quando' => $quandoFonte?->toIso8601String() ?? '',
                'o_que' => 'Setup passou a valer',
                'quem' => '—',
                'resumo' => $this->resumo($setup->toArray(), null, false),
                '_ordem' => $quandoFonte?->getTimestamp() ?? 0,
                '_seq' => (int) $setup->id,
            ];
        }

        usort($linhas, static function (array $a, array $b): int {
            if ($a['_ordem'] !== $b['_ordem']) {
                return $b['_ordem'] <=> $a['_ordem'];
            }

            return $b['_seq'] <=> $a['_seq'];
        });

        $linhas = array_map(static function (array $linha): array {
            unset($linha['_ordem'], $linha['_seq']);

            return $linha;
        }, $linhas);

        $aviso = null;
        if ($linhas === []) {
            $aviso = 'Ainda não há setup fiscal nesta instalação.';
        } elseif ($eventos->isEmpty()) {
            $aviso = 'O setup atual nasceu na instalação. Não há rastro de quem salvou ou ativou naquela data.';
        }

        return [
            'linhas' => $linhas,
            'aviso' => $aviso,
        ];
    }

    /**
     * @param  array<string, mixed>  $depois
     * @return array<string, mixed>
     */
    private function completarAtivacao(array $depois, SetupFiscal $setup): array
    {
        $recorte = self::recorteAuditoria($setup);
        foreach ($recorte as $campo => $valor) {
            if (! array_key_exists($campo, $depois) || $depois[$campo] === null || $depois[$campo] === '') {
                $depois[$campo] = $valor;
            }
        }

        return $depois;
    }

    /**
     * @param  array<string, mixed>  $depois
     */
    private function resumo(array $depois, ?array $antes, bool $primeiroRascunho): string
    {
        $partes = [];
        $crt = $depois['crt'] ?? null;
        if ($crt !== null && $crt !== '') {
            $partes[] = 'CRT '.$crt;
        }
        $csosn = $this->texto($depois['csosn'] ?? null);
        $cst = $this->texto($depois['cst_icms'] ?? null);
        if ($csosn !== '') {
            $partes[] = 'CSOSN '.$csosn;
        } elseif ($cst !== '') {
            $partes[] = 'CST '.$cst;
        }
        $interna = $this->texto($depois['cfop_interna'] ?? null);
        $inter = $this->texto($depois['cfop_interestadual'] ?? null);
        if ($interna !== '' && $inter !== '') {
            $partes[] = $interna.'/'.$inter;
        } elseif ($interna !== '') {
            $partes[] = 'CFOP '.$interna;
        }
        $cAtiv = $this->texto($depois['c_ativ_sn'] ?? null);
        if ($cAtiv !== '') {
            $partes[] = 'cAtivSN '.$cAtiv;
        }

        if ($primeiroRascunho) {
            $partes[] = 'Primeiro rascunho';
        } elseif ($this->semMudancaCodigo($antes, $depois)) {
            $partes[] = 'Sem mudança de código';
        }

        return $partes === [] ? '—' : implode(' · ', $partes);
    }

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>  $depois
     */
    private function semMudancaCodigo(?array $antes, array $depois): bool
    {
        if ($antes === null) {
            return false;
        }

        $comparados = 0;
        foreach (self::CAMPOS_CODIGO as $campo) {
            if (! array_key_exists($campo, $antes) || ! array_key_exists($campo, $depois)) {
                continue;
            }
            $comparados++;
            if ($this->norm($antes[$campo]) !== $this->norm($depois[$campo])) {
                return false;
            }
        }

        return $comparados > 0;
    }

    private function quem(?string $email): string
    {
        $email = trim((string) $email);

        return $email !== '' ? $email : '—';
    }

    private function texto(mixed $valor): string
    {
        return trim((string) ($valor ?? ''));
    }

    private function norm(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }
        if (is_bool($valor)) {
            return $valor ? '1' : '0';
        }
        if (is_numeric($valor)) {
            return rtrim(rtrim(sprintf('%.4F', (float) $valor), '0'), '.');
        }

        return trim((string) $valor);
    }
}
