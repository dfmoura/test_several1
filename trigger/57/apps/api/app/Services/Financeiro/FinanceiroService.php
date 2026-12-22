<?php

namespace App\Services\Financeiro;

use App\Models\DocumentoEntrada;
use App\Models\FinanceiroConciliacao;
use App\Models\FinanceiroConta;
use App\Models\FinanceiroMovimento;
use App\Models\FinanceiroNatureza;
use App\Models\NfseTomada;
use App\Models\Parceiro;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Services\Integracao\IntegracaoCredencialService;
use App\Support\CodigoSequencia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class FinanceiroService
{
    public function __construct(
        private readonly TituloBaixaService $baixas,
        private readonly InterExtratoService $extratoInter,
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    /** @return list<array<string, mixed>> */
    public function naturezas(): array
    {
        return FinanceiroNatureza::query()->orderBy('grupo')->orderBy('nome')->get()
            ->map(fn (FinanceiroNatureza $n) => $this->naturezaOut($n))
            ->all();
    }

    /** @return array<string, mixed> */
    public function naturezaOut(FinanceiroNatureza $n): array
    {
        return [
            'id' => $n->id,
            'codigo' => $n->codigo,
            'nome' => $n->nome,
            'grupo' => $n->grupo,
            'ativo' => (bool) $n->ativo,
            'sistema' => (bool) $n->sistema,
        ];
    }

    public function criarNatureza(string $nome, string $grupo): FinanceiroNatureza
    {
        $nome = $this->normalizarNomeNatureza($nome);
        if (! in_array($grupo, ['RECEITA', 'DESPESA', 'TRANSFERENCIA'], true)) {
            throw ValidationException::withMessages(['grupo' => 'Grupo inválido.']);
        }
        $this->garantirNomeNaturezaUnico($nome, $grupo);

        return FinanceiroNatureza::query()->create([
            'codigo' => CodigoSequencia::next('fin_natureza', 'NAT-', 4, fn () => CodigoSequencia::maxSufixo('financeiro_naturezas')),
            'nome' => $nome,
            'grupo' => $grupo,
            'ativo' => true,
            'sistema' => false,
        ]);
    }

    /**
     * @param  array{nome?: string, ativo?: bool}  $data
     */
    public function atualizarNatureza(FinanceiroNatureza $natureza, array $data): FinanceiroNatureza
    {
        if (array_key_exists('nome', $data)) {
            $nome = $this->normalizarNomeNatureza((string) $data['nome']);
            $this->garantirNomeNaturezaUnico($nome, (string) $natureza->grupo, (int) $natureza->id);
            $natureza->nome = $nome;
        }
        if (array_key_exists('ativo', $data)) {
            $ativo = (bool) $data['ativo'];
            if (! $ativo && $natureza->sistema) {
                throw ValidationException::withMessages(['ativo' => 'Natureza de sistema permanece ativa.']);
            }
            $natureza->ativo = $ativo;
        }
        $natureza->save();

        return $natureza->fresh();
    }

    private function normalizarNomeNatureza(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Informe o nome da natureza.']);
        }

        return mb_substr($nome, 0, 80);
    }

    private function garantirNomeNaturezaUnico(string $nome, string $grupo, ?int $excetoId = null): void
    {
        $q = FinanceiroNatureza::query()
            ->where('grupo', $grupo)
            ->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)]);
        if ($excetoId) {
            $q->where('id', '!=', $excetoId);
        }
        if ($q->exists()) {
            throw ValidationException::withMessages(['nome' => 'Já existe natureza com este nome neste grupo.']);
        }
    }

    private function naturezaAtivaOrFail(?int $naturezaId, string $campo = 'natureza_id'): FinanceiroNatureza
    {
        $natureza = $naturezaId
            ? FinanceiroNatureza::query()->where('id', $naturezaId)->where('ativo', true)->first()
            : null;
        if (! $natureza) {
            throw ValidationException::withMessages([$campo => 'Natureza inválida.']);
        }

        return $natureza;
    }

    /**
     * @return array{titulos: list<array<string, mixed>>, resumo: array<string, string>}
     */
    public function titulos(?string $tipo, ?string $status): array
    {
        $q = Titulo::query()->with(['cliente:id,codigo,nome,documento', 'natureza:id,codigo,nome,grupo', 'faturamento:id,codigo']);
        if (in_array($tipo, ['RECEBER', 'PAGAR'], true)) {
            $q->where('tipo', $tipo);
        }
        if (in_array($status, ['ABERTO', 'BAIXADO', 'CANCELADO'], true)) {
            $q->where('status', $status);
        }
        $rows = $q->orderBy('vencimento')->orderBy('id')->limit(300)->get();

        $abertoReceber = (string) Titulo::query()->where('tipo', 'RECEBER')->where('status', 'ABERTO')->sum('valor');
        $abertoPagar = (string) Titulo::query()->where('tipo', 'PAGAR')->where('status', 'ABERTO')->sum('valor');

        return [
            'titulos' => $rows->map(fn (Titulo $t) => $this->tituloOut($t))->all(),
            'resumo' => [
                'receber_aberto' => number_format((float) $abertoReceber, 2, '.', ''),
                'pagar_aberto' => number_format((float) $abertoPagar, 2, '.', ''),
            ],
        ];
    }

    /**
     * @param  array{tipo: string, natureza_id: int, valor: string|float, vencimento: string, parceiro_id?: int|null, descricao?: string|null}  $data
     */
    public function criarAvulso(array $data): Titulo
    {
        $tipo = strtoupper((string) $data['tipo']);
        if (! in_array($tipo, ['RECEBER', 'PAGAR'], true)) {
            throw ValidationException::withMessages(['tipo' => 'Tipo deve ser RECEBER ou PAGAR.']);
        }
        $natureza = FinanceiroNatureza::query()->where('id', (int) $data['natureza_id'])->where('ativo', true)->first();
        if (! $natureza) {
            throw ValidationException::withMessages(['natureza_id' => 'Natureza inválida.']);
        }
        $valor = number_format((float) $data['valor'], 2, '.', '');
        if (bccomp($valor, '0', 2) !== 1) {
            throw ValidationException::withMessages(['valor' => 'Valor deve ser maior que zero.']);
        }
        $parceiroId = isset($data['parceiro_id']) && $data['parceiro_id'] ? (int) $data['parceiro_id'] : null;
        if ($parceiroId && ! Parceiro::query()->where('id', $parceiroId)->exists()) {
            throw ValidationException::withMessages(['parceiro_id' => 'Parceiro não encontrado.']);
        }
        if (! $parceiroId) {
            $parceiroId = $this->parceiroAvulso()->id;
        }

        return Titulo::query()->create([
            'codigo' => CodigoSequencia::next('titulo', 'TIT-', 5, fn () => CodigoSequencia::maxSufixo('titulos')),
            'tipo' => $tipo,
            'faturamento_id' => null,
            'parceiro_id' => $parceiroId,
            'natureza_id' => $natureza->id,
            'origem' => 'AVULSO',
            'descricao' => isset($data['descricao']) ? mb_substr(trim((string) $data['descricao']), 0, 180) : null,
            'parcela' => 1,
            'parcelas_total' => 1,
            'valor' => $valor,
            'saldo' => $valor,
            'vencimento' => $data['vencimento'],
            'status' => 'ABERTO',
        ]);
    }

    public function cancelarAvulso(Titulo $titulo): Titulo
    {
        if ($titulo->origem !== 'AVULSO' || $titulo->status !== 'ABERTO') {
            throw ValidationException::withMessages(['titulo' => 'Só lançamento avulso em aberto pode ser cancelado.']);
        }
        $titulo->status = 'CANCELADO';
        $titulo->saldo = '0';
        $titulo->save();

        return $titulo;
    }

    /** @return list<array<string, mixed>> */
    public function nfeSemPagar(): array
    {
        $usados = Titulo::query()->whereNotNull('documento_entrada_id')->pluck('documento_entrada_id')->all();

        return DocumentoEntrada::query()
            ->where('tipo', 'NFE')
            ->where('status', 'LANCADO')
            ->when($usados !== [], fn ($q) => $q->whereNotIn('id', $usados))
            ->orderByDesc('id')
            ->limit(80)
            ->get()
            ->map(fn (DocumentoEntrada $d) => [
                'id' => $d->id,
                'codigo' => $d->codigo,
                'numero' => $d->numero,
                'emitente_nome' => $d->emitente_nome,
                'valor_total' => (string) $d->valor_total,
                'emitido_em' => optional($d->emitido_em)?->toDateString(),
                'parceiro_id' => $d->parceiro_id,
            ])->all();
    }

    /**
     * @param  array{natureza_id?: int|null, vencimento?: string|null, parcelas?: int|null}  $data
     * @return list<Titulo>
     */
    public function pagarNfe(DocumentoEntrada $doc, array $data): array
    {
        if ($doc->tipo !== 'NFE' || $doc->status !== 'LANCADO') {
            throw ValidationException::withMessages(['documento' => 'Só NF-e já lançada gera contas a pagar.']);
        }
        if (Titulo::query()->where('documento_entrada_id', $doc->id)->exists()) {
            throw ValidationException::withMessages(['documento' => 'Esta NF-e já tem contas a pagar.']);
        }
        $naturezaId = (int) ($data['natureza_id'] ?? FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->value('id'));
        $natureza = FinanceiroNatureza::query()->find($naturezaId);
        if (! $natureza) {
            throw ValidationException::withMessages(['natureza_id' => 'Natureza inválida.']);
        }
        $parceiroId = $doc->parceiro_id ?: $this->garantirParceiro((string) $doc->emitente_cnpj, (string) $doc->emitente_nome)->id;
        $parcelas = max(1, min(12, (int) ($data['parcelas'] ?? 1)));
        $venc = $data['vencimento'] ?? now()->toDateString();
        $total = number_format((float) $doc->valor_total, 2, '.', '');

        return DB::transaction(function () use ($doc, $natureza, $parceiroId, $parcelas, $venc, $total) {
            return $this->criarParcelas([
                'tipo' => 'PAGAR',
                'documento_entrada_id' => $doc->id,
                'parceiro_id' => $parceiroId,
                'natureza_id' => $natureza->id,
                'origem' => 'NFE_ENTRADA',
                'descricao' => 'NF-e '.($doc->numero ?: $doc->codigo),
                'valor' => $total,
                'vencimento' => $venc,
                'parcelas' => $parcelas,
            ]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function nfseLista(?string $status): array
    {
        $q = NfseTomada::query()->with(['parceiro:id,nome', 'natureza:id,nome']);
        if (in_array($status, ['CAIXA', 'VINCULADA', 'IGNORADA'], true)) {
            $q->where('status', $status);
        }

        return $q->orderByDesc('id')->limit(500)->get()->map(fn (NfseTomada $n) => $this->nfseOut($n))->all();
    }

    public function nfseUpload(UploadedFile $file, User $user): NfseTomada
    {
        $xml = (string) file_get_contents($file->getRealPath());
        if (trim($xml) === '' || ! str_contains($xml, '<')) {
            throw ValidationException::withMessages(['arquivo' => 'Envie o XML da NFS-e.']);
        }
        $nota = $this->nfseGuardarXml($xml, $user->id, true);
        if (! $nota) {
            throw ValidationException::withMessages(['arquivo' => 'Esta NFS-e já está na caixa.']);
        }

        return $nota;
    }

    public function nfseGuardarXml(string $xml, ?int $userId, bool $falharDuplicada = false): ?NfseTomada
    {
        if (trim($xml) === '' || ! str_contains($xml, '<')) {
            if ($falharDuplicada) {
                throw ValidationException::withMessages(['arquivo' => 'Envie o XML da NFS-e.']);
            }

            return null;
        }
        try {
            $meta = $this->lerNfse($xml);
        } catch (ValidationException $e) {
            if ($falharDuplicada) {
                throw $e;
            }

            return null;
        }
        if (NfseTomada::query()->where('chave', $meta['chave'])->exists()) {
            return null;
        }
        $path = 'nfse/'.$meta['chave'].'.xml';
        Storage::disk('local')->put($path, $xml);

        return NfseTomada::query()->create([
            'codigo' => CodigoSequencia::next('nfse_tomada', 'NFS-', 5, fn () => CodigoSequencia::maxSufixo('nfse_tomadas')),
            'chave' => $meta['chave'],
            'numero' => $meta['numero'],
            'emitido_em' => $meta['data'],
            'prestador_documento' => $meta['documento'],
            'prestador_nome' => $meta['nome'],
            'valor_total' => $meta['valor'],
            'status' => 'CAIXA',
            'xml_path' => $path,
            'uploaded_by' => $userId,
        ]);
    }

    /**
     * @param  array{natureza_id: int, vencimento?: string|null, parcelas?: int|null, parceiro_id?: int|null}  $data
     */
    public function nfseLancar(NfseTomada $nota, array $data): NfseTomada
    {
        if ($nota->status === 'VINCULADA') {
            return $nota->load('titulos');
        }
        if ($nota->status !== 'CAIXA') {
            throw ValidationException::withMessages(['nota' => 'Só NFS-e na caixa gera contas a pagar.']);
        }
        $natureza = FinanceiroNatureza::query()->where('id', (int) $data['natureza_id'])->where('ativo', true)->first();
        if (! $natureza) {
            throw ValidationException::withMessages(['natureza_id' => 'Informe a natureza.']);
        }
        $parceiro = null;
        if (! empty($data['parceiro_id'])) {
            $parceiro = Parceiro::query()->find((int) $data['parceiro_id']);
        }
        if (! $parceiro) {
            $parceiro = $this->garantirParceiro((string) $nota->prestador_documento, (string) $nota->prestador_nome);
        }
        $parcelas = max(1, min(12, (int) ($data['parcelas'] ?? 1)));
        $venc = $data['vencimento'] ?? ($nota->emitido_em?->toDateString() ?? now()->toDateString());
        $valor = number_format((float) ($nota->valor_total ?? 0), 2, '.', '');
        if (bccomp($valor, '0', 2) !== 1) {
            throw ValidationException::withMessages(['nota' => 'NFS-e sem valor para gerar o título.']);
        }

        return DB::transaction(function () use ($nota, $natureza, $parceiro, $parcelas, $venc, $valor) {
            $locked = NfseTomada::query()->where('id', $nota->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'VINCULADA') {
                return $locked;
            }
            $this->criarParcelas([
                'tipo' => 'PAGAR',
                'nfse_tomada_id' => $locked->id,
                'parceiro_id' => $parceiro->id,
                'natureza_id' => $natureza->id,
                'origem' => 'NFSE_TOMADA',
                'descricao' => 'NFS-e '.($locked->numero ?: $locked->codigo),
                'valor' => $valor,
                'vencimento' => $venc,
                'parcelas' => $parcelas,
            ]);
            $locked->status = 'VINCULADA';
            $locked->parceiro_id = $parceiro->id;
            $locked->natureza_id = $natureza->id;
            $locked->vinculado_em = now();
            $locked->save();

            return $locked->fresh(['titulos', 'parceiro', 'natureza']);
        });
    }

    public function nfseIgnorar(NfseTomada $nota): NfseTomada
    {
        if ($nota->status !== 'CAIXA') {
            throw ValidationException::withMessages(['nota' => 'Só NFS-e na caixa pode ser marcada sem interesse.']);
        }
        $nota->status = 'IGNORADA';
        $nota->save();

        return $nota;
    }

    public function nfseDesfazer(NfseTomada $nota): NfseTomada
    {
        if ($nota->status !== 'VINCULADA') {
            throw ValidationException::withMessages(['nota' => 'Esta NFS-e não está vinculada.']);
        }
        $titulos = Titulo::query()->where('nfse_tomada_id', $nota->id)->get();
        foreach ($titulos as $t) {
            if ($t->status !== 'ABERTO') {
                throw ValidationException::withMessages(['nota' => 'Desfazer só com títulos ainda em aberto.']);
            }
        }
        DB::transaction(function () use ($nota, $titulos) {
            foreach ($titulos as $t) {
                $t->status = 'CANCELADO';
                $t->saldo = '0';
                $t->save();
            }
            $nota->status = 'CAIXA';
            $nota->vinculado_em = null;
            $nota->save();
        });

        return $nota->fresh();
    }

    /**
     * Inter da empresa já cadastrado em Integrações aparece como conta pronta.
     *
     * @return array<string, mixed>
     */
    public function interDaEmpresa(): array
    {
        $meta = $this->integracoes->metadadosCobranca();
        $pronta = $this->interEmpresaPronta($meta);

        return [
            'configurado' => $pronta,
            'driver' => $meta['driver'] ?? null,
            'implantado' => (bool) ($meta['implantado'] ?? false),
            'fonte' => $meta['fonte'] ?? null,
            'separado_da_plataforma' => (bool) ($meta['separado_da_plataforma'] ?? false),
            'client_id_hint' => $meta['client_id_hint'] ?? null,
            'conta_corrente_hint' => $meta['conta_corrente_hint'] ?? null,
            'has_cert' => (bool) ($meta['has_cert'] ?? false),
            'has_key' => (bool) ($meta['has_key'] ?? false),
        ];
    }

    /** @param  array<string, mixed>  $meta */
    private function interEmpresaPronta(array $meta): bool
    {
        return (bool) ($meta['configurado'] ?? false)
            && (bool) ($meta['has_client_id'] ?? false)
            && (bool) ($meta['has_client_secret'] ?? false)
            && (bool) ($meta['has_cert'] ?? false)
            && (bool) ($meta['has_key'] ?? false)
            && (bool) ($meta['separado_da_plataforma'] ?? false);
    }

    private function garantirContaInter(): void
    {
        $meta = $this->integracoes->metadadosCobranca();
        if (! $this->interEmpresaPronta($meta)) {
            return;
        }

        DB::transaction(function () use ($meta): void {
            if (FinanceiroConta::query()->where('origem', 'INTER')->lockForUpdate()->exists()) {
                return;
            }
            $hint = trim((string) ($meta['conta_corrente_hint'] ?? ''));
            FinanceiroConta::query()->create([
                'nome' => $hint !== '' ? mb_substr('Inter '.$hint, 0, 80) : 'Inter',
                'banco' => 'Inter',
                'origem' => 'INTER',
                'numero' => null,
                'ativo' => true,
            ]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function contas(): array
    {
        $this->garantirContaInter();

        return FinanceiroConta::query()->orderBy('nome')->get()->map(function (FinanceiroConta $c) {
            $saldo = (string) FinanceiroMovimento::query()->where('conta_id', $c->id)->where('status', '!=', 'IGNORADO')->sum('valor');

            return [
                'id' => $c->id,
                'nome' => $c->nome,
                'banco' => $c->banco,
                'origem' => $c->origem,
                'agencia' => $c->agencia,
                'numero' => $c->numero,
                'ativo' => (bool) $c->ativo,
                'saldo' => number_format((float) $saldo, 2, '.', ''),
            ];
        })->all();
    }

    /** @param  array{nome: string, banco?: string|null, origem?: string|null, agencia?: string|null, numero?: string|null}  $data */
    public function criarConta(array $data): FinanceiroConta
    {
        $origem = strtoupper((string) ($data['origem'] ?? 'MANUAL'));
        if (! in_array($origem, ['INTER', 'OFX', 'MANUAL'], true)) {
            $origem = 'MANUAL';
        }

        return FinanceiroConta::query()->create([
            'nome' => mb_substr(trim($data['nome']), 0, 80),
            'banco' => isset($data['banco']) ? mb_substr(trim((string) $data['banco']), 0, 40) : null,
            'origem' => $origem,
            'agencia' => $data['agencia'] ?? null,
            'numero' => $data['numero'] ?? null,
            'ativo' => true,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function movimentos(?int $contaId, ?string $status): array
    {
        $q = FinanceiroMovimento::query()->with([
            'conta:id,nome',
            'natureza:id,nome',
            'conciliacoes.titulo.cliente:id,nome',
            'conciliacoes.titulo.natureza:id,nome',
        ]);
        if ($contaId) {
            $q->where('conta_id', $contaId);
        }
        if (in_array($status, ['PENDENTE', 'CONCILIADO', 'IGNORADO'], true)) {
            $q->where('status', $status);
        }

        return $q->orderByDesc('data')->orderByDesc('id')->limit(1000)->get()->map(function (FinanceiroMovimento $m) {
            $out = $this->movOut($m);
            $out['sugestoes'] = $m->status === 'PENDENTE' ? $this->sugestoes($m) : [];

            return $out;
        })->all();
    }

    /** @param  array{conta_id: int, data: string, valor: string|float, descricao?: string|null, natureza_id?: int|null}  $data */
    public function movimentoManual(array $data): FinanceiroMovimento
    {
        $conta = FinanceiroConta::query()->find((int) $data['conta_id']);
        if (! $conta) {
            throw ValidationException::withMessages(['conta_id' => 'Conta não encontrada.']);
        }

        return FinanceiroMovimento::query()->create([
            'conta_id' => $conta->id,
            'data' => $data['data'],
            'valor' => number_format((float) $data['valor'], 2, '.', ''),
            'descricao' => isset($data['descricao']) ? mb_substr(trim((string) $data['descricao']), 0, 180) : null,
            'fitid' => null,
            'origem' => 'MANUAL',
            'status' => 'PENDENTE',
            'natureza_id' => $data['natureza_id'] ?? null,
        ]);
    }

    /** @return array{importados: int, repetidos: int} */
    public function importarOfx(FinanceiroConta $conta, string $conteudo): array
    {
        $itens = $this->parseOfx($conteudo);
        if ($itens === []) {
            throw ValidationException::withMessages(['arquivo' => 'Nenhum lançamento OFX encontrado.']);
        }
        $novos = 0;
        $repetidos = 0;
        foreach ($itens as $item) {
            $fitid = $item['fitid'];
            if ($fitid !== null && FinanceiroMovimento::query()->where('conta_id', $conta->id)->where('fitid', $fitid)->exists()) {
                $repetidos++;
                continue;
            }
            FinanceiroMovimento::query()->create([
                'conta_id' => $conta->id,
                'data' => $item['data'],
                'valor' => $item['valor'],
                'descricao' => $item['descricao'],
                'fitid' => $fitid,
                'origem' => 'OFX',
                'status' => 'PENDENTE',
            ]);
            $novos++;
        }

        return ['importados' => $novos, 'repetidos' => $repetidos];
    }

    /** @return array{importados: int, repetidos: int} */
    public function puxarExtratoInter(FinanceiroConta $conta, string $de, string $ate): array
    {
        if ($conta->origem !== 'INTER') {
            throw ValidationException::withMessages(['conta' => 'Extrato por API vale para conta marcada como Inter.']);
        }
        $itens = $this->extratoInter->consultar($de, $ate);
        $novos = 0;
        $repetidos = 0;
        foreach ($itens as $item) {
            $fitid = $item['fitid'];
            if (FinanceiroMovimento::query()->where('conta_id', $conta->id)->where('fitid', $fitid)->exists()) {
                $repetidos++;
                continue;
            }
            FinanceiroMovimento::query()->create([
                'conta_id' => $conta->id,
                'data' => $item['data'],
                'valor' => $item['valor'],
                'descricao' => $item['descricao'],
                'fitid' => $fitid,
                'origem' => 'INTER',
                'status' => 'PENDENTE',
            ]);
            $novos++;
        }

        return ['importados' => $novos, 'repetidos' => $repetidos];
    }

    /** @return list<array<string, mixed>> */
    public function sugestoes(FinanceiroMovimento $mov): array
    {
        if ($mov->status !== 'PENDENTE') {
            return [];
        }
        $valorAbs = number_format(abs((float) $mov->valor), 2, '.', '');
        $credito = (float) $mov->valor >= 0;
        $tipo = $credito ? 'RECEBER' : 'PAGAR';
        $de = $mov->data->copy()->subDays(5)->toDateString();
        $ate = $mov->data->copy()->addDays(5)->toDateString();

        $candidatos = Titulo::query()
            ->with(['cliente:id,nome', 'faturamento.venda'])
            ->where('tipo', $tipo)
            ->whereIn('status', ['ABERTO', 'BAIXADO'])
            ->where('valor', $valorAbs)
            ->where(function ($q) use ($de, $ate) {
                $q->whereBetween('vencimento', [$de, $ate])
                    ->orWhereBetween('baixado_em', [$de.' 00:00:00', $ate.' 23:59:59']);
            })
            ->whereDoesntHave('conciliacoes')
            ->limit(8)
            ->get();

        $desc = mb_strtoupper((string) $mov->descricao);
        $out = [];
        foreach ($candidatos as $t) {
            $motivo = 'valor e data';
            $venda = $t->faturamento?->venda;
            if ($venda instanceof Venda) {
                $txid = (string) ($venda->cobranca_txid ?? '');
                $cod = (string) ($venda->cobranca_codigo_solicitacao ?? '');
                if (($txid !== '' && str_contains($desc, mb_strtoupper($txid)))
                    || ($cod !== '' && str_contains($desc, mb_strtoupper($cod)))) {
                    $motivo = 'cobrança Inter';
                }
            }
            $out[] = [
                'titulo_id' => $t->id,
                'codigo' => $t->codigo,
                'parceiro' => $t->cliente?->nome,
                'valor' => (string) $t->valor,
                'status' => $t->status,
                'motivo' => $motivo,
            ];
        }

        usort($out, fn ($a, $b) => ($a['motivo'] === 'cobrança Inter' ? 0 : 1) <=> ($b['motivo'] === 'cobrança Inter' ? 0 : 1));

        return $out;
    }

    /**
     * @param  list<int>  $tituloIds
     */
    public function conciliar(FinanceiroMovimento $mov, array $tituloIds, User $user, ?int $naturezaId = null): FinanceiroMovimento
    {
        if ($mov->status !== 'PENDENTE') {
            throw ValidationException::withMessages(['movimento' => 'Movimento já conciliado ou ignorado.']);
        }
        $tituloIds = array_values(array_unique(array_map('intval', $tituloIds)));
        if ($tituloIds === [] && ! $naturezaId) {
            throw ValidationException::withMessages(['titulos' => 'Vincule um título ou informe a natureza (tarifa, transferência).']);
        }

        return DB::transaction(function () use ($mov, $tituloIds, $user, $naturezaId) {
            $mov = FinanceiroMovimento::query()->where('id', $mov->id)->lockForUpdate()->firstOrFail();
            $naturezaDoTitulo = null;
            foreach ($tituloIds as $id) {
                $titulo = Titulo::query()->where('id', $id)->lockForUpdate()->first();
                if (! $titulo || $titulo->status === 'CANCELADO') {
                    throw ValidationException::withMessages(['titulos' => 'Título inválido para conciliar.']);
                }
                $baixou = false;
                if ($titulo->status === 'ABERTO') {
                    $this->baixas->baixar($titulo, $user, 'Conciliação bancária');
                    $baixou = true;
                }
                FinanceiroConciliacao::query()->create([
                    'movimento_id' => $mov->id,
                    'titulo_id' => $titulo->id,
                    'valor' => $titulo->valor,
                    'baixou_titulo' => $baixou,
                ]);
                if ($naturezaDoTitulo === null && $titulo->natureza_id) {
                    $naturezaDoTitulo = (int) $titulo->natureza_id;
                }
            }
            // Tipo explícito na classificação, ou herda do título vinculado (visível no extrato).
            if ($naturezaId) {
                $this->naturezaAtivaOrFail($naturezaId);
                $mov->natureza_id = $naturezaId;
            } elseif ($naturezaDoTitulo && ! $mov->natureza_id) {
                $mov->natureza_id = $naturezaDoTitulo;
            }
            $mov->status = 'CONCILIADO';
            $mov->save();

            return $mov->fresh(['conciliacoes', 'natureza']);
        });
    }

    public function desfazerMovimento(FinanceiroMovimento $mov): FinanceiroMovimento
    {
        if (! in_array($mov->status, ['CONCILIADO', 'IGNORADO'], true)) {
            throw ValidationException::withMessages(['movimento' => 'Só lançamento conferido ou ignorado pode ser revertido.']);
        }

        return DB::transaction(function () use ($mov) {
            $mov = FinanceiroMovimento::query()->where('id', $mov->id)->lockForUpdate()->firstOrFail();
            $vinculos = FinanceiroConciliacao::query()->where('movimento_id', $mov->id)->lockForUpdate()->get();

            foreach ($vinculos as $vinculo) {
                $titulo = Titulo::query()->where('id', $vinculo->titulo_id)->lockForUpdate()->first();
                $deveReabrir = $titulo
                    && $titulo->status === 'BAIXADO'
                    && $titulo->baixa_origem !== Titulo::BAIXA_PRE_RECEBIMENTO
                    && ($vinculo->baixou_titulo || $this->baixaFeitaNesteVinculo($titulo, $vinculo));

                $vinculo->delete();

                if (! $deveReabrir || ! $titulo) {
                    continue;
                }

                $aindaLigado = FinanceiroConciliacao::query()->where('titulo_id', $titulo->id)->exists();
                if ($aindaLigado) {
                    continue;
                }

                $titulo->status = 'ABERTO';
                $titulo->baixado_em = null;
                $titulo->baixa_origem = null;
                $titulo->saldo = $titulo->valor;
                $titulo->save();
            }

            $mov->natureza_id = null;
            $mov->status = 'PENDENTE';
            $mov->save();

            return $mov->fresh(['conta', 'natureza', 'conciliacoes.titulo.cliente', 'conciliacoes.titulo.natureza']);
        });
    }

    private function baixaFeitaNesteVinculo(Titulo $titulo, FinanceiroConciliacao $vinculo): bool
    {
        if (! $titulo->baixado_em || ! $vinculo->created_at) {
            return false;
        }

        return abs($titulo->baixado_em->diffInSeconds($vinculo->created_at)) <= 120;
    }

    public function ignorarMovimento(FinanceiroMovimento $mov): FinanceiroMovimento
    {
        if ($mov->status !== 'PENDENTE') {
            throw ValidationException::withMessages(['movimento' => 'Só movimento pendente pode ser ignorado.']);
        }
        $mov->status = 'IGNORADO';
        $mov->save();

        return $mov;
    }

    /**
     * @return array<string, mixed>
     */
    public function resultado(string $de, string $ate): array
    {
        $baixas = Titulo::query()
            ->with(['natureza', 'conciliacoes.movimento.natureza'])
            ->where('status', 'BAIXADO')
            ->whereBetween('baixado_em', [$de.' 00:00:00', $ate.' 23:59:59'])
            ->get();

        $porNatureza = [];
        $receitas = '0.00';
        $despesas = '0.00';
        // Baixas sem vínculo no extrato: usadas para não contar de novo a classificação avulsa equivalente.
        $baixasOrfas = [];

        foreach ($baixas as $t) {
            // Tipo do extrato (movimento) prevalece sobre a natureza cadastral do título.
            $naturezaMov = $t->conciliacoes
                ->map(fn (FinanceiroConciliacao $c) => $c->movimento?->natureza)
                ->first(fn ($n) => $n !== null);
            $natureza = $naturezaMov ?? $t->natureza;
            $grupo = $natureza?->grupo ?? ($t->tipo === 'PAGAR' ? 'DESPESA' : 'RECEITA');
            if ($grupo === 'TRANSFERENCIA') {
                continue;
            }
            $nome = $natureza?->nome ?? ($t->tipo === 'PAGAR' ? 'Sem tipo' : 'Receita de venda');
            $chave = $grupo.'|'.$nome;
            $porNatureza[$chave] ??= ['natureza' => $nome, 'grupo' => $grupo, 'valor' => '0.00'];
            $porNatureza[$chave]['valor'] = bcadd($porNatureza[$chave]['valor'], (string) $t->valor, 2);
            if ($grupo === 'RECEITA') {
                $receitas = bcadd($receitas, (string) $t->valor, 2);
            } else {
                $despesas = bcadd($despesas, (string) $t->valor, 2);
            }
            if ($t->conciliacoes->isEmpty() && $t->natureza_id) {
                $chaveOrfa = (int) $t->natureza_id.'|'.number_format((float) $t->valor, 2, '.', '');
                $baixasOrfas[$chaveOrfa] = ($baixasOrfas[$chaveOrfa] ?? 0) + 1;
            }
        }

        // Classificações do extrato sem título (tarifa, pix avulso, etc.) entram pelo Tipo do movimento.
        $classificados = FinanceiroMovimento::query()
            ->with('natureza')
            ->where('status', 'CONCILIADO')
            ->whereBetween('data', [$de, $ate])
            ->whereDoesntHave('conciliacoes')
            ->whereNotNull('natureza_id')
            ->get();

        foreach ($classificados as $m) {
            $natureza = $m->natureza;
            $grupo = $natureza?->grupo ?? (bccomp((string) $m->valor, '0', 2) >= 0 ? 'RECEITA' : 'DESPESA');
            if ($grupo === 'TRANSFERENCIA' || ! $natureza) {
                continue;
            }
            $valor = ltrim((string) $m->valor, '-');
            $chaveOrfa = (int) $m->natureza_id.'|'.number_format((float) $valor, 2, '.', '');
            if (($baixasOrfas[$chaveOrfa] ?? 0) > 0) {
                $baixasOrfas[$chaveOrfa]--;

                continue;
            }
            $nome = $natureza->nome;
            $chave = $grupo.'|'.$nome;
            $porNatureza[$chave] ??= ['natureza' => $nome, 'grupo' => $grupo, 'valor' => '0.00'];
            $porNatureza[$chave]['valor'] = bcadd($porNatureza[$chave]['valor'], $valor, 2);
            if ($grupo === 'RECEITA') {
                $receitas = bcadd($receitas, $valor, 2);
            } else {
                $despesas = bcadd($despesas, $valor, 2);
            }
        }

        $lista = array_values($porNatureza);
        usort($lista, function (array $a, array $b): int {
            $ordem = ['RECEITA' => 0, 'DESPESA' => 1, 'TRANSFERENCIA' => 2];
            $ga = $ordem[$a['grupo']] ?? 9;
            $gb = $ordem[$b['grupo']] ?? 9;
            if ($ga !== $gb) {
                return $ga <=> $gb;
            }

            return bccomp($b['valor'], $a['valor'], 2);
        });

        $previstoReceber = (string) Titulo::query()->where('tipo', 'RECEBER')->where('status', 'ABERTO')->whereBetween('vencimento', [$de, $ate])->sum('valor');
        $previstoPagar = (string) Titulo::query()->where('tipo', 'PAGAR')->where('status', 'ABERTO')->whereBetween('vencimento', [$de, $ate])->sum('valor');
        $realizado = (string) FinanceiroMovimento::query()->where('status', 'CONCILIADO')->whereBetween('data', [$de, $ate])->sum('valor');

        $contas = $this->contas();

        return [
            'de' => $de,
            'ate' => $ate,
            'receitas' => $receitas,
            'despesas' => $despesas,
            'resultado' => bcsub($receitas, $despesas, 2),
            'por_natureza' => $lista,
            'fluxo' => [
                'previsto_receber' => number_format((float) $previstoReceber, 2, '.', ''),
                'previsto_pagar' => number_format((float) $previstoPagar, 2, '.', ''),
                'previsto_liquido' => bcsub(number_format((float) $previstoReceber, 2, '.', ''), number_format((float) $previstoPagar, 2, '.', ''), 2),
                'realizado_conciliado' => number_format((float) $realizado, 2, '.', ''),
            ],
            'contas' => $contas,
        ];
    }

    /** @return array<string, mixed> */
    public function tituloOut(Titulo $t): array
    {
        return [
            'id' => $t->id,
            'codigo' => $t->codigo,
            'tipo' => $t->tipo ?: 'RECEBER',
            'status' => $t->status,
            'origem' => $t->origem,
            'descricao' => $t->descricao,
            'parcela' => $t->parcela,
            'parcelas_total' => $t->parcelas_total,
            'valor' => (string) $t->valor,
            'saldo' => (string) ($t->saldo ?? $t->valor),
            'vencimento' => $t->vencimento?->toDateString(),
            'baixado_em' => $t->baixado_em?->toIso8601String(),
            'baixa_origem' => $t->baixa_origem,
            'parceiro' => $t->cliente?->nome,
            'natureza' => $t->natureza?->nome,
            'natureza_id' => $t->natureza_id,
            'faturamento' => $t->faturamento?->codigo,
            'documento_entrada_id' => $t->documento_entrada_id,
            'nfse_tomada_id' => $t->nfse_tomada_id,
        ];
    }

    /** @return array<string, mixed> */
    public function nfseOut(NfseTomada $n): array
    {
        return [
            'id' => $n->id,
            'codigo' => $n->codigo,
            'chave' => $n->chave,
            'numero' => $n->numero,
            'emitido_em' => $n->emitido_em?->toDateString(),
            'prestador_documento' => $n->prestador_documento,
            'prestador_nome' => $n->prestador_nome,
            'valor_total' => $n->valor_total !== null ? (string) $n->valor_total : null,
            'status' => $n->status,
            'parceiro' => $n->parceiro?->nome,
            'natureza' => $n->natureza?->nome,
        ];
    }

    /** @return array<string, mixed> */
    public function movOut(FinanceiroMovimento $m): array
    {
        return [
            'id' => $m->id,
            'conta_id' => $m->conta_id,
            'conta' => $m->conta?->nome,
            'data' => $m->data?->toDateString(),
            'valor' => (string) $m->valor,
            'descricao' => $m->descricao,
            'origem' => $m->origem,
            'status' => $m->status,
            'natureza' => $m->natureza?->nome,
            'natureza_id' => $m->natureza_id,
            'titulos' => $m->relationLoaded('conciliacoes') ? $m->conciliacoes->pluck('titulo_id')->all() : [],
            'vinculos' => $m->relationLoaded('conciliacoes')
                ? $m->conciliacoes->map(fn (FinanceiroConciliacao $c) => [
                    'id' => $c->titulo_id,
                    'codigo' => $c->titulo?->codigo,
                    'parceiro' => $c->titulo?->cliente?->nome,
                    'valor' => (string) $c->valor,
                    'status' => $c->titulo?->status,
                    'natureza' => $c->titulo?->natureza?->nome,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return list<Titulo>
     */
    private function criarParcelas(array $base): array
    {
        $n = (int) $base['parcelas'];
        $total = (string) $base['valor'];
        $parte = bcdiv($total, (string) $n, 2);
        $criados = [];
        $acum = '0.00';
        for ($i = 1; $i <= $n; $i++) {
            $valor = $i === $n ? bcsub($total, $acum, 2) : $parte;
            $acum = bcadd($acum, $valor, 2);
            $venc = date('Y-m-d', strtotime($base['vencimento'].' +'.($i - 1).' month'));
            $criados[] = Titulo::query()->create([
                'codigo' => CodigoSequencia::next('titulo', 'TIT-', 5, fn () => CodigoSequencia::maxSufixo('titulos')),
                'tipo' => $base['tipo'],
                'faturamento_id' => null,
                'documento_entrada_id' => $base['documento_entrada_id'] ?? null,
                'nfse_tomada_id' => $base['nfse_tomada_id'] ?? null,
                'parceiro_id' => $base['parceiro_id'],
                'natureza_id' => $base['natureza_id'],
                'origem' => $base['origem'],
                'descricao' => $base['descricao'],
                'parcela' => $i,
                'parcelas_total' => $n,
                'valor' => $valor,
                'saldo' => $valor,
                'vencimento' => $venc,
                'status' => 'ABERTO',
            ]);
        }

        return $criados;
    }

    private function garantirParceiro(string $documento, string $nome): Parceiro
    {
        $doc = preg_replace('/\D/', '', $documento) ?: '';
        if ($doc !== '') {
            $achado = Parceiro::query()->where('documento', $doc)->first();
            if ($achado) {
                return $achado;
            }
        }
        $nome = trim($nome) !== '' ? trim($nome) : 'Prestador';

        return Parceiro::query()->create([
            'codigo' => CodigoSequencia::next('parceiro', 'PAR-', 5, fn () => CodigoSequencia::maxSufixo('parceiros')),
            'papel' => 'FORNECEDOR',
            'documento' => $doc !== '' ? $doc : substr(preg_replace('/\D/', '', (string) now()->format('ymdHis').random_int(10, 99)) ?: '90000000000000', 0, 14),
            'nome' => mb_substr($nome, 0, 160),
            'ativo' => true,
        ]);
    }

    private function parceiroAvulso(): Parceiro
    {
        $existente = Parceiro::query()->where('codigo', 'PAR-AVULSO')->first();
        if ($existente) {
            return $existente;
        }

        return Parceiro::query()->create([
            'codigo' => 'PAR-AVULSO',
            'papel' => 'AMBOS',
            'documento' => '00000000000000',
            'nome' => 'Lançamento avulso',
            'ativo' => true,
        ]);
    }

    /**
     * @return array{chave: string, numero: ?string, data: ?string, documento: ?string, nome: ?string, valor: ?string}
     */
    private function lerNfse(string $xml): array
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        if (! @$doc->loadXML($xml)) {
            throw ValidationException::withMessages(['arquivo' => 'XML da NFS-e inválido.']);
        }
        $xp = new \DOMXPath($doc);
        $texto = function (string $q) use ($xp): string {
            $nodes = $xp->query($q);
            if ($nodes === false || $nodes->length < 1) {
                return '';
            }

            return trim((string) $nodes->item(0)?->textContent);
        };
        $chave = $texto('//*[local-name()="chNFSe"]');
        if ($chave === '') {
            $inf = $xp->query('//*[local-name()="infNFSe"]')->item(0);
            if ($inf instanceof \DOMElement) {
                $chave = preg_replace('/\D/', '', $inf->getAttribute('Id')) ?: '';
            }
        }
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        if (strlen($chave) < 20) {
            $chave = substr(hash('sha256', $xml), 0, 50);
        }
        $docPrest = $texto('//*[local-name()="prest"]/*[local-name()="CNPJ"]')
            ?: $texto('//*[local-name()="emit"]/*[local-name()="CNPJ"]')
            ?: $texto('//*[local-name()="prest"]/*[local-name()="CPF"]');
        $nome = $texto('//*[local-name()="emit"]/*[local-name()="xNome"]')
            ?: $texto('//*[local-name()="prest"]/*[local-name()="xNome"]');
        $valor = $texto('//*[local-name()="vServ"]') ?: $texto('//*[local-name()="vLiq"]');
        $numero = $texto('//*[local-name()="nNFSe"]') ?: $texto('//*[local-name()="nDPS"]');
        $dh = $texto('//*[local-name()="dhEmi"]') ?: $texto('//*[local-name()="dhProc"]');

        return [
            'chave' => mb_substr($chave, 0, 60),
            'numero' => $numero !== '' ? mb_substr($numero, 0, 24) : null,
            'data' => strlen($dh) >= 10 ? substr($dh, 0, 10) : null,
            'documento' => ($d = preg_replace('/\D/', '', $docPrest) ?: '') !== '' ? $d : null,
            'nome' => $nome !== '' ? mb_substr($nome, 0, 160) : null,
            'valor' => $valor !== '' && is_numeric($valor) ? number_format((float) $valor, 2, '.', '') : null,
        ];
    }

    /**
     * @return list<array{data: string, valor: string, fitid: ?string, descricao: ?string}>
     */
    private function parseOfx(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (! preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/is', $raw, $blocos)) {
            preg_match_all('/<STMTTRN>(.*?)(?=<STMTTRN>|<\/BANKTRANLIST>|$)/is', $raw, $blocos);
        }
        $out = [];
        foreach ($blocos[1] ?? [] as $bloco) {
            $tag = function (string $name) use ($bloco): string {
                if (preg_match('/<'.$name.'>([^<\n]+)/i', $bloco, $m)) {
                    return trim($m[1]);
                }

                return '';
            };
            $dt = preg_replace('/\D/', '', $tag('DTPOSTED')) ?: '';
            $amt = str_replace(',', '.', $tag('TRNAMT'));
            if (strlen($dt) < 8 || $amt === '' || ! is_numeric($amt)) {
                continue;
            }
            $fitid = $tag('FITID');
            $memo = $tag('MEMO') ?: $tag('NAME');
            $out[] = [
                'data' => substr($dt, 0, 4).'-'.substr($dt, 4, 2).'-'.substr($dt, 6, 2),
                'valor' => number_format((float) $amt, 2, '.', ''),
                'fitid' => $fitid !== '' ? mb_substr($fitid, 0, 80) : null,
                'descricao' => $memo !== '' ? mb_substr($memo, 0, 180) : null,
            ];
        }

        return $out;
    }
}
