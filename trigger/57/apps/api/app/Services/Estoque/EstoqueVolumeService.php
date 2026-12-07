<?php

namespace App\Services\Estoque;

use App\Models\EstoqueMovimento;
use App\Models\EstoqueVolume;
use App\Models\Produto;
use App\Models\User;
use App\Models\VendaItemVolume;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Volumes físicos (rolos) — ADR_015.
 * Não escreve estoque_saldos; só o MOV (EstoqueMovimentoService) altera saldo.
 */
final class EstoqueVolumeService
{
    /**
     * Expande composição UX → lista de qtde comercial por volume.
     *
     * @param  list<array{rolos?: int|string, etiquetas_por_rolo?: int|string|float, qtde?: int|string|float}>|null  $composicao
     * @param  list<array{qtde?: int|string|float}>|null  $volumes
     * @return list<string> qtde comercial por volume
     */
    public function expandir(?array $composicao, ?array $volumes): array
    {
        $out = [];

        if (is_array($composicao)) {
            foreach ($composicao as $i => $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages([
                        "composicao.$i" => 'Linha de composição inválida.',
                    ]);
                }
                $rolos = (int) ($row['rolos'] ?? 0);
                $porRolo = isset($row['etiquetas_por_rolo']) ? (string) $row['etiquetas_por_rolo'] : '';
                if ($rolos < 1) {
                    throw ValidationException::withMessages([
                        "composicao.$i.rolos" => 'Informe quantidade de rolos ≥ 1.',
                    ]);
                }
                if ($porRolo === '' || bccomp($porRolo, '0', 6) !== 1) {
                    throw ValidationException::withMessages([
                        "composicao.$i.etiquetas_por_rolo" => 'Etiquetas por rolo devem ser positivas.',
                    ]);
                }
                for ($n = 0; $n < $rolos; $n++) {
                    $out[] = $this->normQty($porRolo);
                }
            }
        }

