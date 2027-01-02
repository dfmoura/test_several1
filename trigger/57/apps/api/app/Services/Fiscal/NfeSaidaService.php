<?php

namespace App\Services\Fiscal;

use App\Models\DocumentoFiscalSaida;
use App\Models\DocumentoFiscalSaidaEvento;
use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Produto;
use App\Models\User;
use App\Models\VendaItem;
use App\Services\Estoque\EstoqueMovimentoService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Fiscal\NfeImpostoSaida;
use App\Services\Fiscal\ProdutoFiscalResolver;
use App\Services\Fiscal\SetupFiscalService;
use App\Services\Fiscal\Sefaz\NfeAutorizacaoService;
use App\Services\Fiscal\Sefaz\NfeEventoService;
use App\Services\Fiscal\Sefaz\NfeSefazResultado;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Parceiros\ClienteAptidao;
use App\Services\Produtos\UnidadeEtiquetaService;
use App\Services\Vendas\VendaService;
use App\Support\ModeloRotulo;
use App\Support\UnidadeEtiqueta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Emissão NF-e de saída + eventos cancel/CC-e (BL-020 / BL-019).
 * stub = prévia · lab_oficial = AUTORIZADO local · sefaz = homolog/prod.
 */
final class NfeSaidaService
{
    public function __construct(
        private readonly EstoqueMovimentoService $estoque,
        private readonly EstoqueVolumeService $volumes,
        private readonly VendaService $vendas,
        private readonly NfeAutorizacaoService $sefaz,
        private readonly NfeEventoService $eventos,
        private readonly NfeXmlBuilderLite $xmlBuilder,
        private readonly ClienteAptidao $clienteAptidao,
        private readonly NfeVolumesTransporte $volumesTransporte,
        private readonly UnidadeEtiquetaService $unidadeEtiqueta,
    ) {}

    /**
     * @return array{dfs: DocumentoFiscalSaida, movimentos: list<array<string, mixed>>, idempotente: bool, avisos: list<string>, modo: string}
     */
    public function emitir(Faturamento $fat, User $user, string $modo = 'auto'): array
    {
        $modo = $this->resolverModo($modo);

        // Fase 1: validar + caminhos locais (stub/lab) em transação curta.
        // SEFAZ NÃO roda dentro de TX — evita NF autorizada com rollback local (P0-06).
        $prep = DB::transaction(function () use ($fat, $user, $modo) {
            $fat = Faturamento::query()->where('id', $fat->id)->lockForUpdate()->firstOrFail();
            $fat->load(['dfs', 'venda.itens.produto.modelo', 'cliente']);

            if ($fat->status !== 'CONFIRMADO') {
                throw ValidationException::withMessages(['faturamento' => 'FAT precisa estar CONFIRMADO.']);
            }

            $cliente = $fat->cliente;
            if ($cliente) {
                $apt = $this->clienteAptidao->avaliar($cliente);
                if (! $apt['apto']) {
                    throw ValidationException::withMessages([
                        'cliente' => 'Cliente inapto a NF-e: '.implode(', ', $apt['faltantes']),
                    ]);
                }
            }

            app(SetupFiscalService::class)->assertEmissao(Empresa::query()->first());

            $dfs = $fat->dfs;
            if (! $dfs) {
                throw ValidationException::withMessages(['dfs' => 'DFS não planejado.']);
            }
            $dfs = DocumentoFiscalSaida::query()->where('id', $dfs->id)->lockForUpdate()->firstOrFail();

            if ($dfs->status === 'AUTORIZADO') {
                return [
                    'done' => true,
                    'out' => [
                        'dfs' => $dfs->fresh(),
                        'movimentos' => [],
                        'idempotente' => true,
                        'avisos' => ['NF já autorizada — nada a fazer.'],
                        'modo' => $modo,
                    ],
                ];
            }
            if (! in_array($dfs->status, ['PLANEJADO', 'STUB', 'REJEITADO', 'ERRO', 'PROCESSANDO'], true)) {
                throw ValidationException::withMessages([
                    'dfs' => "DFS em status {$dfs->status} não permite emissão.",
                ]);
            }

            if ($modo === 'stub') {
                return ['done' => true, 'out' => $this->emitirStub($dfs, $modo)];
            }
            if ($modo === 'lab_oficial') {
                $this->unidadeEtiqueta->assertEmissao($fat);

                return ['done' => true, 'out' => $this->emitirLab($fat, $dfs, $user, $modo)];
            }

            return [
                'done' => false,
                'fat_id' => (int) $fat->id,
                'dfs_id' => (int) $dfs->id,
                'dfs_status' => (string) $dfs->status,
                'chave' => (string) ($dfs->chave_acesso ?: ''),
                'modo' => $modo,
            ];
        });

        if (! empty($prep['done'])) {
            return $prep['out'];
        }

        $fat = Faturamento::query()->with(['dfs', 'venda.itens.produto.modelo', 'cliente'])->findOrFail($prep['fat_id']);
        $dfs = DocumentoFiscalSaida::query()->findOrFail($prep['dfs_id']);
        $modo = $prep['modo'];

        // Fase 1b: ERRO/PROCESSANDO com chave — consultar SEFAZ antes de nova numeração (P0-07).
        if (
            in_array($prep['dfs_status'], ['ERRO', 'PROCESSANDO'], true)
            && strlen(preg_replace('/\D/', '', $prep['chave']) ?: '') === 44
        ) {
            $recuperado = $this->tentarRecuperarAutorizacao($fat, $dfs, $user, $modo);
            if ($recuperado !== null) {
                return $recuperado;
            }
            $dfs = $dfs->fresh() ?? $dfs;
        }

        // Depois da recuperação: nota já autorizada na SEFAZ nunca é barrada aqui.
        $this->unidadeEtiqueta->assertEmissao($fat);

        $out = $this->emitirSefaz($fat, $dfs, $user, $modo);

        if (! empty($out['_falha_sefaz'])) {
            throw ValidationException::withMessages(['sefaz' => (string) $out['_falha_sefaz']]);
        }

        return $out;
    }

