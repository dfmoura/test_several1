<?php

namespace App\Services\Comercial;

use App\Models\DfeDocumento;
use App\Models\NfseTomada;
use App\Models\OrcFacaAmolacao;
use App\Models\OrcFacaAmolacaoItem;
use App\Models\OrcMapaFaca;
use App\Services\Audit\AuditLogger;
use App\Services\Codigo\CodigoGenerator;
use App\Support\CatalogoOrcEmpresa;
use App\Support\FacaRetornoConserto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de amolação no mapa de facas. Sem OC, estoque, título ou emissão de remessa.
 * Norma: docs/ADR_FACA_AMOLACAO.md
 */
class FacaAmolacaoService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CodigoGenerator $codigos,
    ) {}

    public function tablesReady(): bool
    {
        return Schema::hasTable('orc_faca_amolacoes')
            && Schema::hasTable('orc_faca_amolacao_itens');
    }

    /**
     * @param  array{situacao?: string|null, mapa_faca_id?: int|null, abertas?: bool|null}  $filters
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function list(array $filters = []): array
    {
        $this->assertReady();
        $empresaId = $this->empresaId();

        $q = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresaId)
            ->with(['itens.faca', 'nfseTomada', 'dfeDocumento'])
            ->orderByDesc('id');

        if (! empty($filters['situacao'])) {
            $q->where('situacao', strtoupper((string) $filters['situacao']));
        }
        if (! empty($filters['abertas'])) {
            $q->where('situacao', OrcFacaAmolacao::SITUACAO_ENVIADA);
        }
        if (! empty($filters['mapa_faca_id'])) {
            $facaId = (int) $filters['mapa_faca_id'];
            $q->whereHas('itens', fn ($w) => $w->where('mapa_faca_id', $facaId));
        }

        $rows = $q->limit(200)->get();

        return [
            'total' => $rows->count(),
            'items' => $rows->map(fn (OrcFacaAmolacao $row) => $this->toArray($row))->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        return $this->toArray($this->resolver($id));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function enviar(array $data): array
    {
        $this->assertReady();
        $empresaId = $this->empresaId();
        $ids = array_values(array_unique(array_map('intval', $data['mapa_faca_ids'] ?? [])));
        if ($ids === []) {
            throw ValidationException::withMessages([
                'mapa_faca_ids' => 'Informe ao menos uma faca do mapa.',
            ]);
        }

        $prestador = trim((string) ($data['prestador'] ?? ''));
        if ($prestador === '') {
            throw ValidationException::withMessages([
                'prestador' => 'Informe o prestador da amolação.',
            ]);
        }

        $envio = DB::transaction(function () use ($data, $empresaId, $ids, $prestador) {
            $facas = OrcMapaFaca::query()
                ->where('empresa_id', $empresaId)
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($facas->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'mapa_faca_ids' => 'Faca não encontrada no mapa desta empresa.',
                ]);
            }

            foreach ($ids as $id) {
                $faca = $facas->get($id);
                if (! $faca?->ativo) {
                    throw ValidationException::withMessages([
                        'mapa_faca_ids' => 'Só faca ativa pode ir para amolação.',
                    ]);
                }
                if ($this->facaEmAberto($id, $empresaId)) {
                    throw ValidationException::withMessages([
                        'mapa_faca_ids' => 'A faca #'.$id.' já está em amolação.',
                    ]);
                }
            }

            $ano = now('America/Sao_Paulo')->format('Y');
            $row = OrcFacaAmolacao::query()->create([
                'empresa_id' => $empresaId,
                'codigo' => $this->codigos->nextCode($empresaId, 'AMO-'.$ano, 5),
                'prestador' => $prestador,
                'parceiro_id' => $this->parceiroIdDoPrestador($empresaId, $prestador, $data['parceiro_id'] ?? null),
                'os_prestador' => $this->nullableString($data['os_prestador'] ?? null, 40),
                'remessa_nf_numero' => $this->nullableString($data['remessa_nf_numero'] ?? null, 40),
                'remessa_emitida_em' => $data['remessa_emitida_em'] ?? null,
                'enviado_em' => $data['enviado_em'] ?? now('America/Sao_Paulo')->toDateString(),
                'previsao_retorno' => $data['previsao_retorno'] ?? null,
                'situacao' => OrcFacaAmolacao::SITUACAO_ENVIADA,
                'obs' => $this->nullableString($data['obs'] ?? null, 500),
            ]);

            foreach ($ids as $id) {
                OrcFacaAmolacaoItem::query()->create([
                    'empresa_id' => $empresaId,
                    'amolacao_id' => $row->id,
                    'mapa_faca_id' => $id,
                ]);
            }

            return $row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']);
        });

        $out = $this->toArray($envio);
        $this->audit->log('faca_amolacao.enviar', 'orc_faca_amolacoes', $envio->id, null, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function retornar(int $id, ?string $retornadoEm = null): array
    {
        $row = $this->resolver($id);
        if ($row->situacao !== OrcFacaAmolacao::SITUACAO_ENVIADA) {
            throw ValidationException::withMessages([
                'situacao' => 'Só envio em amolação pode retornar.',
            ]);
        }

        $de = $this->toArray($row);
        $row->situacao = OrcFacaAmolacao::SITUACAO_RETORNADA;
        $row->retornado_em = $retornadoEm ?: now('America/Sao_Paulo')->toDateString();
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.retornar', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function cancelar(int $id): array
    {
        $row = $this->resolver($id);
        if ($row->situacao !== OrcFacaAmolacao::SITUACAO_ENVIADA) {
            throw ValidationException::withMessages([
                'situacao' => 'Só envio em amolação pode ser cancelado.',
            ]);
        }
        if ($row->nfse_tomada_id || $row->dfe_documento_id) {
            throw ValidationException::withMessages([
                'situacao' => 'Desvincule a NFS-e e a NF-e de retorno antes de cancelar.',
            ]);
        }
        if ($row->remessaAutorizada() || $row->remessa_status === OrcFacaAmolacao::REMESSA_EMITINDO) {
            throw ValidationException::withMessages([
                'situacao' => 'Remessa já autorizada. Cancele a NF-e da remessa antes de cancelar o envio.',
            ]);
        }

        $de = $this->toArray($row);
        $row->situacao = OrcFacaAmolacao::SITUACAO_CANCELADA;
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.cancelar', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function vincularNfse(int $id, int $nfseId): array
    {
        $row = $this->resolver($id);
        $this->assertCicloVinculavel($row);
        $empresaId = (int) $row->empresa_id;

        $nota = NfseTomada::query()
            ->where('empresa_id', $empresaId)
            ->whereKey($nfseId)
            ->first();
        if (! $nota) {
            throw ValidationException::withMessages([
                'nfse_tomada_id' => 'NFS-e não encontrada nesta empresa.',
            ]);
        }
        if (! in_array($nota->situacao, [NfseTomada::SITUACAO_CAIXA, NfseTomada::SITUACAO_VINCULADA], true)) {
            throw ValidationException::withMessages([
                'nfse_tomada_id' => 'Esta NFS-e não está disponível para o ciclo da faca.',
            ]);
        }

        $ocupada = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresaId)
            ->where('nfse_tomada_id', $nota->id)
            ->where('id', '!=', $row->id)
            ->exists();
        if ($ocupada) {
            throw ValidationException::withMessages([
                'nfse_tomada_id' => 'Esta NFS-e já está vinculada a outro envio de amolação.',
            ]);
        }

        $de = $this->toArray($row);
        $row->nfse_tomada_id = $nota->id;
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.vincular_nfse', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function desvincularNfse(int $id): array
    {
        $row = $this->resolver($id);
        $de = $this->toArray($row);
        $row->nfse_tomada_id = null;
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.desvincular_nfse', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function vincularRetorno(int $id, int $dfeId): array
    {
        $row = $this->resolver($id);
        $this->assertCicloVinculavel($row);
        $empresaId = (int) $row->empresa_id;

        $doc = DfeDocumento::query()
            ->where('empresa_id', $empresaId)
            ->whereKey($dfeId)
            ->first();
        if (! $doc) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'NF-e não encontrada nesta empresa.',
            ]);
        }
        if (in_array($doc->situacao, [DfeDocumento::SITUACAO_AMARRADA, DfeDocumento::SITUACAO_RECEBIDA], true)) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'NF-e já está no trilho de compra. Retorno de conserto não entra por OC.',
            ]);
        }
        if ($doc->situacao === DfeDocumento::SITUACAO_SEM_INTERESSE) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'Documento marcado como sem interesse — reabra na caixa antes de vincular.',
            ]);
        }
        if (! $doc->temXml()) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'Busque o XML na Caixa de NF-e antes de vincular o retorno.',
            ]);
        }

        $xml = $this->xmlDoDfe($doc);
        if (! FacaRetornoConserto::xmlEhRetorno($xml)) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'O XML não é retorno de conserto/reparo. Compra continua na OC.',
            ]);
        }

        $ocupada = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresaId)
            ->where('dfe_documento_id', $doc->id)
            ->where('id', '!=', $row->id)
            ->exists();
        if ($ocupada) {
            throw ValidationException::withMessages([
                'dfe_documento_id' => 'Esta NF-e já está vinculada a outro envio de amolação.',
            ]);
        }

        $de = $this->toArray($row);
        $row->dfe_documento_id = $doc->id;
        $snap = FacaRetornoConserto::snapshot($xml);
        if (! filled($row->remessa_nf_numero) && filled($snap['remessa_nf_numero'])) {
            $row->remessa_nf_numero = mb_substr((string) $snap['remessa_nf_numero'], 0, 40);
        }
        if (! $row->remessa_emitida_em && filled($snap['remessa_emitida_em'])) {
            $row->remessa_emitida_em = $snap['remessa_emitida_em'];
        }
        if (! filled($row->remessa_ncm) && filled($snap['ncm'])) {
            $row->remessa_ncm = preg_replace('/\D/', '', (string) $snap['ncm']) ?: null;
        }
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.vincular_retorno', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /** @return array<string, mixed> */
    public function desvincularRetorno(int $id): array
    {
        $row = $this->resolver($id);
        $de = $this->toArray($row);
        $row->dfe_documento_id = null;
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.desvincular_retorno', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    /**
     * @return array{nfse: list<array<string, mixed>>, dfe: list<array<string, mixed>>}
     */
    public function candidatos(?string $q = null): array
    {
        $this->assertReady();
        $empresaId = $this->empresaId();
        $termo = trim((string) $q);

        $nfseUsadas = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('nfse_tomada_id')
            ->pluck('nfse_tomada_id');
        $dfeUsados = OrcFacaAmolacao::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('dfe_documento_id')
            ->pluck('dfe_documento_id');

        $nfseQ = NfseTomada::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('situacao', [NfseTomada::SITUACAO_CAIXA, NfseTomada::SITUACAO_VINCULADA])
            ->when($nfseUsadas->isNotEmpty(), fn ($w) => $w->whereNotIn('id', $nfseUsadas))
            ->orderByDesc('data_emissao')
            ->orderByDesc('id')
            ->limit(40);
        $dfeQ = DfeDocumento::query()
            ->caixaNfe()
            ->where('empresa_id', $empresaId)
            ->whereIn('situacao', [DfeDocumento::SITUACAO_NOVA, DfeDocumento::SITUACAO_DISPONIVEL])
            ->when($dfeUsados->isNotEmpty(), fn ($w) => $w->whereNotIn('id', $dfeUsados))
            ->orderByDesc('data_emissao')
            ->orderByDesc('id')
            ->limit(40);

        if ($termo !== '') {
            $like = '%'.$termo.'%';
            $nfseQ->where(function ($w) use ($like) {
                $w->where('emit_nome', 'like', $like)
                    ->orWhere('numero', 'like', $like)
                    ->orWhere('chave', 'like', $like);
            });
            $dfeQ->where(function ($w) use ($like) {
                $w->where('emit_nome', 'like', $like)
                    ->orWhere('numero', 'like', $like)
                    ->orWhere('chave', 'like', $like);
            });
        }

        return [
            'nfse' => $nfseQ->get()->map(fn (NfseTomada $n) => [
                'id' => $n->id,
                'numero' => $n->numero,
                'emit_nome' => $n->emit_nome,
                'valor_total' => $n->valor_total !== null ? (string) $n->valor_total : null,
                'situacao' => $n->situacao,
                'data_emissao' => optional($n->data_emissao)?->format('Y-m-d'),
            ])->all(),
            'dfe' => $dfeQ->get()->map(function (DfeDocumento $d) {
                $xml = $d->temXml() ? $this->xmlDoDfe($d) : null;
                $snap = FacaRetornoConserto::snapshot($xml);

                return [
                    'id' => $d->id,
                    'numero' => $d->numero,
                    'emit_nome' => $d->emit_nome,
                    'valor_total' => $d->valor_total !== null ? (string) $d->valor_total : null,
                    'situacao' => $d->situacao,
                    'data_emissao' => optional($d->data_emissao)?->format('Y-m-d'),
                    'tem_xml' => $d->temXml(),
                    'retorno_conserto' => FacaRetornoConserto::xmlEhRetorno($xml),
                    'cfop' => $snap['cfop'],
                    'nat_op' => $snap['nat_op'],
                ];
            })->all(),
        ];
    }

    /**
     * @param  list<int>  $facaIds
     * @return array<int, array{em_amolacao: bool, situacao_faca: string, amolacao_id: int|null, amolacao_codigo: string|null}>
     */
    public function mapaPorFacas(array $facaIds): array
    {
        $out = [];
        foreach ($facaIds as $id) {
            $out[(int) $id] = [
                'em_amolacao' => false,
                'situacao_faca' => 'NA_CASA',
                'amolacao_id' => null,
                'amolacao_codigo' => null,
            ];
        }
        if ($facaIds === [] || ! $this->tablesReady()) {
            return $out;
        }

        $empresaId = CatalogoOrcEmpresa::id();
        if ($empresaId === null) {
            return $out;
        }

        $itens = OrcFacaAmolacaoItem::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('mapa_faca_id', $facaIds)
            ->whereHas('amolacao', fn ($q) => $q->where('situacao', OrcFacaAmolacao::SITUACAO_ENVIADA))
            ->with('amolacao:id,codigo,situacao')
            ->get();

        foreach ($itens as $item) {
            $out[(int) $item->mapa_faca_id] = [
                'em_amolacao' => true,
                'situacao_faca' => 'EM_AMOLACAO',
                'amolacao_id' => $item->amolacao?->id,
                'amolacao_codigo' => $item->amolacao?->codigo,
            ];
        }

        return $out;
    }

    public function facaEmAberto(int $facaId, ?int $empresaId = null): bool
    {
        if (! $this->tablesReady()) {
            return false;
        }
        $empresaId ??= CatalogoOrcEmpresa::id();
        if ($empresaId === null) {
            return false;
        }

        return OrcFacaAmolacaoItem::query()
            ->where('empresa_id', $empresaId)
            ->where('mapa_faca_id', $facaId)
            ->whereHas('amolacao', fn ($q) => $q->where('situacao', OrcFacaAmolacao::SITUACAO_ENVIADA))
            ->exists();
    }

    /** @return list<int> */
    public function idsFacasEmAberto(): array
    {
        if (! $this->tablesReady()) {
            return [];
        }
        $empresaId = CatalogoOrcEmpresa::id();
        if ($empresaId === null) {
            return [];
        }

        return OrcFacaAmolacaoItem::query()
            ->where('empresa_id', $empresaId)
            ->whereHas('amolacao', fn ($q) => $q->where('situacao', OrcFacaAmolacao::SITUACAO_ENVIADA))
            ->pluck('mapa_faca_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function contarFacasEmAberto(): int
    {
        return count($this->idsFacasEmAberto());
    }

    public function facaTemHistorico(int $facaId): bool
    {
        if (! $this->tablesReady()) {
            return false;
        }

        return OrcFacaAmolacaoItem::query()->where('mapa_faca_id', $facaId)->exists();
    }

    public function dfeVinculadoAAmolacao(DfeDocumento $doc): bool
    {
        if (! $this->tablesReady()) {
            return false;
        }

        return OrcFacaAmolacao::query()
            ->where('empresa_id', $doc->empresa_id)
            ->where('dfe_documento_id', $doc->id)
            ->exists();
    }

    public function assertDfeNaoEntraComoCompra(DfeDocumento $doc): void
    {
        if ($this->dfeVinculadoAAmolacao($doc)) {
            throw ValidationException::withMessages([
                'dfe' => ['Esta NF-e está vinculada à amolação de faca. Retorno de conserto não entra por OC.'],
            ]);
        }

        if (! $doc->temXml()) {
            return;
        }

        if (FacaRetornoConserto::xmlEhRetorno($this->xmlDoDfe($doc))) {
            throw ValidationException::withMessages([
                'dfe' => ['Retorno de conserto/reparo não entra por OC. Vincule a NF-e no Mapa de facas.'],
            ]);
        }
    }

    private function resolver(int $id): OrcFacaAmolacao
    {
        $this->assertReady();
        $row = OrcFacaAmolacao::query()
            ->where('empresa_id', $this->empresaId())
            ->with(['itens.faca', 'nfseTomada', 'dfeDocumento'])
            ->whereKey($id)
            ->first();
        if (! $row) {
            abort(404, 'Envio de amolação não encontrado.');
        }

        return $row;
    }

    private function assertCicloVinculavel(OrcFacaAmolacao $row): void
    {
        if ($row->situacao === OrcFacaAmolacao::SITUACAO_CANCELADA) {
            throw ValidationException::withMessages([
                'situacao' => 'Envio cancelado não recebe documento.',
            ]);
        }
    }

    private function assertReady(): void
    {
        if (! $this->tablesReady()) {
            throw ValidationException::withMessages([
                'amolacao' => 'Ciclo de amolação indisponível — rode as migrations.',
            ]);
        }
    }

    private function empresaId(): int
    {
        $id = CatalogoOrcEmpresa::id();
        if ($id === null) {
            throw ValidationException::withMessages([
                'empresa' => 'Empresa do contexto é obrigatória.',
            ]);
        }

        return $id;
    }

    private function xmlDoDfe(DfeDocumento $doc): ?string
    {
        if (! $doc->temXml()) {
            return null;
        }
        $disk = (string) config('erp.dfe.xml_disk', 'local');
        $xml = Storage::disk($disk)->get((string) $doc->xml_path);

        return is_string($xml) && trim($xml) !== '' ? $xml : null;
    }

    public function registrarRemessaExterna(int $id, array $data): array
    {
        $row = $this->resolver($id);
        $this->assertCicloVinculavel($row);
        if ($row->remessaAutorizada() || $row->remessa_status === OrcFacaAmolacao::REMESSA_EMITINDO) {
            throw ValidationException::withMessages([
                'remessa_nf_numero' => 'Este envio já tem NF-e de remessa emitida pelo ERP.',
            ]);
        }
        $numero = $this->nullableString($data['remessa_nf_numero'] ?? null, 40);
        if ($numero === null) {
            throw ValidationException::withMessages([
                'remessa_nf_numero' => 'Informe o número da NF-e de remessa emitida fora.',
            ]);
        }
        $de = $this->toArray($row);
        $row->remessa_nf_numero = $numero;
        $row->remessa_emitida_em = $data['remessa_emitida_em'] ?? $row->remessa_emitida_em;
        if ($row->remessa_status === OrcFacaAmolacao::REMESSA_CANCELADO) {
            $row->remessa_chave = null;
            $row->remessa_protocolo = null;
            $row->remessa_serie = null;
            $row->remessa_status = null;
            $row->remessa_xml_path = null;
            $row->remessa_autorizada_em = null;
        }
        $row->save();
        $out = $this->toArray($row->fresh(['itens.faca', 'nfseTomada', 'dfeDocumento']));
        $this->audit->log('faca_amolacao.registrar_remessa', 'orc_faca_amolacoes', $row->id, $de, $out);

        return $out;
    }

    private function parceiroIdDoPrestador(int $empresaId, string $prestador, mixed $parceiroId): ?int
    {
        $id = (int) $parceiroId;
        if ($id > 0) {
            $ok = \App\Models\Parceiro::query()->where('empresa_id', $empresaId)->whereKey($id)->exists();

            return $ok ? $id : null;
        }
        $nome = trim($prestador);
        if ($nome === '') {
            return null;
        }
        $par = \App\Models\Parceiro::query()
            ->where('empresa_id', $empresaId)
            ->where(function ($q) use ($nome) {
                $q->where('razao_social', $nome)
                    ->orWhere('nome_fantasia', $nome)
                    ->orWhere('razao_social', 'like', $nome.'%');
            })
            ->orderBy('id')
            ->first();

        return $par?->id;
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        $s = trim((string) ($value ?? ''));
        if ($s === '') {
            return null;
        }

        return mb_substr($s, 0, $max);
    }

    /** @return array<string, mixed> */
    private function toArray(OrcFacaAmolacao $row): array
    {
        $row->loadMissing(['itens.faca', 'nfseTomada', 'dfeDocumento']);
        $xml = $row->dfeDocumento ? $this->xmlDoDfe($row->dfeDocumento) : null;
        $snap = FacaRetornoConserto::snapshot($xml);

        return [
            'id' => $row->id,
            'codigo' => $row->codigo,
            'prestador' => $row->prestador,
            'parceiro_id' => $row->parceiro_id,
            'os_prestador' => $row->os_prestador,
            'remessa_nf_numero' => $row->remessa_nf_numero,
            'remessa_emitida_em' => optional($row->remessa_emitida_em)?->format('Y-m-d'),
            'remessa_chave' => $row->remessa_chave,
            'remessa_protocolo' => $row->remessa_protocolo,
            'remessa_serie' => $row->remessa_serie,
            'remessa_status' => $row->remessa_status,
            'remessa_autorizada_em' => optional($row->remessa_autorizada_em)?->toIso8601String(),
            'remessa_cancelada_em' => optional($row->remessa_cancelada_em)?->toIso8601String(),
            'remessa_ncm' => $row->remessa_ncm,
            'remessa_valor' => $row->remessa_valor !== null ? (string) $row->remessa_valor : null,
            'enviado_em' => optional($row->enviado_em)?->format('Y-m-d'),
            'previsao_retorno' => optional($row->previsao_retorno)?->format('Y-m-d'),
            'retornado_em' => optional($row->retornado_em)?->format('Y-m-d'),
            'situacao' => $row->situacao,
            'obs' => $row->obs,
            'facas' => $row->itens->map(fn (OrcFacaAmolacaoItem $item) => [
                'id' => $item->mapa_faca_id,
                'medida' => $item->faca?->medida,
                'formato' => $item->faca?->formato,
                'n_facas' => $item->faca?->n_facas,
                'maquina_catalogo' => $item->faca?->maquina_catalogo,
                'label' => $item->faca?->label,
            ])->all(),
            'nfse' => $row->nfseTomada ? array_merge([
                'id' => $row->nfseTomada->id,
                'numero' => $row->nfseTomada->numero,
                'emit_nome' => $row->nfseTomada->emit_nome,
                'valor_total' => $row->nfseTomada->valor_total !== null ? (string) $row->nfseTomada->valor_total : null,
                'situacao' => $row->nfseTomada->situacao,
            ], FacaRetornoConserto::snapshotNfse(is_string($row->nfseTomada->xml) ? $row->nfseTomada->xml : null)) : null,
            'retorno' => $row->dfeDocumento ? [
                'id' => $row->dfeDocumento->id,
                'numero' => $row->dfeDocumento->numero,
                'emit_nome' => $row->dfeDocumento->emit_nome,
                'valor_total' => $row->dfeDocumento->valor_total !== null ? (string) $row->dfeDocumento->valor_total : null,
                'situacao' => $row->dfeDocumento->situacao,
                'cfop' => $snap['cfop'],
                'nat_op' => $snap['nat_op'],
                'ncm' => $snap['ncm'],
                'x_prod' => $snap['x_prod'],
                'csosn' => $snap['csosn'],
                'cst_icms' => $snap['cst_icms'],
                'remessa_nf_numero' => $snap['remessa_nf_numero'],
                'remessa_emitida_em' => $snap['remessa_emitida_em'],
            ] : null,
            'created_at' => optional($row->created_at)?->toIso8601String(),
            'updated_at' => optional($row->updated_at)?->toIso8601String(),
        ];
    }
}
