<?php

namespace App\Services\Fiscal;

use App\Models\Faturamento;
use App\Models\Titulo;
use App\Services\Financeiro\FaturamentoService;
use App\Support\PadraoDecimal;
use Carbon\Carbon;
use DateTimeInterface;

/**
 * cobr + pag da NF-e de saída — um motor para XML e DANFE.
 * Sinal apropriado + TIT FATURA somam vNF (ADR_FATURAMENTO_COBRANCA · parecer Maná 4.2).
 */
final class NfeCobrancaSaida
{
    /**
     * @return array{
     *   v_nf: string,
     *   ind_pag: int,
     *   fatura: ?array{n_fat: string, v_orig: string, v_desc: string, v_liq: string},
     *   duplicatas: list<array{numero: string, vencimento: string, valor: string}>,
     *   pagamentos: list<array{ind_pag: int, t_pag: string, v_pag: string, x_pag: ?string, forma: ?string}>,
     * }
     */
    public function montar(Faturamento $fat, string $vNf, ?DateTimeInterface $emissao = null): array
    {
        $vNf = PadraoDecimal::roundHalfUp($vNf, PadraoDecimal::SCALE_MONEY);
        $emissao = Carbon::parse($emissao ?? now('America/Sao_Paulo'))->startOfDay();
        $fat->loadMissing(['titulos', 'adiantamentoTitulo']);

        if (bccomp($vNf, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            return [
                'v_nf' => $vNf,
                'ind_pag' => 0,
                'fatura' => null,
                'duplicatas' => [],
                'pagamentos' => [[
                    'ind_pag' => 0,
                    't_pag' => '90',
                    'v_pag' => '0.00',
                    'x_pag' => null,
                    'forma' => null,
                ]],
            ];
        }

        $pecas = $this->pecas($fat, $vNf, $emissao);
        $duplicatas = [];
        $pagamentos = [];
        $indPagNota = 0;

        foreach ($pecas as $i => $peca) {
            $n = (string) ($i + 1);
            $ind = $this->indPagPeca($peca['vencimento'], $emissao);
            if ($ind === 1) {
                $indPagNota = 1;
            }
            $duplicatas[] = [
                'numero' => $n,
                'vencimento' => $peca['vencimento'],
                'valor' => $peca['valor'],
            ];
            $tPag = str_pad(
                (string) FiscalSaidaDefaults::formaPagamentoFocus($peca['forma'], false),
                2,
                '0',
                STR_PAD_LEFT
            );
            $pagamentos[] = [
                'ind_pag' => $ind,
                't_pag' => $tPag,
                'v_pag' => $peca['valor'],
                'x_pag' => $tPag === '99' ? 'Outros' : null,
                'forma' => $peca['forma'],
            ];
        }

        return [
            'v_nf' => $vNf,
            'ind_pag' => $indPagNota,
            'fatura' => [
                'n_fat' => (string) $fat->codigo,
                'v_orig' => $vNf,
                'v_desc' => '0.00',
                'v_liq' => $vNf,
            ],
            'duplicatas' => $duplicatas,
            'pagamentos' => $pagamentos,
        ];
    }

    public function cobrXml(array $cobr): string
    {
        if (($cobr['fatura'] ?? null) === null || ($cobr['duplicatas'] ?? []) === []) {
            return '';
        }

        $fat = $cobr['fatura'];
        $xml = '<cobr><fat>'
            .'<nFat>'.$this->esc(mb_substr((string) $fat['n_fat'], 0, 60)).'</nFat>'
            .'<vOrig>'.$fat['v_orig'].'</vOrig>'
            .'<vDesc>'.$fat['v_desc'].'</vDesc>'
            .'<vLiq>'.$fat['v_liq'].'</vLiq>'
            .'</fat>';

        foreach ($cobr['duplicatas'] as $dup) {
            $xml .= '<dup>'
                .'<nDup>'.$this->esc(str_pad((string) $dup['numero'], 3, '0', STR_PAD_LEFT)).'</nDup>'
                .'<dVenc>'.$dup['vencimento'].'</dVenc>'
                .'<vDup>'.$dup['valor'].'</vDup>'
                .'</dup>';
        }

        return $xml.'</cobr>';
    }

    public function pagXml(array $cobr): string
    {
        $dets = '';
        foreach ($cobr['pagamentos'] as $pag) {
            $xPag = $pag['x_pag'] !== null && $pag['x_pag'] !== ''
                ? '<xPag>'.$this->esc((string) $pag['x_pag']).'</xPag>'
                : '';
            $dets .= '<detPag>'
                .'<indPag>'.(int) $pag['ind_pag'].'</indPag>'
                .'<tPag>'.$pag['t_pag'].'</tPag>'
                .$xPag
                .'<vPag>'.$pag['v_pag'].'</vPag>'
                .'</detPag>';
        }

        return '<pag>'.$dets.'</pag>';
    }

    /**
     * @return list<array{valor: string, vencimento: string, forma: string}>
     */
    private function pecas(Faturamento $fat, string $vNf, Carbon $emissao): array
    {
        $pecas = [];
        $sinal = PadraoDecimal::roundHalfUp((string) ($fat->valor_adiantamento ?? '0'), PadraoDecimal::SCALE_MONEY);
        if (bccomp($sinal, '0', PadraoDecimal::SCALE_MONEY) > 0) {
            $vencSinal = $emissao->toDateString();
            $adi = $fat->adiantamentoTitulo;
            if ($adi instanceof Titulo && $adi->vencimento) {
                $vencSinal = $adi->vencimento->toDateString();
            }
            $pecas[] = [
                'valor' => $sinal,
                'vencimento' => $vencSinal,
                'forma' => $this->formaSinal($fat),
            ];
        }

        $formaFat = strtoupper(trim((string) ($fat->forma_pagamento ?? 'PIX'))) ?: 'PIX';
        foreach ($fat->titulos ?? [] as $titulo) {
            if (! $titulo instanceof Titulo) {
                continue;
            }
            if ($titulo->origem !== FaturamentoService::ORIGEM_FATURA) {
                continue;
            }
            if ($titulo->status === Titulo::STATUS_CANCELADO) {
                continue;
            }
            $valor = PadraoDecimal::roundHalfUp((string) $titulo->valor, PadraoDecimal::SCALE_MONEY);
            if (bccomp($valor, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
                continue;
            }
            $venc = $titulo->vencimento
                ? $titulo->vencimento->toDateString()
                : $emissao->toDateString();
            $pecas[] = [
                'valor' => $valor,
                'vencimento' => $venc,
                'forma' => $formaFat,
            ];
        }

        if ($pecas === []) {
            $pecas[] = [
                'valor' => $vNf,
                'vencimento' => $emissao->toDateString(),
                'forma' => $formaFat,
            ];
        }

        return $this->ajustarSoma($pecas, $vNf);
    }

    /**
     * @param  list<array{valor: string, vencimento: string, forma: string}>  $pecas
     * @return list<array{valor: string, vencimento: string, forma: string}>
     */
    private function ajustarSoma(array $pecas, string $vNf): array
    {
        $soma = '0.00';
        foreach ($pecas as $p) {
            $soma = PadraoDecimal::roundHalfUp(
                bcadd($soma, $p['valor'], PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
        }
        $diff = PadraoDecimal::roundHalfUp(
            bcsub($vNf, $soma, PadraoDecimal::SCALE_MONEY + 2),
            PadraoDecimal::SCALE_MONEY
        );
        if (bccomp($diff, '0', PadraoDecimal::SCALE_MONEY) === 0) {
            return $pecas;
        }

        $last = count($pecas) - 1;
        $pecas[$last]['valor'] = PadraoDecimal::roundHalfUp(
            bcadd($pecas[$last]['valor'], $diff, PadraoDecimal::SCALE_MONEY + 2),
            PadraoDecimal::SCALE_MONEY
        );
        if (bccomp($pecas[$last]['valor'], '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            // Diff engoliu a última peça — redistribui no vNF numa peça única.
            return [[
                'valor' => $vNf,
                'vencimento' => $pecas[0]['vencimento'],
                'forma' => $pecas[0]['forma'],
            ]];
        }

        return $pecas;
    }

    private function formaSinal(Faturamento $fat): string
    {
        // Sinal do ORC é PIX (ADR_ORC_ADIANTAMENTO_PIX).
        unset($fat);

        return 'PIX';
    }

    private function indPagPeca(string $vencimento, Carbon $emissao): int
    {
        $venc = Carbon::parse($vencimento)->startOfDay();

        return $venc->greaterThan($emissao) ? 1 : 0;
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
