<?php

namespace App\Http\Controllers;

use App\Models\DocumentoEntrada;
use App\Models\DocumentoFiscalSaida;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Titulo;
use App\Models\Venda;
use App\Services\Dfe\DfeCaixaService;
use App\Services\Empresa\EmpresaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Resumo do painel em 1 round-trip — evita fan-out de 8+ APIs no Lightsail 2GB.
 */
class PainelController extends Controller
{
    public function __construct(
        private readonly EmpresaService $empresas,
        private readonly DfeCaixaService $dfe,
    ) {}

    public function __invoke(): JsonResponse
    {
        $user = request()->user();
        $out = [
            'health' => $this->healthLite(),
            'empresa' => null,
            'aptidao' => null,
            'snap' => [
                'na_caixa' => 0,
                'em_conferencia' => 0,
                'lancadas' => 0,
                'clientes' => 0,
                'saldos' => 0,
                'vendas' => 0,
                'vendas_rascunho' => 0,
                'vendas_confirmadas' => 0,
                'vendas_faturadas' => 0,
                'fats_emitiveis' => 0,
                'fats_rejeitados' => 0,
                'titulos_abertos' => 0,
                'has_entradas' => false,
                'has_estoque' => false,
                'has_vendas' => false,
                'has_faturamento' => false,
                'has_financeiro' => false,
            ],
        ];

        if ($user && ($user->canPermission('empresa.gerir')
            || $user->canPermission('entradas.ler')
            || $user->canPermission('vendas.ler')
            || $user->canPermission('estoque.ler'))) {
            try {
                $empresa = \App\Models\Empresa::query()->first();
                $out['empresa'] = $empresa;
                $out['aptidao'] = $this->empresas->aptidao($empresa);
            } catch (Throwable) {
                /* */
            }
        }

        if ($user?->canPermission('entradas.ler')) {
            $out['snap']['has_entradas'] = true;
            try {
                $st = $this->dfe->status();
                $out['snap']['na_caixa'] = (int) ($st['caixa']['na_caixa'] ?? 0);
            } catch (Throwable) {
                $out['snap']['na_caixa'] = (int) DocumentoEntrada::query()->where('status', 'NA_CAIXA')->count();
            }
            $counts = DocumentoEntrada::query()
                ->select('status', DB::raw('count(*) as c'))
                ->groupBy('status')
                ->pluck('c', 'status');
            $out['snap']['em_conferencia'] = (int) ($counts['EM_CONFERENCIA'] ?? 0);
            $out['snap']['lancadas'] = (int) ($counts['LANCADO'] ?? 0);
        }

        if ($user?->canPermission('parceiros.ler')) {
            $out['snap']['clientes'] = (int) Parceiro::query()
                ->whereIn('papel', ['CLIENTE', 'AMBOS'])
                ->count();
        }

        if ($user?->canPermission('estoque.ler')) {
            $out['snap']['has_estoque'] = true;
            $out['snap']['saldos'] = (int) EstoqueSaldo::query()->where('qtde', '>', 0)->count();
        }

        if ($user?->canPermission('vendas.ler')) {
            $out['snap']['has_vendas'] = true;
            $vc = Venda::query()
                ->select('status', DB::raw('count(*) as c'))
                ->groupBy('status')
                ->pluck('c', 'status');
            $out['snap']['vendas_rascunho'] = (int) ($vc['RASCUNHO'] ?? 0);
            $out['snap']['vendas_confirmadas'] = (int) ($vc['CONFIRMADA'] ?? 0);
            $out['snap']['vendas_faturadas'] = (int) ($vc['FATURADA'] ?? 0);
            $out['snap']['vendas'] = array_sum(array_map('intval', $vc->all()));
        }

        if ($user && ($user->canPermission('faturamento.escrever')
            || $user->canPermission('financeiro.ler')
            || $user->canPermission('vendas.ler'))) {
            $out['snap']['has_faturamento'] = true;
            $out['snap']['fats_emitiveis'] = (int) Faturamento::query()
                ->where('status', 'CONFIRMADO')
                ->whereHas('dfs', fn ($q) => $q->where('status', '!=', 'AUTORIZADO'))
                ->count();
            $out['snap']['fats_rejeitados'] = (int) DocumentoFiscalSaida::query()
                ->where('status', 'REJEITADO')
                ->count();
        }

        if ($user?->canPermission('financeiro.ler')) {
            $out['snap']['has_financeiro'] = true;
            $out['snap']['titulos_abertos'] = (int) Titulo::query()->where('status', 'ABERTO')->count();
        }

        return response()->json($out);
    }

    /**
     * @return array{status: string}
     */
    private function healthLite(): array
    {
        try {
            DB::select('select 1');

            return ['status' => 'ok'];
        } catch (Throwable) {
            return ['status' => 'degraded'];
        }
    }
}
