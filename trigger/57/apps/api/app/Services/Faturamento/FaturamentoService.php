<?php

namespace App\Services\Faturamento;

use App\Models\DocumentoFiscalSaida;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Produto;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Models\VendaItem;
use App\Services\Parceiros\ClienteAptidao;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Faturamento comercial + TIT + DFS planejado (ADR-009).
 * Não emite SEFAZ e não move estoque nesta fatia (BL-012).
 */
final class FaturamentoService
{
    public function __construct(private readonly ClienteAptidao $aptidao) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Venda $venda, int $parcelas = 1, int $diasPrimeira = 0): array
    {
        $venda = $this->assertAptaParaFaturar($venda, lock: false);
        $parcelas = $this->clampParcelas($parcelas);
        $diasPrimeira = max(0, $diasPrimeira);
        $titulos = $this->planejarTitulos((string) $venda->total, $parcelas, $diasPrimeira);

        return [
            'venda' => [
                'id' => $venda->id,
                'codigo' => $venda->codigo,
                'status' => $venda->status,
                'total' => (string) $venda->total,
            ],
            'cliente' => [
                'id' => $venda->cliente?->id,
                'nome' => $venda->cliente?->nome,
                'documento' => $venda->cliente?->documento,
                'apto_nfe' => true,
            ],
            'titulos_planejados' => $titulos,
            'dfs' => [
                'tipo' => 'NFE',
                'status' => 'PLANEJADO',
                'nota' => 'Emissão oficial na BL-012. FAT não espera SEFAZ.',
            ],
            'natureza_gerencial' => '1.01.02',
            'avisos' => [
                'Estoque não baixa no FAT — só na autorização oficial da NF-e.',
                'Títulos nascem abertos independentemente da emissão fiscal.',
            ],
        ];
    }

    public function faturar(Venda $venda, User $user, int $parcelas = 1, int $diasPrimeira = 0): Faturamento
    {
        $parcelas = $this->clampParcelas($parcelas);
        $diasPrimeira = max(0, $diasPrimeira);

        return DB::transaction(function () use ($venda, $user, $parcelas, $diasPrimeira) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->load(['itens', 'cliente']);
            $this->assertAptaParaFaturar($venda, lock: true);

            $existente = Faturamento::query()
                ->where('venda_id', $venda->id)
                ->where('status', 'CONFIRMADO')
                ->lockForUpdate()
                ->first();
            if ($existente) {
                throw ValidationException::withMessages([
                    'venda' => 'Já existe FAT vigente para esta venda.',
                ]);
            }

            $fat = Faturamento::query()->create([
                'codigo' => $this->nextCodigo('FAT-', Faturamento::class),
                'venda_id' => $venda->id,
                'parceiro_id' => $venda->parceiro_id,
                'status' => 'CONFIRMADO',
                'total' => $venda->total,
                'parcelas' => $parcelas,
                'dias_primeira' => $diasPrimeira,
                'natureza_gerencial' => '1.01.02',
                'confirmado_em' => now(),
                'confirmado_by' => $user->id,
            ]);

            foreach ($this->planejarTitulos((string) $venda->total, $parcelas, $diasPrimeira) as $t) {
                Titulo::query()->create([
                    'codigo' => $this->nextCodigo('TIT-', Titulo::class),
                    'faturamento_id' => $fat->id,
                    'parceiro_id' => $venda->parceiro_id,
                    'origem' => 'FATURA',
                    'parcela' => $t['parcela'],
                    'parcelas_total' => $t['parcelas_total'],
                    'valor' => $t['valor'],
                    'vencimento' => $t['vencimento'],
                    'status' => 'ABERTO',
                ]);
            }

            DocumentoFiscalSaida::query()->create([
                'codigo' => $this->nextCodigo('DFS-', DocumentoFiscalSaida::class),
                'faturamento_id' => $fat->id,
                'tipo' => 'NFE',
                'status' => 'PLANEJADO',
                'ambiente' => (string) config('app.env', 'local'),
                'payload_preview' => [
                    'venda_codigo' => $venda->codigo,
                    'total' => (string) $venda->total,
                    'itens' => $venda->itens->map(fn (VendaItem $i) => [
                        'produto_id' => $i->produto_id,
                        'qtde' => (string) $i->qtde,
                        'preco_unitario' => (string) $i->preco_unitario,
                    ])->values()->all(),
                ],
            ]);

            $venda->status = 'FATURADA';
            $venda->save();

            return $this->load($fat->id);
        });
    }

    public function estornar(Faturamento $fat, User $user, ?string $motivo = null): Faturamento
    {
        return DB::transaction(function () use ($fat, $user, $motivo) {
            $fat = Faturamento::query()->where('id', $fat->id)->lockForUpdate()->firstOrFail();
            $fat->load('dfs');

            if ($fat->status !== 'CONFIRMADO') {
                throw ValidationException::withMessages(['faturamento' => 'FAT não está vigente.']);
            }
            if ($fat->dfs && $fat->dfs->status === 'AUTORIZADO') {
                throw ValidationException::withMessages([
                    'faturamento' => 'NF oficial autorizada — cancele a NF-e na SEFAZ (ou lab) antes de estornar o faturamento.',
                ]);
            }

            $fat->status = 'ESTORNADO';
            $fat->estornado_em = now();
            $fat->estornado_by = $user->id;
            $fat->motivo_estorno = $motivo ?: 'Estorno comercial';
            $fat->save();

            Titulo::query()
                ->where('faturamento_id', $fat->id)
                ->where('status', 'ABERTO')
                ->update(['status' => 'CANCELADO']);

            if ($fat->dfs && in_array($fat->dfs->status, ['PLANEJADO', 'STUB', 'REJEITADO'], true)) {
                $fat->dfs->status = 'CANCELADO';
                $fat->dfs->save();
            }

            $venda = Venda::query()->where('id', $fat->venda_id)->lockForUpdate()->firstOrFail();
            if ($venda->status === 'FATURADA') {
                $venda->status = 'CONFIRMADA';
                $venda->save();
            }

            return $this->load($fat->id);
        });
    }

    public function obter(int $id): Faturamento
    {
        return $this->load($id);
    }

    /**
     * @return list<Faturamento>
     */
    public function listar(int $limit = 50)
    {
        return Faturamento::query()
            ->with(['cliente:id,codigo,nome,documento', 'dfs', 'titulos'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @return list<Titulo>
     */
    public function listarTitulos(int $limit = 100)
    {
        return Titulo::query()
            ->with(['cliente:id,codigo,nome,documento', 'faturamento:id,codigo,status'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    private function load(int $id): Faturamento
    {
        return Faturamento::query()
            ->with([
                // Ficha completa do destinatário — DANFE/XML/show precisam de endereço/IE/fone.
                'cliente',
                // Embalagem (n_caixas/espécie) entra no transp/vol do DANFE/XML — não cortar.
                'venda:id,codigo,status,total,n_caixas,rolos_por_caixa,especie_volume,parceiro_id',
                'venda.itens.produto',
                'venda.itens.volumesVinculo.volume',
                'titulos',
                'dfs',
            ])
            ->findOrFail($id);
    }

    private function assertAptaParaFaturar(Venda $venda, bool $lock): Venda
    {
        if ($venda->status !== 'CONFIRMADA') {
            throw ValidationException::withMessages([
                'venda' => 'Só venda CONFIRMADA pode ser faturada.',
            ]);
        }

        $venda->loadMissing(['cliente', 'itens']);
        if (! $venda->cliente) {
            throw ValidationException::withMessages(['cliente' => 'Cliente obrigatório.']);
        }

        $apt = $this->aptidao->avaliar($venda->cliente);
        if (! $apt['apto']) {
            throw ValidationException::withMessages([
                'cliente' => 'Cliente inapto a NF-e: '.implode(', ', $apt['faltantes']),
            ]);
        }

        if ($venda->itens->isEmpty()) {
            throw ValidationException::withMessages(['itens' => 'Venda sem itens.']);
        }

        $needed = [];
        foreach ($venda->itens as $item) {
            $pid = (int) $item->produto_id;
            $needed[$pid] = isset($needed[$pid])
                ? bcadd($needed[$pid], (string) $item->qtde, 6)
                : (string) $item->qtde;
        }
        foreach ($needed as $pid => $qtde) {
            $q = EstoqueSaldo::query()->where('produto_id', $pid);
            $saldo = $lock ? $q->lockForUpdate()->first() : $q->first();
            $disp = $saldo ? (string) $saldo->qtde : '0';
            if (bccomp($qtde, $disp, 6) > 0) {
                $sku = Produto::query()->find($pid)?->codigo ?? (string) $pid;
                throw ValidationException::withMessages([
                    'estoque' => "Saldo insuficiente para faturar {$sku} (pedido {$qtde}, disponível {$disp}).",
                ]);
            }
        }

        return $venda;
    }

    /**
     * @return list<array{parcela: int, parcelas_total: int, valor: string, vencimento: string}>
     */
    private function planejarTitulos(string $total, int $parcelas, int $diasPrimeira): array
    {
        $centavos = (int) bcmul($total, '100', 0);
        if ($centavos <= 0) {
            throw ValidationException::withMessages(['total' => 'Total da venda deve ser positivo.']);
        }

        $base = intdiv($centavos, $parcelas);
        $resto = $centavos % $parcelas;
        $out = [];
        $baseDate = Carbon::today();

        for ($i = 1; $i <= $parcelas; $i++) {
            $valorCent = $base + ($i === 1 ? $resto : 0);
            $dias = $diasPrimeira + (($i - 1) * 30);
            $out[] = [
                'parcela' => $i,
                'parcelas_total' => $parcelas,
                'valor' => number_format($valorCent / 100, 2, '.', ''),
                'vencimento' => $baseDate->copy()->addDays($dias)->toDateString(),
            ];
        }

        return $out;
    }

    private function clampParcelas(int $parcelas): int
    {
        if ($parcelas < 1 || $parcelas > 12) {
            throw ValidationException::withMessages([
                'parcelas' => 'Parcelas entre 1 e 12.',
            ]);
        }

        return $parcelas;
    }

    /**
     * @param  class-string  $model
     */
    private function nextCodigo(string $prefix, string $model): string
    {
        $n = (int) $model::query()->count() + 1;

        return $prefix.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
