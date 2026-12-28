<?php

namespace App\Services\Cadastros;

use App\Models\Parceiro;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Exclusão de PAR sem vínculo — ADR_PARCEIRO_CICLO_VIDA.
 *
 * Soft-delete com gate. Várias FKs para `parceiros` são nullOnDelete: um delete
 * físico apagaria a referência em silêncio, por isso ele nunca é usado aqui.
 */
class ParceiroExclusaoService
{
    /**
     * Toda FK para `parceiros` que impede a exclusão.
     * FK nova precisa entrar aqui ou em SATELITES (coberto por teste).
     *
     * @var list<array{table: string, column: string, label: string}>
     */
    public const VINCULOS = [
        ['table' => 'orcamentos', 'column' => 'parceiro_id', 'label' => 'orçamento(s)'],
        ['table' => 'pre_orcamentos', 'column' => 'parceiro_id', 'label' => 'pré-orçamento(s)'],
        ['table' => 'orcamentos', 'column' => 'vendedor_parceiro_id', 'label' => 'orçamento(s) como vendedor'],
        ['table' => 'pedidos', 'column' => 'parceiro_id', 'label' => 'pedido(s)'],
        ['table' => 'pedidos', 'column' => 'vendedor_parceiro_id', 'label' => 'pedido(s) como vendedor'],
        ['table' => 'comissoes', 'column' => 'vendedor_parceiro_id', 'label' => 'comissão(ões)'],
        ['table' => 'parceiros', 'column' => 'vendedor_parceiro_id', 'label' => 'parceiro(s) que o têm como vendedor'],
        ['table' => 'faturamentos', 'column' => 'parceiro_id', 'label' => 'faturamento(s)'],
        ['table' => 'faturamentos', 'column' => 'transportador_id', 'label' => 'faturamento(s) como transportadora'],
        ['table' => 'documento_fiscal_saidas', 'column' => 'parceiro_id', 'label' => 'documento(s) fiscal(is) de saída'],
        ['table' => 'entregas', 'column' => 'parceiro_id', 'label' => 'entrega(s)'],
        ['table' => 'entregas', 'column' => 'transportadora_id', 'label' => 'entrega(s) como transportadora'],
        ['table' => 'titulos', 'column' => 'parceiro_id', 'label' => 'título(s) financeiro(s)'],
        ['table' => 'cotacao_propostas', 'column' => 'fornecedor_id', 'label' => 'proposta(s) de cotação'],
        ['table' => 'ordens_compra', 'column' => 'fornecedor_id', 'label' => 'ordem(ns) de compra'],
        ['table' => 'ordens_compra', 'column' => 'transportador_id', 'label' => 'ordem(ns) de compra como transportadora'],
        ['table' => 'nfe_entradas', 'column' => 'fornecedor_id', 'label' => 'NF-e de entrada'],
        ['table' => 'nfse_tomadas', 'column' => 'parceiro_id', 'label' => 'NFS-e tomada(s)'],
        ['table' => 'produto_fornecedor_codigos', 'column' => 'fornecedor_id', 'label' => 'código(s) de produto do fornecedor'],
        ['table' => 'estoque_movimentos', 'column' => 'fornecedor_id', 'label' => 'movimento(s) de estoque'],
        ['table' => 'estoque_lotes', 'column' => 'fornecedor_id', 'label' => 'lote(s) de estoque'],
        ['table' => 'estoque_ajustes', 'column' => 'fornecedor_id', 'label' => 'ajuste(s) de estoque'],
        ['table' => 'bens_patrimoniais', 'column' => 'fornecedor_id', 'label' => 'bem(ns) patrimonial(is)'],
        ['table' => 'cessoes_bem', 'column' => 'parceiro_id', 'label' => 'cessão(ões) de bem'],
        ['table' => 'users', 'column' => 'parceiro_id', 'label' => 'usuário(s) do sistema'],
    ];