    /**
     * Se a SEFAZ já autorizou (timeout local), aplica AUTORIZADO sem nova chave/nNF.
     *
     * @return array{dfs: DocumentoFiscalSaida, movimentos: list<array<string, mixed>>, idempotente: bool, avisos: list<string>, modo: string}|null
     */
    private function tentarRecuperarAutorizacao(Faturamento $fat, DocumentoFiscalSaida $dfs, User $user, string $modo): ?array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa || ! $dfs->chave_acesso) {
            return null;
        }

        try {
            $res = $this->sefaz->consultarChave($empresa, (string) $dfs->chave_acesso);
        } catch (\Throwable) {
            return null;
        }

        if ($res->status !== NfeSefazResultado::STATUS_AUTORIZADO) {
            return null;
        }

        return DB::transaction(function () use ($fat, $dfs, $user, $modo, $res) {
            $dfs = DocumentoFiscalSaida::query()->where('id', $dfs->id)->lockForUpdate()->firstOrFail();
            if ($dfs->status === 'AUTORIZADO') {
                return [
                    'dfs' => $dfs->fresh(),
                    'movimentos' => [],
                    'idempotente' => true,
                    'avisos' => ['NF já autorizada — nada a fazer.'],
                    'modo' => $modo,
                ];
            }

            $fat = Faturamento::query()->where('id', $fat->id)->lockForUpdate()->firstOrFail();
            $fat->load(['venda.itens.produto.modelo', 'cliente']);

            $dfs->status = 'AUTORIZADO';
            $dfs->autorizado_em = now();
            $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
                'origem' => 'SEFAZ',
                'cStat' => $res->cStat,
                'protocolo' => $res->protocolo,
                'mensagem' => $res->mensagem,
                'recuperado_consulta' => true,
                'autorizado_em' => now()->toIso8601String(),
            ]);
            $dfs->save();

            $xml = is_string($res->xmlRetorno) ? $res->xmlRetorno : '';
            if ($xml !== '') {
                $this->persistirXmlSaida($dfs, $xml);
            }

            return [
                'dfs' => $dfs->fresh(),
                'movimentos' => $this->baixarEstoque($fat, $dfs, $user),
                'idempotente' => true,
                'avisos' => [
                    'NF-e já estava autorizada na SEFAZ (recuperada por consulta) · protocolo '.($res->protocolo ?? '—'),
                ],
                'modo' => $modo,
            ];
        });
    }

    /**
     * Capacidades para a UI (sem jargão interno).
     *
     * @return array<string, mixed>
     */
    public function capacidades(?Empresa $empresa = null): array
    {
        $empresa ??= Empresa::query()->first();
        $stage = (string) config('literp.stage', 'local');
        $sefaz = $this->sefaz->sefazDisponivel();
        $a1 = $empresa ? app(\App\Services\A1\CertificadoA1Service::class)->aptoOperacional($empresa) : false;
        $lab = (bool) config('literp.permitir_autorizacao_lab', false);

        $driver = strtolower((string) config('literp.nfe.driver', 'sefaz'));
        $uf = strtoupper(trim((string) ($empresa->uf ?? '')));
        $tpAmb = $this->sefaz->tpAmb();
        $prontoSefaz = $sefaz && ($driver === 'fake' || $a1);

        return [
            'stage' => $stage,
            'nfe_driver' => $driver,
            'tp_amb' => $tpAmb,
            'uf_autorizador' => $uf !== '' ? $uf : null,
            'sefaz_disponivel' => $sefaz,
            'pronto_emitir_sefaz' => $prontoSefaz,
            'a1_apto' => $a1,
            'lab_disponivel' => $lab && $stage === 'local',
            'modo_padrao' => $sefaz ? 'sefaz' : ($lab ? 'lab_oficial' : 'stub'),
            'rotulo_emitir' => $sefaz
                ? ($stage === 'production' ? 'Emitir NF-e (SEFAZ)' : 'Emitir NF-e (SEFAZ homolog)')
                : ($lab ? 'Autorizar NF (lab local)' : 'Gerar prévia NF'),
            'aviso' => $sefaz
                ? ($prontoSefaz
                    ? ($driver === 'fake'
                        ? 'Ensaio NFE_DRIVER=fake: pipeline completo sem SOAP SEFAZ.'
                        : ($tpAmb === 2
                            ? 'Homologação SEFAZ (tpAmb=2) com A1 do cofre — padrão 43. Valide com Consultar SEFAZ (web service). O portal web público pode mostrar “inexistente” mesmo com cStat 100. FAT/títulos não dependem do resultado.'
                            : 'Produção SEFAZ (tpAmb=1) com A1 do cofre — padrão 43. FAT/títulos não dependem do resultado.'))
                    : 'SEFAZ ligada, mas A1 ainda não apto (CNPJ idêntico + vigente).')
                : 'Ambiente local: sem chamada SEFAZ. Use prévia ou autorização lab para treinar o ciclo.',
            'eventos' => [
                'cancelamento' => '110111 · prazo 24h · justificativa ≥15 · estorna SAIDA_VENDA',
                'carta_correcao' => '110110 · texto ≥15 · não mexe estoque/FAT',
            ],
        ];
    }

    /**
     * Cancelamento pós-autorização (ADR_014).
     *
     * @return array{dfs: DocumentoFiscalSaida, evento: array<string, mixed>, movimentos: list<array<string, mixed>>, avisos: list<string>}
     */
    public function cancelar(Faturamento $fat, User $user, string $justificativa): array
    {
        $fat->loadMissing(['dfs', 'venda.itens.produto.modelo', 'cliente']);
        $dfs = $fat->dfs;
        if (! $dfs || $dfs->status !== 'AUTORIZADO') {
            throw ValidationException::withMessages([
                'documento' => ['Não há NF-e autorizada para cancelar.'],
            ]);
        }

        $origem = strtoupper((string) ($dfs->payload_preview['origem'] ?? ''));
        $justificativa = trim($justificativa);

        if ($origem === 'LAB') {
            return $this->cancelarLab($fat, $dfs, $user, $justificativa);
        }

        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => ['Cadastre a empresa antes.']]);
        }
        if (! $this->sefaz->sefazDisponivel()) {
            throw ValidationException::withMessages([
                'modo' => ['Cancelamento SEFAZ exige homolog/prod (ou NFE_DRIVER=fake). Em local use lab.'],
            ]);
        }

        $out = $this->eventos->cancelar($empresa, $dfs, $justificativa);
        $resultado = $out['resultado'];
        $movs = [];
        $avisos = [];

        if (($resultado['status'] ?? '') === 'cancelado' || ($resultado['status_focus'] ?? '') === 'cancelado') {
            $dfs->status = 'CANCELADO';
            $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
                'cancelamento' => $resultado,
                'cancelado_em' => now()->toIso8601String(),
            ]);
            $dfs->save();
            $movs = $this->estoque->estornaSaidaVendaSeHouver(
                (int) $dfs->id,
                $user,
                'Estorno SAIDA_VENDA — NF-e cancelada '.$dfs->codigo,
            );
            $fat->loadMissing('venda');
            $this->liberarVolumesDaFat($fat);
            $avisos[] = 'NF-e cancelada · estoque de venda estornado (se havia SAIDA_VENDA). Estorno comercial do FAT liberado.';
        } else {
            $avisos[] = (string) ($resultado['mensagem'] ?? 'SEFAZ não autorizou o cancelamento.');
        }

        /** @var DocumentoFiscalSaidaEvento $ev */
        $ev = $out['evento'];

        return [
            'dfs' => $dfs->fresh(),
            'evento' => [
                'id' => $ev->id,
                'tipo' => $ev->tipo,
                'tp_evento' => $ev->tp_evento,
                'status' => $ev->status,
                'protocolo' => $ev->protocolo,
                'mensagem' => $ev->mensagem,
            ],
            'movimentos' => $movs,
            'avisos' => $avisos,
        ];
    }

    /**
     * Carta de correção (110110). Não mexe estoque nem FAT.
     *
     * @return array{dfs: DocumentoFiscalSaida, evento: array<string, mixed>, avisos: list<string>}
     */
    public function cartaCorrecao(Faturamento $fat, string $texto, ?int $nSeq = null): array
    {
        $fat->loadMissing(['dfs']);
        $dfs = $fat->dfs;
        if (! $dfs || $dfs->status !== 'AUTORIZADO') {
            throw ValidationException::withMessages([
                'documento' => ['Não há NF-e autorizada para carta de correção.'],
            ]);
        }
        $origem = strtoupper((string) ($dfs->payload_preview['origem'] ?? ''));
        if ($origem === 'LAB') {
            throw ValidationException::withMessages([
                'documento' => ['CC-e SEFAZ não se aplica à autorização lab. Use emissão SEFAZ/fake.'],
            ]);
        }
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => ['Cadastre a empresa antes.']]);
        }
        if (! $this->sefaz->sefazDisponivel()) {
            throw ValidationException::withMessages([
                'modo' => ['CC-e exige homolog/prod (ou NFE_DRIVER=fake).'],
            ]);
        }

        $out = $this->eventos->cartaCorrecao($empresa, $dfs, $texto, $nSeq);
        $ev = $out['evento'];
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'ultima_cce' => [
                'n_seq' => $ev->n_seq_evento,
                'protocolo' => $ev->protocolo,
                'status' => $ev->status,
                'mensagem' => $ev->mensagem,
                'em' => now()->toIso8601String(),
            ],
        ]);
        $dfs->save();

        return [
            'dfs' => $dfs->fresh(),
            'evento' => [
                'id' => $ev->id,
                'tipo' => $ev->tipo,
                'tp_evento' => $ev->tp_evento,
                'n_seq_evento' => $ev->n_seq_evento,
                'status' => $ev->status,
                'protocolo' => $ev->protocolo,
                'mensagem' => $ev->mensagem,
            ],
            'avisos' => [
                $ev->status === DocumentoFiscalSaidaEvento::STATUS_AUTORIZADO
                    ? 'Carta de correção registrada.'
                    : (string) ($ev->mensagem ?: 'CC-e não autorizada.'),
            ],
        ];
    }

    /**
     * @return array{dfs: DocumentoFiscalSaida, evento: array<string, mixed>, movimentos: list<array<string, mixed>>, avisos: list<string>}
     */
    private function cancelarLab(Faturamento $fat, DocumentoFiscalSaida $dfs, User $user, string $justificativa): array
    {
        if (mb_strlen($justificativa) < 15) {
            throw ValidationException::withMessages([
                'justificativa' => ['Informe a justificativa do cancelamento (mínimo 15 caracteres).'],
            ]);
        }

        $evento = DocumentoFiscalSaidaEvento::query()->create([
            'documento_fiscal_saida_id' => $dfs->id,
            'tipo' => DocumentoFiscalSaidaEvento::TIPO_CANCELAMENTO,
            'tp_evento' => DocumentoFiscalSaidaEvento::TP_CANCELAMENTO,
            'n_seq_evento' => 1,
            'status' => DocumentoFiscalSaidaEvento::STATUS_AUTORIZADO,
            'protocolo' => 'LABCAN'.str_pad((string) $dfs->id, 6, '0', STR_PAD_LEFT),
            'mensagem' => 'Cancelamento lab local (não SEFAZ)',
            'justificativa' => $justificativa,
            'autorizado_em' => now(),
            'criado_por' => $user->id,
            'response_json' => ['origem' => 'LAB', 'fake_sefaz' => false],
        ]);

        $dfs->status = 'CANCELADO';
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'cancelamento' => [
                'status' => 'cancelado',
                'origem' => 'LAB',
                'protocolo' => $evento->protocolo,
                'mensagem' => $evento->mensagem,
            ],
            'cancelado_em' => now()->toIso8601String(),
        ]);
        $dfs->save();

        $movs = $this->estoque->estornaSaidaVendaSeHouver(
            (int) $dfs->id,
            $user,
            'Estorno SAIDA_VENDA — NF-e lab cancelada '.$dfs->codigo,
        );
        $fat->loadMissing('venda');
        $this->liberarVolumesDaFat($fat);

        return [
            'dfs' => $dfs->fresh(),
            'evento' => [
                'id' => $evento->id,
                'tipo' => $evento->tipo,
                'tp_evento' => $evento->tp_evento,
                'status' => $evento->status,
                'protocolo' => $evento->protocolo,
                'mensagem' => $evento->mensagem,
            ],
            'movimentos' => $movs,
            'avisos' => ['Cancelamento lab — estoque estornado. Não é evento SEFAZ.'],
        ];
    }

    private function resolverModo(string $modo): string
    {
        $modo = strtolower(trim($modo));
        if ($modo === '' || $modo === 'auto') {
            $cap = $this->capacidades();

            return (string) $cap['modo_padrao'];
        }
        if (! in_array($modo, ['stub', 'lab_oficial', 'sefaz'], true)) {
            throw ValidationException::withMessages([
                'modo' => 'Use auto, stub, lab_oficial ou sefaz.',
            ]);
        }
        if ($modo === 'lab_oficial' && ! (bool) config('literp.permitir_autorizacao_lab', false)) {
            throw ValidationException::withMessages(['modo' => 'Autorização lab desabilitada neste ambiente.']);
        }
        if ($modo === 'sefaz' && ! $this->sefaz->sefazDisponivel()) {
            throw ValidationException::withMessages([
                'modo' => 'SEFAZ só em homolog/prod (ou NFE_DRIVER=fake). Em local use prévia/lab.',
            ]);
        }

        return $modo;
    }

    /**
     * @return array{dfs: DocumentoFiscalSaida, movimentos: list<array<string, mixed>>, idempotente: bool, avisos: list<string>, modo: string}
     */
    private function emitirStub(DocumentoFiscalSaida $dfs, string $modo): array
    {
        $dfs->status = 'STUB';
        $dfs->ambiente = 'local-stub';
        $dfs->numero = null;
        $dfs->serie = null;
        $dfs->chave_acesso = null;
        $dfs->autorizado_em = null;
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'origem' => 'STUB',
            'stub_em' => now()->toIso8601String(),
            'nota' => 'Prévia local — não é documento fiscal; não move estoque.',
        ]);
        $dfs->save();

        return [
            'dfs' => $dfs->fresh(),
            'movimentos' => [],
            'idempotente' => false,
            'avisos' => ['Prévia gerada — estoque intacto. Não é NF-e oficial.'],
            'modo' => $modo,
        ];
    }

    /**
     * @return array{dfs: DocumentoFiscalSaida, movimentos: list<array<string, mixed>>, idempotente: bool, avisos: list<string>, modo: string}
     */
    private function emitirLab(Faturamento $fat, DocumentoFiscalSaida $dfs, User $user, string $modo): array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre a empresa antes.']);
        }
        $dest = $fat->cliente;
        if (! $dest) {
            throw ValidationException::withMessages(['cliente' => 'FAT sem cliente.']);
        }

        $serie = 1;
        $numero = (int) DocumentoFiscalSaida::query()->where('status', 'AUTORIZADO')->count() + 1;
        $built = $this->xmlBuilder->montar($empresa, $dest, $fat, [
            'serie' => $serie,
            'numero' => $numero,
        ], 2);
        $chave = $built['chave'];
        $prot = 'LAB'.str_pad((string) $numero, 9, '0', STR_PAD_LEFT);
        $nfeProc = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .preg_replace('/<\?xml[^?]*\?>\s*/', '', $built['xml'])
            .'<protNFe versao="4.00"><infProt>'
            .'<tpAmb>2</tpAmb><verAplic>LITERP-LAB</verAplic>'
            .'<chNFe>'.$chave.'</chNFe><dhRecbto>'.now()->toIso8601String().'</dhRecbto>'
            .'<nProt>'.$prot.'</nProt><digVal>lab</digVal><cStat>100</cStat>'
            .'<xMotivo>Autorizado lab local (não SEFAZ)</xMotivo>'
            .'</infProt></protNFe></nfeProc>';

        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->serie = $serie;
        $dfs->numero = $numero;
        $dfs->chave_acesso = $chave;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'origem' => 'LAB',
            'lab_autorizado_em' => now()->toIso8601String(),
            'nota' => 'AUTORIZADO lab (não SEFAZ). Gera MOV SAIDA_VENDA + XML/DANFE.',
            'chave_acesso' => $chave,
            'protocolo' => $prot,
            'danfe' => $this->montarDanfeDto($empresa, $dest, $fat, $dfs, $prot, 'LAB'),
        ]);
        $dfs->save();
        $this->persistirXmlSaida($dfs, $nfeProc);

        return [
            'dfs' => $dfs->fresh(),
            'movimentos' => $this->baixarEstoque($fat, $dfs, $user),
            'idempotente' => false,
            'avisos' => ['Autorizada em lab local — estoque baixado. XML e DANFE disponíveis. Não é SEFAZ.'],
            'modo' => $modo,
        ];
    }

    /**
     * @return array{dfs: DocumentoFiscalSaida, movimentos: list<array<string, mixed>>, idempotente: bool, avisos: list<string>, modo: string}
     */
    private function emitirSefaz(Faturamento $fat, DocumentoFiscalSaida $dfs, User $user, string $modo): array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre a empresa antes de emitir.']);
        }
        $dest = $fat->cliente;
        if (! $dest) {
            throw ValidationException::withMessages(['cliente' => 'FAT sem cliente.']);
        }

        try {
            $out = $this->sefaz->emitir($empresa, $fat, $dfs, $dest);
        } catch (\Throwable $e) {
            $dfs->status = 'ERRO';
            $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
                'origem' => 'SEFAZ',
                'erro' => $e->getMessage(),
                'erro_em' => now()->toIso8601String(),
            ]);
            $dfs->save();

            // Marca para o caller lançar 422 depois do commit (evita rollback do ERRO).
            return [
                'dfs' => $dfs->fresh(),
                'movimentos' => [],
                'idempotente' => false,
                'avisos' => [],
                'modo' => $modo,
                '_falha_sefaz' => $e->getMessage(),
            ];
        }

        /** @var NfeSefazResultado $resultado */
        $resultado = $out['resultado'];
        $dfs = $dfs->fresh();

        if ($resultado->status === NfeSefazResultado::STATUS_AUTORIZADO) {
            $chave = (string) ($resultado->chave ?: $out['chave']);
            $dfs->status = 'AUTORIZADO';
            $dfs->chave_acesso = $chave;
            $dfs->serie = (int) ($resultado->serie ?: $out['serie']);
            $dfs->numero = (int) ($resultado->numero ?: $out['numero']);
            $dfs->autorizado_em = now();
            $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
                'origem' => 'SEFAZ',
                'cStat' => $resultado->cStat,
                'protocolo' => $resultado->protocolo,
                'mensagem' => $resultado->mensagem,
                'autorizado_em' => now()->toIso8601String(),
                'danfe' => $this->montarDanfeDto(
                    $empresa,
                    $dest,
                    $fat,
                    $dfs,
                    $resultado->protocolo,
                    'SEFAZ',
                ),
            ]);
            $dfs->save();

            $xml = (string) ($out['xml'] ?? $resultado->xmlNfe ?? '');
            // Completa protNFe com a consulta oficial (MG frequentemente só traz Id=ID{nProt} na consulta).
            $xml = $this->enriquecerNfeProcComConsulta($empresa, $chave, $xml) ?: $xml;
            if ($xml !== '') {
                $this->persistirXmlSaida($dfs, $xml);
            }

            $avisos = [
                'NF-e autorizada pela SEFAZ · cStat '.($resultado->cStat ?: '100').' · protocolo '.($resultado->protocolo ?? '—').' · XML/DANFE prontos',
            ];
            if ($this->sefaz->tpAmb() === 2) {
                $avisos[] = 'Homolog: valide com Consultar SEFAZ. O portal web público pode mostrar “inexistente” mesmo autorizada.';
            }

            return [
                'dfs' => $dfs->fresh(),
                'movimentos' => $this->baixarEstoque($fat, $dfs, $user),
                'idempotente' => false,
                'avisos' => $avisos,
                'modo' => $modo,
            ];
        }

        if ($resultado->status === NfeSefazResultado::STATUS_PROCESSANDO) {
            $dfs->status = 'PROCESSANDO';
            $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
                'origem' => 'SEFAZ',
                'cStat' => $resultado->cStat,
                'recibo' => $resultado->recibo,
                'mensagem' => $resultado->mensagem,
            ]);
            $dfs->save();

            return [
                'dfs' => $dfs->fresh(),
                'movimentos' => [],
                'idempotente' => false,
                'avisos' => ['SEFAZ em processamento (recibo). Consulte depois — estoque ainda não baixou.'],
                'modo' => $modo,
            ];
        }

        $msg = 'SEFAZ rejeitou: '.($resultado->mensagem ?: $resultado->cStat ?: 'sem motivo');
        $dfs->status = 'REJEITADO';
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'origem' => 'SEFAZ',
            'cStat' => $resultado->cStat,
            'mensagem' => $resultado->mensagem,
            'rejeitado_em' => now()->toIso8601String(),
        ]);
        $dfs->save();

        return [
            'dfs' => $dfs->fresh(),
            'movimentos' => [],
            'idempotente' => false,
            'avisos' => [$msg],
            'modo' => $modo,
            '_falha_sefaz' => $msg,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function baixarEstoque(Faturamento $fat, DocumentoFiscalSaida $dfs, User $user): array
    {
        $fat->loadMissing('venda.itens');
        $movs = [];
        foreach ($fat->venda->itens as $item) {
            /** @var VendaItem $item */
            $produto = Produto::query()->findOrFail($item->produto_id);
            $res = $this->estoque->saidaVenda(
                $produto,
                (string) $item->qtde,
                (int) $dfs->id,
                (int) $item->n_item,
                $user,
                'SAIDA_VENDA '.$dfs->codigo,
            );
            $movs[] = [
                'codigo' => $res['movimento']->codigo,
                'produto_id' => $produto->id,
                'produto_codigo' => $produto->codigo,
                'qtde' => (string) $res['movimento']->qtde,
                'saldo' => (string) $res['saldo']->qtde,
            ];
        }

        if ($fat->venda) {
            $this->volumes->baixarPorIds($this->vendas->volumeIdsDaVenda($fat->venda));
        }

        return $movs;
    }

    private function liberarVolumesDaFat(Faturamento $fat): void
    {
        $fat->loadMissing('venda');
        if ($fat->venda) {
            $this->volumes->liberarPorIds($this->vendas->volumeIdsDaVenda($fat->venda));
        }
    }

    private function persistirXmlSaida(DocumentoFiscalSaida $dfs, string $xml): void
    {
        if (trim($xml) === '') {
            return;
        }
        $path = 'saidas/'.$dfs->codigo.'.xml';
        Storage::disk('local')->put($path, $xml);
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'xml_path' => $path,
            'xml_bytes' => strlen($xml),
            'tem_xml' => true,
        ]);
        $dfs->save();
    }

    /**
     * DANFE sempre reconstruído na exibição (padrão 43) — layout completo mesmo se o
     * payload antigo era enxuto.
     *
     * @return array<string, mixed>
     */
    public function danfeParaExibicao(Faturamento $fat): array
    {
        // Force-load: obter() pode ter vindo com venda parcial (sem n_caixas) —
        // loadMissing não recarrega relação já hidratada (eco do padrão 43).
        $fat->unsetRelation('venda');
        $fat->load([
            'dfs',
            'cliente',
            'titulos',
            'venda.itens.produto.modelo',
            'venda.itens.volumesVinculo.volume.modelo',
        ]);
        $dfs = $fat->dfs;
        if (! $dfs || ! in_array($dfs->status, ['AUTORIZADO', 'CANCELADO'], true)) {
            throw ValidationException::withMessages(['dfs' => 'DANFE disponível após autorização.']);
        }
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Empresa não cadastrada.']);
        }
        $dest = $fat->cliente;
        if (! $dest) {
            throw ValidationException::withMessages(['cliente' => 'FAT sem cliente.']);
        }
        $origem = (string) ($dfs->payload_preview['origem'] ?? 'SEFAZ');
        $protocolo = $dfs->payload_preview['protocolo']
            ?? ($dfs->payload_preview['danfe']['protocolo'] ?? null);

        $dto = $this->montarDanfeDto($empresa, $dest, $fat, $dfs, is_string($protocolo) ? $protocolo : null, $origem);
        $dto['itens'] = $this->preservarUnidadesEmitidas($dfs, $dto['itens'] ?? []);
        $dto = $this->preservarImpostosEmitidos($dfs, $dto);
        if ($dfs->status === 'CANCELADO') {
            $dto['cancelada'] = true;
            $dto['selo'] = 'NF-e CANCELADA';
            $dto['aviso_cancelamento'] = 'Evento de cancelamento registrado. Consulte autenticidade no portal nacional da NF-e.';
        }

        return $dto;
    }

    /**
     * DTO DANFE alinhado ao MOC / layout do 43 (canhoto, impostos, dups, transporte).
     *
     * @return array<string, mixed>
     */
    private function montarDanfeDto(
        Empresa $empresa,
        $dest,
        Faturamento $fat,
        DocumentoFiscalSaida $dfs,
        ?string $protocolo,
        string $origem,
    ): array {
        // Reload completo: frete/tipo_entrega (ADR-017) e volumes para DANFE.
        $fat->unsetRelation('venda');
        $fat->load([
            'venda.itens.produto.modelo',
            'venda.itens.volumesVinculo.volume.modelo',
            'titulos',
        ]);
        $ufEmp = strtoupper(trim((string) $empresa->uf));
        $ufDest = strtoupper(trim((string) ($dest->uf ?? '')));
        $crt = (int) ($empresa->crt ?: 1);

        $itens = [];
        $composicoes = [];
        $totBc = '0.00';
        $totIcms = '0.00';
        $totIpi = '0.00';
        $totProd = '0.00';
        $n = 0;
        foreach ($fat->venda?->itens ?? [] as $item) {
            /** @var VendaItem $item */
            $n++;
            $prod = $item->produto instanceof Produto
                ? $item->produto
                : Produto::query()->find($item->produto_id);
            $fiscal = ProdutoFiscalResolver::resolverSaida($prod, $crt, $ufEmp, $ufDest);
            $vProd = number_format((float) $item->total, 2, '.', '');
            $modoIbscbs = NfeSimplesIbsCbs::modoSaida($crt);
            $imposto = $prod
                ? NfeImpostoSaida::montar($fiscal, $prod, $vProd, $modoIbscbs === 'regular', now(), $modoIbscbs)
                : null;
            $vUn = NfeImpostoSaida::valorUnitario(
                (string) $item->qtde,
                (string) $item->total,
                (string) $item->preco_unitario,
            );
            $totProd = number_format((float) bcadd($totProd, $vProd, 8), 2, '.', '');
            if ($imposto) {
                $totBc = number_format((float) bcadd($totBc, $imposto['v_bc_icms'], 8), 2, '.', '');
                $totIcms = number_format((float) bcadd($totIcms, $imposto['v_icms'], 8), 2, '.', '');
                $totIpi = number_format((float) bcadd($totIpi, $imposto['v_ipi'] ?? '0.00', 8), 2, '.', '');
            }
            $vols = $item->volumesVinculo
                ->map(fn ($l) => $l->volume)
                ->filter()
                ->all();
            $composicao = $vols !== [] ? $this->volumes->textoComposicao($vols) : null;
            $modeloNome = ModeloRotulo::nomeDaLinha($prod, $vols);
            $infAd = ModeloRotulo::infAdProd($modeloNome, $composicao);
            if ($composicao) {
                $composicoes[] = count($fat->venda?->itens ?? []) > 1
                    ? 'Item '.$n.': '.$composicao
                    : $composicao;
            }
            $itens[] = [
                'numero' => $n,
                'codigo' => $prod?->codigo,
                'descricao' => $prod?->descricao,
                'modelo_nome' => $modeloNome,
                'ncm' => $fiscal['ncm'] !== '' ? $fiscal['ncm'] : $prod?->ncm,
                'cest' => $fiscal['cest'],
                'cfop' => $fiscal['cfop'],
                'origem' => $fiscal['origem'],
                'csosn' => $fiscal['csosn'],
                'cst' => $fiscal['cst_icms'],
                'unidade' => UnidadeEtiqueta::daNfe($prod),
                'quantidade' => (string) $item->qtde,
                'valor_unitario' => $vUn,
                'valor' => $vProd,
                'bc_icms' => $imposto['v_bc_icms'] ?? '0.00',
                'v_icms' => $imposto['v_icms'] ?? '0.00',
                'p_icms' => $imposto['p_icms'] ?? '0.00',
                'v_ipi' => $imposto['v_ipi'] ?? '0.00',
                'p_ipi' => $imposto['p_ipi'] ?? '0.00',
                'cst_pis' => $fiscal['cst_pis'],
                'cst_cofins' => $fiscal['cst_cofins'],
                'composicao_texto' => $composicao,
                'inf_ad_prod' => $infAd !== '' ? $infAd : null,
            ];
        }

        $dups = [];
        foreach ($fat->titulos ?? [] as $t) {
            $dups[] = [
                'numero' => $t->codigo.'-'.$t->parcela,
                'vencimento' => $t->vencimento?->toDateString(),
                'valor' => (string) $t->valor,
            ];
        }

        $autorizado = $dfs->autorizado_em ?? now();
        $homolog = str_contains(strtolower((string) $dfs->ambiente), 'homolog')
            || str_contains(strtolower((string) $dfs->ambiente), 'lab')
            || $origem === 'LAB';

        $emitNome = $this->nomeEmitenteDanfe($empresa);
        $foneFmt = $this->fmtFone((string) ($empresa->telefone ?? ''));
        // Três linhas MOC (padrão 43): logradouro · bairro/CEP · município/UF [Fone]
        $emitEnderecoLinha = trim(implode("\n", array_filter([
            trim(implode(', ', array_filter([(string) $empresa->logradouro, (string) $empresa->numero]))),
            trim(implode(' — ', array_filter([
                (string) $empresa->bairro,
                $empresa->cep ? $this->fmtCep((string) $empresa->cep) : '',
            ]))),
            trim(implode(' ', array_filter([
                $empresa->municipio && $empresa->uf
                    ? $empresa->municipio.' — '.$empresa->uf
                    : (string) $empresa->municipio,
                $foneFmt !== '' ? 'Fone '.$foneFmt : '',
            ]))),
        ])));

        $destLog = trim((string) ($dest->logradouro ?? ''));
        $destNum = trim((string) ($dest->numero ?? ''));
        $destEndereco = trim(implode(', ', array_filter([
            $destLog !== '' ? $destLog : null,
            $destNum !== '' ? $destNum : null,
        ], static fn ($v) => $v !== null && $v !== '')));
        if ($destEndereco === '' && $destLog !== '') {
            $destEndereco = $destLog;
        }

        $venda = $fat->venda;
        $vFrete = ($venda && $venda->temFreteTerceiros())
            ? number_format((float) $venda->frete_valor, 2, '.', '')
            : '0.00';
        $ajuste = $venda?->ajusteValor() ?? '0.00';
        $totalProdutos = $totProd !== '0.00'
            ? $totProd
            : bcsub(bcsub((string) $fat->total, $vFrete, 2), $ajuste, 2);
        if (bccomp($totalProdutos, '0', 2) < 0) {
            $totalProdutos = (string) $fat->total;
        }
        $vDesc = bccomp($ajuste, '0', 2) < 0 ? substr($ajuste, 1) : '0.00';
        $vOutro = bccomp($ajuste, '0', 2) > 0 ? $ajuste : '0.00';
        $total = bcadd(bcsub(bcadd(bcadd($totalProdutos, $vFrete, 2), $vOutro, 2), $vDesc, 2), $totIpi, 2);
        $modFrete = bccomp($vFrete, '0', 2) > 0 ? '0' : '9';
        $modFreteLabel = $modFrete === '0'
            ? 'CIF (remetente)'
            : 'Sem frete';
        $transpResolved = $modFrete === '0'
            ? \App\Services\Frete\FreteTransportadoras::resolveParaNfe($venda)
            : ['cnpj' => null, 'xnome' => ''];
        $transpNome = $transpResolved['xnome'] !== '' ? $transpResolved['xnome'] : null;
        $transpDoc = $transpNome ? $transpResolved['cnpj'] : null;
        $volTransp = $this->volumesTransporte->paraVenda($empresa, $venda);
        $volumesDanfe = $volTransp ? [$volTransp] : [];
        $nCaixas = $volTransp ? (int) $volTransp['quantidade'] : 0;
        $especie = $volTransp['especie'] ?? null;

        $infParts = array_filter([
            $venda?->codigo ? 'Pedido '.$venda->codigo : null,
            'Fatura '.$fat->codigo,
            $dfs->codigo,
            $nCaixas > 0 ? $nCaixas.' '.strtoupper((string) $especie).'(S)' : null,
            ...$composicoes,
            $venda?->enderecoEntrega() !== null
                ? 'Entrega: '.\App\Services\Parceiros\EnderecoEntregaService::resumo($venda->enderecoEntrega())
                : null,
        ]);
        $inf = trim(implode(' · ', $infParts));

        return [
            'origem' => $origem,
            'ambiente' => $dfs->ambiente,
            'oficial' => $origem === 'SEFAZ' && ! $homolog,
            'simulada' => $origem === 'LAB' || $origem === 'FAKE',
            'homolog' => $homolog,
            'tp_nf' => 1,
            'numero' => $dfs->numero,
            'serie' => $dfs->serie,
            'chave' => $dfs->chave_acesso,
            'protocolo' => $protocolo,
            'data_emissao' => $autorizado->toIso8601String(),
            'data_saida' => $autorizado->toIso8601String(),
            'hora_saida' => $autorizado->format('H:i:s'),
            'autorizado_em' => $autorizado->toIso8601String(),
            'natureza' => 'Venda de mercadoria adquirida de terceiros',
            'faturamento' => $fat->codigo,
            'venda' => $venda?->codigo,
            'emitente' => [
                'nome' => $emitNome,
                'fantasia' => $empresa->nome_fantasia,
                'cnpj' => $empresa->cnpj,
                'ie' => $empresa->ie ?: 'ISENTO',
                'telefone' => $foneFmt !== '' ? $foneFmt : $empresa->telefone,
                'logradouro' => $empresa->logradouro,
                'numero' => $empresa->numero,
                'bairro' => $empresa->bairro,
                'cep' => $empresa->cep,
                'municipio' => $empresa->municipio,
                'uf' => $empresa->uf,
                'endereco' => $emitEnderecoLinha,
            ],
            'destinatario' => [
                'nome' => $dest->nome ?? null,
                'documento' => $dest->documento ?? null,
                'ie' => $dest->ie ?: null,
                'telefone' => (($foneDest = $this->fmtFone((string) ($dest->telefone ?? ''))) !== ''
                    ? $foneDest
                    : ($dest->telefone ?: null)),
                'logradouro' => $dest->logradouro ?: null,
                'numero' => $dest->numero ?: null,
                'bairro' => $dest->bairro ?: null,
                'cep' => $dest->cep ?: null,
                'municipio' => $dest->municipio ?: null,
                'uf' => $dest->uf ?: null,
                'endereco' => $destEndereco !== '' ? $destEndereco : null,
            ],
            'duplicatas' => $dups,
            'impostos' => [
                'v_bc_icms' => $totBc,
                'v_icms' => $totIcms,
                'v_bc_st' => '0.00',
                'v_st' => '0.00',
                'v_frete' => $vFrete,
                'v_seguro' => '0.00',
                'v_desc' => $vDesc,
                'v_outro' => $vOutro,
                'v_ipi' => $totIpi,
                'v_prod' => $totalProdutos,
                'v_nf' => $total,
            ],
            'transporte' => [
                'nome' => $transpNome ?: null,
                'documento' => $transpDoc,
                'mod_frete' => $modFrete,
                'mod_frete_label' => $modFreteLabel,
                'endereco' => null,
                'municipio' => null,
                'uf' => null,
                'ie' => null,
            ],
            'volumes' => $volumesDanfe,
            'totais' => [
                'produtos' => $totalProdutos,
                'frete' => $vFrete,
                'nf' => $total,
            ],
            'itens' => $itens,
            'informacoes_adicionais' => $inf,
            'selo' => $homolog
                ? ($origem === 'LAB'
                    ? 'LAB LOCAL — SEM VALOR FISCAL'
                    : 'AMBIENTE DE HOMOLOGAÇÃO — SEM VALOR FISCAL')
                : ($origem === 'SEFAZ' ? null : 'PRÉVIA — SEM VALOR FISCAL'),
        ];
    }

    /**
     * Nome do emitente no DANFE: remove prefixo CNPJ/raiz colado na razão social
     * (comum em cadastro MEI/lab via consulta CNPJ), sem alterar o cadastro.
     */
    private function nomeEmitenteDanfe(Empresa $empresa): string
    {
        $nome = trim((string) $empresa->razao_social);
        $fantasia = trim((string) ($empresa->nome_fantasia ?? ''));
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';

        if ($nome !== '' && $cnpj !== '' && preg_match('/^([\d.\-\/\s]+)(.+)$/u', $nome, $m)) {
            $prefix = preg_replace('/\D/', '', $m[1]) ?: '';
            $resto = trim($m[2]);
            if ($resto !== '' && $prefix !== '' && (
                str_starts_with($cnpj, $prefix)
                || (strlen($prefix) >= 8 && str_starts_with($cnpj, substr($prefix, 0, 8)))
            )) {
                $nome = $resto;
            }
        }

        if ($nome === '') {
            $nome = $fantasia !== '' ? $fantasia : 'EMITENTE';
        }

        return $nome;
    }

    private function fmtCep(string $cep): string
    {
        $d = preg_replace('/\D/', '', $cep) ?: '';
        if (strlen($d) !== 8) {
            return $cep;
        }

        return substr($d, 0, 5).'-'.substr($d, 5);
    }

    private function fmtFone(string $fone): string
    {
        $d = preg_replace('/\D/', '', $fone) ?: '';
        if (strlen($d) === 10) {
            return sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 4), substr($d, 6));
        }
        if (strlen($d) === 11) {
            return sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 5), substr($d, 7));
        }

        return trim($fone);
    }

    /**
     * DANFE de nota emitida mostra a unidade que foi autorizada (XML; senão o snapshot da emissão).
     *
     * @param  list<array<string, mixed>>  $itens
     * @return list<array<string, mixed>>
     */
    private function preservarUnidadesEmitidas(DocumentoFiscalSaida $dfs, array $itens): array
    {
        $emitidas = $this->unidadesDoXml($dfs);
        if ($emitidas === []) {
            $snapshot = $dfs->payload_preview['danfe']['itens'] ?? [];
            foreach (is_array($snapshot) ? $snapshot : [] as $row) {
                $n = (int) ($row['numero'] ?? 0);
                $u = trim((string) ($row['unidade'] ?? ''));
                if ($n > 0 && $u !== '') {
                    $emitidas[$n] = ['codigo' => (string) ($row['codigo'] ?? ''), 'unidade' => $u];
                }
            }
        }

        foreach ($itens as $i => $item) {
            $emitida = $emitidas[(int) ($item['numero'] ?? 0)] ?? null;
            if ($emitida === null) {
                continue;
            }
            if ($emitida['codigo'] !== '' && $emitida['codigo'] !== (string) ($item['codigo'] ?? '')) {
                continue;
            }
            $itens[$i]['unidade'] = $emitida['unidade'];
        }

        return $itens;
    }

    /**
     * DANFE autorizado ecoa base, valor e alíquota do XML gravado.
     *
     * @param  array<string, mixed>  $dto
     * @return array<string, mixed>
     */
    private function preservarImpostosEmitidos(DocumentoFiscalSaida $dfs, array $dto): array
    {
        $path = $this->xmlPath($dfs);
        $disk = Storage::disk('local');
        if ($path === null || ! $disk->exists($path)) {
            return $dto;
        }

        $lido = NfeXmlItemImposto::doXml((string) $disk->get($path));
        $itens = is_array($dto['itens'] ?? null) ? $dto['itens'] : [];
        foreach ($itens as $i => $item) {
            $n = (int) ($item['numero'] ?? 0);
            $emitido = $lido['itens'][$n] ?? null;
            if ($emitido === null) {
                continue;
            }
            if ($emitido['codigo'] !== '' && $emitido['codigo'] !== (string) ($item['codigo'] ?? '')) {
                continue;
            }
            $itens[$i]['bc_icms'] = $emitido['bc_icms'];
            $itens[$i]['v_icms'] = $emitido['v_icms'];
            $itens[$i]['p_icms'] = $emitido['p_icms'];
            $itens[$i]['v_ipi'] = $emitido['v_ipi'];
            $itens[$i]['p_ipi'] = $emitido['p_ipi'];
        }
        $dto['itens'] = $itens;

        if (is_array($lido['totais'])) {
            $impostos = is_array($dto['impostos'] ?? null) ? $dto['impostos'] : [];
            $impostos['v_bc_icms'] = $lido['totais']['v_bc_icms'];
            $impostos['v_icms'] = $lido['totais']['v_icms'];
            $impostos['v_ipi'] = $lido['totais']['v_ipi'];
            $dto['impostos'] = $impostos;
        }

        return $dto;
    }

    /**
     * @return array<int, array{codigo: string, unidade: string}>
     */
    private function unidadesDoXml(DocumentoFiscalSaida $dfs): array
    {
        $path = $this->xmlPath($dfs);
        $disk = Storage::disk('local');
        if ($path === null || ! $disk->exists($path)) {
            return [];
        }

        $dom = new \DOMDocument;
        $anterior = libxml_use_internal_errors(true);
        $ok = $dom->loadXML((string) $disk->get($path), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);
        if (! $ok) {
            return [];
        }

        $out = [];
        foreach ($dom->getElementsByTagName('det') as $det) {
            $n = (int) $det->getAttribute('nItem');
            $u = trim((string) $det->getElementsByTagName('uCom')->item(0)?->textContent);
            if ($n > 0 && $u !== '') {
                $out[$n] = [
                    'codigo' => trim((string) $det->getElementsByTagName('cProd')->item(0)?->textContent),
                    'unidade' => $u,
                ];
            }
        }

        return $out;
    }

    public function xmlPath(DocumentoFiscalSaida $dfs): ?string
    {
        $path = $dfs->payload_preview['xml_path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Consulta situação da NF-e na SEFAZ pela chave (web service oficial).
     *
     * @return array{
     *   c_stat: ?string,
     *   status: string,
     *   mensagem: string,
     *   protocolo: ?string,
     *   chave: string,
     *   tp_amb: int,
     *   autorizado: bool,
     *   aviso_portal: ?string,
     *   xml_atualizado?: bool
     * }
     */
    public function consultarSituacaoSefaz(Faturamento $fat): array
    {
        $fat->loadMissing(['dfs']);
        $dfs = $fat->dfs;
        if (! $dfs || ! $dfs->chave_acesso) {
            throw ValidationException::withMessages(['dfs' => 'FAT sem chave de acesso para consultar.']);
        }
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre a empresa antes.']);
        }

        $chave = (string) $dfs->chave_acesso;
        $res = $this->sefaz->consultarChave($empresa, $chave);
        $xmlAtualizado = false;

        if ($res->status === NfeSefazResultado::STATUS_AUTORIZADO && is_string($res->xmlRetorno)) {
            $path = $this->xmlPath($dfs);
            $atual = ($path && \Illuminate\Support\Facades\Storage::disk('local')->exists($path))
                ? (string) \Illuminate\Support\Facades\Storage::disk('local')->get($path)
                : '';
            $enriquecido = $this->montarNfeProcComProtOficial($atual, $res->xmlRetorno);
            if ($enriquecido !== null && $enriquecido !== $atual) {
                $this->persistirXmlSaida($dfs, $enriquecido);
                $xmlAtualizado = true;
            }
        }

        return [
            'c_stat' => $res->cStat,
            'status' => $res->status,
            'mensagem' => (string) ($res->mensagem ?: ''),
            'protocolo' => $res->protocolo,
            'chave' => (string) ($res->chave ?: $chave),
            'tp_amb' => $this->sefaz->tpAmb(),
            'autorizado' => $res->status === NfeSefazResultado::STATUS_AUTORIZADO,
            'xml_atualizado' => $xmlAtualizado,
            'aviso_portal' => $this->sefaz->tpAmb() === 2
                ? 'Em homologação o portal web público pode mostrar “inexistente” mesmo com cStat 100 no web service oficial. A emissão está ok se cStat=100 aqui.'
                : null,
        ];
    }

    /**
     * Após autorização síncrona, busca o protNFe canônico na consulta (com Id=ID{nProt}).
     */
    private function enriquecerNfeProcComConsulta(Empresa $empresa, string $chave, string $xmlAtual): ?string
    {
        if ($chave === '' || $xmlAtual === '') {
            return null;
        }
        try {
            $consulta = $this->sefaz->consultarChave($empresa, $chave);
        } catch (\Throwable) {
            return null;
        }
        if ($consulta->status !== NfeSefazResultado::STATUS_AUTORIZADO || ! is_string($consulta->xmlRetorno)) {
            return null;
        }

        return $this->montarNfeProcComProtOficial($xmlAtual, $consulta->xmlRetorno);
    }

    /**
     * Monta nfeProc = NFe assinada + protNFe oficial da consulta/autorização.
     */
    private function montarNfeProcComProtOficial(string $xmlAtual, string $xmlConsultaOuAuth): ?string
    {
        $nfe = null;
        if (preg_match('/<(?:\w+:)?NFe\b[^>]*>.*?<\/(?:\w+:)?NFe>/s', $xmlAtual, $m)) {
            $nfe = $m[0];
        }
        if ($nfe === null) {
            return null;
        }
        if (! preg_match('/<(?:\w+:)?protNFe\b[^>]*>.*?<\/(?:\w+:)?protNFe>/s', $xmlConsultaOuAuth, $p)) {
            return null;
        }
        $prot = $p[0];
        // Normaliza prefixo de namespace se a consulta trouxer ns.
        $prot = preg_replace('/<\/(?:\w+:)?protNFe>/', '</protNFe>', $prot) ?? $prot;
        $prot = preg_replace('/<(?:\w+:)?protNFe\b/', '<protNFe', $prot) ?? $prot;
        $prot = preg_replace('/<(?:\w+:)?infProt\b/', '<infProt', $prot) ?? $prot;
        $prot = preg_replace('/<\/(?:\w+:)?infProt>/', '</infProt>', $prot) ?? $prot;

        $nfe = preg_replace('/<\?xml[^?]*\?>\s*/', '', $nfe) ?? $nfe;

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .$nfe.$prot
            .'</nfeProc>';
    }
}