        if (is_array($volumes)) {
            foreach ($volumes as $i => $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages([
                        "volumes.$i" => 'Volume inválido.',
                    ]);
                }
                $q = isset($row['qtde']) ? (string) $row['qtde'] : '';
                if ($q === '' || bccomp($q, '0', 6) !== 1) {
                    throw ValidationException::withMessages([
                        "volumes.$i.qtde" => 'Qtde do volume deve ser positiva.',
                    ]);
                }
                $out[] = $this->normQty($q);
            }
        }

        return $out;
    }

    /**
     * Valida Σ volumes (comercial → interna) = qtde interna esperada (do MOV / qCom×fator).
     *
     * @param  list<string>  $qtdesComerciais
     * @return list<string> qtdes internas
     */
    public function validarSoma(Produto $produto, array $qtdesComerciais, string $qtdeInternaEsperada, int $nItem): array
    {
        if ($qtdesComerciais === []) {
            throw ValidationException::withMessages([
                "itens.$nItem.composicao" => 'Composição de rolos vazia.',
            ]);
        }

        $fator = (string) ($produto->fator_conversao ?: '1');
        $internas = [];
        $soma = '0';
        foreach ($qtdesComerciais as $qCom) {
            $qInt = bcmul($qCom, $fator, 6);
            $internas[] = $qInt;
            $soma = bcadd($soma, $qInt, 6);
        }

        $esperado = $this->normQty($qtdeInternaEsperada);
        if (bccomp($soma, $esperado, 6) !== 0) {
            throw ValidationException::withMessages([
                "itens.$nItem.composicao" => "Soma dos rolos ({$soma}) difere da quantidade da NF ({$esperado}) no item {$nItem}.",
            ]);
        }

        return $internas;
    }

    /**
     * Resolve composição conforme interpretação da qCom (ADR_015 emenda BL-022b).
     *
     * ETIQUETAS: qCom da NF já é etiquetas → Σ volumes = qCom×fator; MOV = qCom.
     * ROLOS: qCom da NF é nº de rolos → Σ rolos = qCom; MOV = Σ etiquetas.
     *
     * @param  'ETIQUETAS'|'ROLOS'  $modo
     * @param  list<array{rolos?: int|string, etiquetas_por_rolo?: int|string|float}>|null  $composicao
     * @param  list<array{qtde?: int|string|float}>|null  $volumes
     * @return array{
     *   modo: string,
     *   qtde_mov: string,
     *   qtdes_internas: list<string>,
     *   n_rolos: int,
     *   soma_etiquetas: string
     * }
     */
    public function resolverParaEntrada(
        Produto $produto,
        string $modo,
        string $qComNf,
        ?array $composicao,
        ?array $volumes,
        int $nItem,
    ): array {
        $modo = strtoupper(trim($modo));
        if (! in_array($modo, ['ETIQUETAS', 'ROLOS'], true)) {
            throw ValidationException::withMessages([
                "itens.$nItem.qcom_significa" => 'Use ETIQUETAS ou ROLOS.',
            ]);
        }

        $qtdesEtq = $this->expandir($composicao, $volumes);
        if ($qtdesEtq === []) {
            throw ValidationException::withMessages([
                "itens.$nItem.composicao" => 'Informe a composição de rolos.',
            ]);
        }

        $fator = (string) ($produto->fator_conversao ?: '1');
        $nRolos = count($qtdesEtq);
        $qComNf = $this->normQty($qComNf);

        if ($modo === 'ETIQUETAS') {
            $esperado = bcmul($qComNf, $fator, 6);
            $internas = $this->validarSoma($produto, $qtdesEtq, $esperado, $nItem);

            return [
                'modo' => $modo,
                'qtde_mov' => $qComNf,
                'qtdes_internas' => $internas,
                'n_rolos' => $nRolos,
                'soma_etiquetas' => $esperado,
            ];
        }

        // ROLOS: qCom = número de rolos; etiquetas_por_rolo já em unidade de estoque (etiquetas).
        if (bccomp((string) $nRolos, $qComNf, 6) !== 0) {
            throw ValidationException::withMessages([
                "itens.$nItem.composicao" => "Número de rolos ({$nRolos}) difere da quantidade da NF ({$qComNf}) no item {$nItem}.",
            ]);
        }

        $internas = [];
        $soma = '0';
        foreach ($qtdesEtq as $qEtq) {
            // Conteúdo do rolo = etiquetas (interna). Fator do SKU não reinterpreta o rolo.
            $qInt = $this->normQty($qEtq);
            $internas[] = $qInt;
            $soma = bcadd($soma, $qInt, 6);
        }
        if (bccomp($soma, '0', 6) !== 1) {
            throw ValidationException::withMessages([
                "itens.$nItem.composicao" => 'Soma de etiquetas dos rolos deve ser positiva.',
            ]);
        }

        return [
            'modo' => $modo,
            'qtde_mov' => $soma,
            'qtdes_internas' => $internas,
            'n_rolos' => $nRolos,
            'soma_etiquetas' => $soma,
        ];
    }

    /**
     * Cria volumes DISPONÍVEIS amarrados ao MOV de entrada. Idempotente por MOV.
     * modelo_id opcional: modelo comercial da linha da NF (ADR_016 · por item/rolo).
     *
     * @param  list<string>  $qtdesInternas
     * @return list<EstoqueVolume>
     */
    public function criarNaEntrada(
        Produto $produto,
        EstoqueMovimento $movimento,
        array $qtdesInternas,
        ?int $documentoEntradaId,
        ?int $nItem,
        User $user,
        ?int $modeloId = null,
    ): array {
        return DB::transaction(function () use (
            $produto, $movimento, $qtdesInternas, $documentoEntradaId, $nItem, $user, $modeloId
        ) {
            $ja = EstoqueVolume::query()
                ->where('estoque_movimento_id', $movimento->id)
                ->lockForUpdate()
                ->exists();
            if ($ja) {
                return EstoqueVolume::query()
                    ->where('estoque_movimento_id', $movimento->id)
                    ->orderBy('id')
                    ->get()
                    ->all();
            }

            $criados = [];
            foreach ($qtdesInternas as $qtde) {
                $vol = EstoqueVolume::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'produto_id' => $produto->id,
                    'modelo_id' => $modeloId,
                    'qtde' => $qtde,
                    'status' => 'DISPONIVEL',
                    'documento_entrada_id' => $documentoEntradaId,
                    'n_item' => $nItem,
                    'estoque_movimento_id' => $movimento->id,
                    'observacao' => 'Rolo '.$this->fmtQty($qtde).' '.$produto->unidade_interna,
                    'created_by' => $user->id,
                ]);
                $criados[] = $vol;
            }

            return $criados;
        });
    }

    /**
     * Resumo por produto para leitura de estoque.
     *
     * @return array<int, array{volumes_disponiveis: int, qtde_volumes: string}>
     */
    public function resumoDisponivelPorProduto(array $produtoIds): array
    {
        if ($produtoIds === []) {
            return [];
        }

        $rows = EstoqueVolume::query()
            ->selectRaw('produto_id, COUNT(*) as n, COALESCE(SUM(qtde), 0) as soma')
            ->whereIn('produto_id', $produtoIds)
            ->where('status', 'DISPONIVEL')
            ->groupBy('produto_id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->produto_id] = [
                'volumes_disponiveis' => (int) $row->n,
                'qtde_volumes' => $this->normQty((string) $row->soma),
            ];
        }

        return $out;
    }

    /**
     * @param  list<int>  $volumeIds
     * @return list<EstoqueVolume>
     */
    public function carregarDisponiveisDoProduto(
        int $produtoId,
        array $volumeIds,
        int $idxItem,
        ?int $excetoVendaId = null,
    ): array {
        if ($volumeIds === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $volumeIds)));
        $vols = EstoqueVolume::query()
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->orderBy('id')
            ->get();
        if ($vols->count() !== count($ids)) {
            throw ValidationException::withMessages([
                "itens.$idxItem.volume_ids" => 'Um ou mais rolos não existem.',
            ]);
        }
        $ocupadosQuery = VendaItemVolume::query()
            ->whereIn('estoque_volume_id', $ids);
        if ($excetoVendaId !== null) {
            $ocupadosQuery->whereDoesntHave(
                'item',
                fn ($q) => $q->where('venda_id', $excetoVendaId)
            );
        }
        $ocupados = $ocupadosQuery
            ->pluck('estoque_volume_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $ocupadosSet = array_fill_keys($ocupados, true);

        foreach ($vols as $v) {
            if ((int) $v->produto_id !== $produtoId) {
                throw ValidationException::withMessages([
                    "itens.$idxItem.volume_ids" => "Rolo {$v->codigo} não pertence ao SKU da linha.",
                ]);
            }
            if ($v->status !== 'DISPONIVEL') {
                throw ValidationException::withMessages([
                    "itens.$idxItem.volume_ids" => "Rolo {$v->codigo} não está disponível ({$v->status}).",
                ]);
            }
            if (isset($ocupadosSet[(int) $v->id])) {
                throw ValidationException::withMessages([
                    "itens.$idxItem.volume_ids" => "Rolo {$v->codigo} já está em outra venda (rascunho ou ativa).",
                ]);
            }
        }

        return $vols->all();
    }

    /**
     * @param  list<EstoqueVolume>  $volumes
     */
    public function reservar(array $volumes): void
    {
        foreach ($volumes as $v) {
            $locked = EstoqueVolume::query()->where('id', $v->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'DISPONIVEL' && $locked->status !== 'RESERVADO') {
                throw ValidationException::withMessages([
                    'volumes' => "Rolo {$locked->codigo} não pode ser reservado ({$locked->status}).",
                ]);
            }
            $locked->status = 'RESERVADO';
            $locked->save();
        }
    }

    /**
     * @param  list<int>  $volumeIds
     */
    public function liberarPorIds(array $volumeIds): void
    {
        if ($volumeIds === []) {
            return;
        }
        $vols = EstoqueVolume::query()->whereIn('id', $volumeIds)->lockForUpdate()->get();
        foreach ($vols as $v) {
            if (in_array($v->status, ['RESERVADO', 'BAIXADO'], true)) {
                $v->status = 'DISPONIVEL';
                $v->save();
            }
        }
    }

    /**
     * @param  list<int>  $volumeIds
     */
    public function baixarPorIds(array $volumeIds): void
    {
        if ($volumeIds === []) {
            return;
        }
        $vols = EstoqueVolume::query()->whereIn('id', $volumeIds)->lockForUpdate()->get();
        foreach ($vols as $v) {
            if (! in_array($v->status, ['RESERVADO', 'DISPONIVEL', 'BAIXADO'], true)) {
                throw ValidationException::withMessages([
                    'volumes' => "Rolo {$v->codigo} com status inválido para baixa ({$v->status}).",
                ]);
            }
            $v->status = 'BAIXADO';
            $v->save();
        }
    }

    /**
     * Texto legível para infAdProd / DANFE / UI.
     * Ex.: "2 ROLOS DE 1000 ETIQUETAS CADA TOTALIZANDO 2000 ETIQUETAS"
     *      "4 ROLOS SENDO 3 DE 1000 ETIQUETAS E 1 DE 500 ETIQUETAS TOTALIZANDO 3500 ETIQUETAS"
     *
     * @param  list<EstoqueVolume>|iterable<EstoqueVolume>  $volumes
     */
    public function textoComposicao(iterable $volumes): string
    {
        $groups = [];
        $n = 0;
        $soma = '0';
        foreach ($volumes as $v) {
            $q = $this->fmtQty((string) $v->qtde);
            $groups[$q] = ($groups[$q] ?? 0) + 1;
            $n++;
            $soma = bcadd($soma, (string) $v->qtde, 6);
        }
        if ($n === 0) {
            return '';
        }
        // Mais rolos primeiro; empate → maior qtde (ex.: 3×1000 antes de 1×500).
        uksort($groups, static function ($qa, $qb) use ($groups) {
            $cmp = $groups[$qb] <=> $groups[$qa];
            if ($cmp !== 0) {
                return $cmp;
            }

            return (float) $qb <=> (float) $qa;
        });
        $total = $this->fmtQty($soma);
        $nLabel = $n === 1 ? '1 ROLO' : $n.' ROLOS';

        if (count($groups) === 1) {
            $q = (string) array_key_first($groups);
            if ($n === 1) {
                return $nLabel.' DE '.$q.' ETIQUETAS TOTALIZANDO '.$total.' ETIQUETAS';
            }

            return $nLabel.' DE '.$q.' ETIQUETAS CADA TOTALIZANDO '.$total.' ETIQUETAS';
        }

        $parts = [];
        foreach ($groups as $q => $cnt) {
            $parts[] = $cnt.' DE '.$q.' ETIQUETAS';
        }

        return $nLabel.' SENDO '.$this->joinPt($parts).' TOTALIZANDO '.$total.' ETIQUETAS';
    }

    /**
     * @param  list<string>  $parts
     */
    private function joinPt(array $parts): string
    {
        $n = count($parts);
        if ($n === 0) {
            return '';
        }
        if ($n === 1) {
            return $parts[0];
        }
        if ($n === 2) {
            return $parts[0].' E '.$parts[1];
        }

        return implode(', ', array_slice($parts, 0, -1)).' E '.$parts[$n - 1];
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'volume',
            'VOL-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('estoque_volumes'),
        );
    }

    private function normQty(string $q): string
    {
        return bcadd($q, '0', 6);
    }

    private function fmtQty(string $q): string
    {
        $t = rtrim(rtrim($this->normQty($q), '0'), '.');

        return $t === '' ? '0' : $t;
    }
}