    /** Partes do próprio cadastro: não bloqueiam e permanecem com o registro excluído. */
    public const SATELITES = [
        'parceiro_contatos',
        'parceiro_contas_bancarias',
        'parceiro_enderecos_entrega',
        'parceiro_fiscal_historicos',
        // Conversa temporária do atendimento WhatsApp.
        'whatsapp_conversas',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{pode_excluir: bool, bloqueios: list<string>, mensagem: string}
     */
    public function avaliar(Parceiro $parceiro): array
    {
        $bloqueios = $this->listarBloqueios($parceiro);
        $pode = $bloqueios === [];

        return [
            'pode_excluir' => $pode,
            'bloqueios' => $bloqueios,
            'mensagem' => $pode
                ? 'Parceiro sem vínculos. Pode ser excluído (o código permanece reservado).'
                : 'Parceiro em uso. Inative (situação INATIVO) em vez de excluir. Bloqueios: '
                    .implode('; ', $bloqueios).'.',
        ];
    }

    /**
     * Libera o CNPJ/CPF para novo cadastro (o unique inclui soft-deleted);
     * o valor original fica na auditoria.
     */
    public function excluir(Parceiro $parceiro): void
    {
        DB::transaction(function () use ($parceiro) {
            // Trava antes de avaliar: vínculo concorrente via FK espera esta transação.
            $locked = Parceiro::query()->lockForUpdate()->findOrFail($parceiro->id);

            $avaliacao = $this->avaliar($locked);
            if (! $avaliacao['pode_excluir']) {
                throw ValidationException::withMessages([
                    'parceiro' => [$avaliacao['mensagem']],
                ]);
            }

            $before = $locked->load([
                'contatos', 'contasBancarias', 'enderecosEntrega', 'fiscaisHistorico', 'departamentoRef',
                ...Parceiro::userStampWith(),
            ])->toArray();

            $locked->update(['situacao' => 'INATIVO', 'cnpj_cpf' => null]);
            $locked->delete();

            $this->auditLogger->log('EXCLUIR', 'parceiro', $locked->id, $before, [
                'soft_deleted' => true,
                'codigo' => $locked->codigo,
                'situacao' => 'INATIVO',
                'cnpj_cpf' => null,
            ]);
        });
    }

    /**
     * Documentos soft-deleted também contam: o histórico deles ainda aponta para o PAR.
     *
     * @return list<string>
     */
    private function listarBloqueios(Parceiro $parceiro): array
    {
        $id = (int) $parceiro->id;
        $bloqueios = [];

        foreach (self::VINCULOS as $vinculo) {
            $query = DB::table($vinculo['table'])->where($vinculo['column'], $id);
            if ($vinculo['table'] === 'parceiros') {
                // Cadastro já excluído ou autorreferência não é uso.
                $query->whereNull('deleted_at')->where('id', '!=', $id);
            }

            $total = (clone $query)->count();
            if ($total === 0) {
                continue;
            }

            $excluidos = Schema::hasColumn($vinculo['table'], 'deleted_at')
                ? (clone $query)->whereNotNull('deleted_at')->count()
                : 0;
            $bloqueios[] = "{$total} {$vinculo['label']}"
                .($excluidos > 0 ? " ({$excluidos} já excluído(s), mantido(s) no histórico)" : '');
        }

        $orcTransporte = $this->contarOrcamentosComoTransportadora($parceiro);
        if ($orcTransporte > 0) {
            $bloqueios[] = "{$orcTransporte} orçamento(s) como transportadora";
        }

        $ajustes = $this->contarAjustesComVolumeDoFornecedor($parceiro);
        if ($ajustes > 0) {
            $bloqueios[] = "{$ajustes} ajuste(s) de estoque com volume deste fornecedor";
        }

        return $bloqueios;
    }

    /** `transportador_id` do ORC vive só no snapshot (sem FK). */
    private function contarOrcamentosComoTransportadora(Parceiro $parceiro): int
    {
        return DB::table('orcamentos')
            ->where('empresa_id', $parceiro->empresa_id)
            ->where('input_snapshot->transportador_id', (int) $parceiro->id)
            ->count();
    }

    /** Fornecedor por volume do AJU vive em `lote_payload[]` (sem FK até aprovar). */
    private function contarAjustesComVolumeDoFornecedor(Parceiro $parceiro): int
    {
        $total = 0;
        $payloads = DB::table('estoque_ajustes')
            ->where('empresa_id', $parceiro->empresa_id)
            ->where('lote_payload', 'like', '%"fornecedor_id"%')
            ->select('lote_payload')
            ->cursor();

        foreach ($payloads as $row) {
            foreach ((array) json_decode((string) $row->lote_payload, true) as $linha) {
                if (is_array($linha) && (int) ($linha['fornecedor_id'] ?? 0) === (int) $parceiro->id) {
                    $total++;
                    break;
                }
            }
        }

        return $total;
    }
}
