<?php

namespace App\Services\Financeiro;

use App\Models\Cobranca;
use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\ParametroEmpresa;
use App\Models\Pedido;
use App\Models\Titulo;
use App\Services\Banking\BankProviderResolver;
use App\Services\Codigo\CodigoGenerator;
use App\Support\OrcamentoAceiteFaixas;
use App\Support\PadraoDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Adiantamento/sinal no aceite do ORC (estudo 32 §5.1 / UC-COM-009).
 * Aceite comercial ≠ liberação financeira.
 *
 * Gate do aceite: exigeAdiantamentoDoOrcamento (PAR + condição do snapshot).
 * NOVO sem % sinal/entrada na condição → não inventa entrada do EMP.
 * Pendência RECEBER ou EMP obrigatório → sinal mesmo com só DDL.
 * Recorrente limpo → cobrança no FAT conforme condição.
 * Norma: ADR_ORC_ADIANTAMENTO_PIX.
 */
class AdiantamentoService
{
    public const FIN_LIBERADO = 'LIBERADO';

    public const FIN_AGUARDA_ADIANTAMENTO = 'AGUARDA_ADIANTAMENTO';

    public const ORIGEM_ADIANTAMENTO = 'ADIANTAMENTO';

    public const PARAM_OBRIGATORIO = 'orc.adiantamento_obrigatorio';

    public const PARAM_PERCENTUAL = 'orc.adiantamento_percentual';

    public const PERFIL_NOVO = 'NOVO';

    public const PERFIL_RECORRENTE_PENDENTE = 'RECORRENTE_PENDENTE';

    public const PERFIL_RECORRENTE_LIMPO = 'RECORRENTE_LIMPO';

    public const MOTIVO_EMP_OBRIGATORIO = 'EMP_OBRIGATORIO';

    public const MOTIVO_SEM_PARCEIRO = 'SEM_PARCEIRO';

    public const MOTIVO_CLIENTE_NOVO = 'CLIENTE_NOVO';

    public const MOTIVO_PENDENCIA_RECEBER = 'PENDENCIA_RECEBER';

    public const MOTIVO_RECORRENTE_LIMPO = 'RECORRENTE_LIMPO';

    public function __construct(
        private readonly CodigoGenerator $codigos,
        private readonly BankProviderResolver $banks,
        private readonly TituloService $titulos,
        private readonly \App\Services\Comercial\PedidoService $pedidos,
    ) {}

    public function exigeAdiantamento(Empresa $empresa, ?Parceiro $parceiro): bool
    {
        return (bool) $this->classificarParceiro($empresa, $parceiro)['exige_sinal'];
    }

    /**
     * Gate do aceite: perfil PAR + condição persistida no ORC.
     * Não inventa % do EMP quando o comercial fechou só prazo (14 DDL, etc.).
     */
    public function exigeAdiantamentoDoOrcamento(Empresa $empresa, Orcamento $orcamento): bool
    {
        $orcamento->loadMissing('parceiro');
        $politica = $this->classificarParceiro($empresa, $orcamento->parceiro);

        if ($politica['motivo'] === self::MOTIVO_EMP_OBRIGATORIO) {
            return true;
        }

        if (! $politica['exige_sinal']) {
            return false;
        }

        if ($politica['motivo'] === self::MOTIVO_PENDENCIA_RECEBER) {
            return true;
        }

        // NOVO / SEM_PARCEIRO: só se a condição do documento declara sinal.
        return $this->condicaoDeclaraSinal($orcamento);
    }

    /**
     * Perfil comercial do PAR para risco/sugestão (UX) — não é o gate final do aceite.
     *
     * @return array{perfil: string, exige_sinal: bool, motivo: string, titulos_vencidos: int}
     */
    public function classificarParceiro(Empresa $empresa, ?Parceiro $parceiro): array
    {
        if ($parceiro === null) {
            return [
                'perfil' => self::PERFIL_NOVO,
                'exige_sinal' => true,
                'motivo' => self::MOTIVO_SEM_PARCEIRO,
                'titulos_vencidos' => 0,
            ];
        }

        $titulosVencidos = $this->contarTitulosVencidos($empresa->id, $parceiro->id);
        $temHistorico = $this->temHistoricoServico($empresa->id, $parceiro->id);
        $perfil = $this->perfilDe($temHistorico, $titulosVencidos);

        if ($this->paramBool($empresa, self::PARAM_OBRIGATORIO, false)) {
            return [
                'perfil' => $perfil,
                'exige_sinal' => true,
                'motivo' => self::MOTIVO_EMP_OBRIGATORIO,
                'titulos_vencidos' => $titulosVencidos,
            ];
        }

        if (! $temHistorico) {
            return [
                'perfil' => self::PERFIL_NOVO,
                'exige_sinal' => true,
                'motivo' => self::MOTIVO_CLIENTE_NOVO,
                'titulos_vencidos' => $titulosVencidos,
            ];
        }

        if ($titulosVencidos > 0) {
            return [
                'perfil' => self::PERFIL_RECORRENTE_PENDENTE,
                'exige_sinal' => true,
                'motivo' => self::MOTIVO_PENDENCIA_RECEBER,
                'titulos_vencidos' => $titulosVencidos,
            ];
        }

        return [
            'perfil' => self::PERFIL_RECORRENTE_LIMPO,
            'exige_sinal' => false,
            'motivo' => self::MOTIVO_RECORRENTE_LIMPO,
            'titulos_vencidos' => 0,
        ];
    }

    /**
     * Anexa politica_comercial em modelos PAR (lista/show) sem N+1.
     *
     * @param  Collection<int, Parceiro>|iterable<Parceiro>  $parceiros
     * @return Collection<int, Parceiro>
     */
    public function anexarPoliticaComercial(Empresa $empresa, iterable $parceiros): Collection
    {
        $colecao = $parceiros instanceof Collection ? $parceiros : collect($parceiros);
        if ($colecao->isEmpty()) {
            return $colecao;
        }

        $ids = $colecao->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $comPedido = Pedido::query()
            ->where('empresa_id', $empresa->id)
            ->whereIn('parceiro_id', $ids)
            ->where('status', '!=', Pedido::STATUS_CANCELADO)
            ->distinct()
            ->pluck('parceiro_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $comPedidoSet = array_fill_keys($comPedido, true);

        $vencidosPorPar = Titulo::query()
            ->where('empresa_id', $empresa->id)
            ->whereIn('parceiro_id', $ids)
            ->where('tipo', Titulo::TIPO_RECEBER)
            ->whereIn('status', [Titulo::STATUS_ABERTO, Titulo::STATUS_PARCIAL])
            ->whereDate('vencimento', '<', now()->toDateString())
            ->where('saldo', '>', 0)
            ->selectRaw('parceiro_id, COUNT(*) as c')
            ->groupBy('parceiro_id')
            ->pluck('c', 'parceiro_id');

        $empObrigatorio = $this->paramBool($empresa, self::PARAM_OBRIGATORIO, false);

        return $colecao->map(function (Parceiro $parceiro) use ($comPedidoSet, $vencidosPorPar, $empObrigatorio) {
            $titulosVencidos = (int) ($vencidosPorPar[$parceiro->id] ?? 0);
            $temHistorico = isset($comPedidoSet[(int) $parceiro->id]);
            $perfil = $this->perfilDe($temHistorico, $titulosVencidos);

            if ($empObrigatorio) {
                $politica = [
                    'perfil' => $perfil,
                    'exige_sinal' => true,
                    'motivo' => self::MOTIVO_EMP_OBRIGATORIO,
                    'titulos_vencidos' => $titulosVencidos,
                ];
            } elseif (! $temHistorico) {
                $politica = [
                    'perfil' => self::PERFIL_NOVO,
                    'exige_sinal' => true,
                    'motivo' => self::MOTIVO_CLIENTE_NOVO,
                    'titulos_vencidos' => $titulosVencidos,
                ];
            } elseif ($titulosVencidos > 0) {
                $politica = [
                    'perfil' => self::PERFIL_RECORRENTE_PENDENTE,
                    'exige_sinal' => true,
                    'motivo' => self::MOTIVO_PENDENCIA_RECEBER,
                    'titulos_vencidos' => $titulosVencidos,
                ];
            } else {
                $politica = [
                    'perfil' => self::PERFIL_RECORRENTE_LIMPO,
                    'exige_sinal' => false,
                    'motivo' => self::MOTIVO_RECORRENTE_LIMPO,
                    'titulos_vencidos' => 0,
                ];
            }

            $parceiro->setAttribute('politica_comercial', $politica);

            return $parceiro;
        });
    }

    private function perfilDe(bool $temHistorico, int $titulosVencidos): string
    {
        if (! $temHistorico) {
            return self::PERFIL_NOVO;
        }

        return $titulosVencidos > 0
            ? self::PERFIL_RECORRENTE_PENDENTE
            : self::PERFIL_RECORRENTE_LIMPO;
    }

    private function temHistoricoServico(int $empresaId, int $parceiroId): bool
    {
        return Pedido::query()
            ->where('empresa_id', $empresaId)
            ->where('parceiro_id', $parceiroId)
            ->where('status', '!=', Pedido::STATUS_CANCELADO)
            ->exists();
    }

    private function contarTitulosVencidos(int $empresaId, int $parceiroId): int
    {
        return (int) Titulo::query()
            ->where('empresa_id', $empresaId)
            ->where('parceiro_id', $parceiroId)
            ->where('tipo', Titulo::TIPO_RECEBER)
            ->whereIn('status', [Titulo::STATUS_ABERTO, Titulo::STATUS_PARCIAL])
            ->whereDate('vencimento', '<', now()->toDateString())
            ->where('saldo', '>', 0)
            ->count();
    }

    public function percentual(Empresa $empresa): string
    {
        $raw = $this->paramValue($empresa, self::PARAM_PERCENTUAL);
        if ($raw === null || $raw === '') {
            return '50';
        }
        $n = PadraoDecimal::parseStrict($raw, 2);
        if ($n === null || bccomp($n, '0', 2) <= 0 || bccomp($n, '100', 2) > 0) {
            return '50';
        }

        return $n;
    }

    /**
     * Percentual efetivo do sinal no aceite: texto da condição manda quando declara "X% sinal";
     * senão cai no parâmetro EMP (`orc.adiantamento_percentual`) — só usado quando o gate exige.
     */
    public function percentualDoDocumento(Empresa $empresa, Orcamento $orcamento): string
    {
        $input = is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : [];
        $condicao = trim((string) ($input['condicao_pagamento'] ?? ''));
        if ($condicao !== '') {
            $doTexto = (new CondicaoPagamentoParser)->percentualSinal($condicao);
            if ($doTexto !== null && bccomp($doTexto, '0', 2) > 0 && bccomp($doTexto, '100', 2) <= 0) {
                return $doTexto;
            }
        }

        return $this->percentual($empresa);
    }

    /**
     * Condição do snapshot declara parcela de sinal/entrada/adiantamento.
     */
    public function condicaoDeclaraSinal(Orcamento $orcamento): bool
    {
        $input = is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : [];
        $condicao = trim((string) ($input['condicao_pagamento'] ?? ''));
        if ($condicao === '') {
            return false;
        }

        $doTexto = (new CondicaoPagamentoParser)->percentualSinal($condicao);

        return $doTexto !== null
            && bccomp($doTexto, '0', 2) > 0
            && bccomp($doTexto, '100', 2) <= 0;
    }

    /**
     * Emite TIT RECEBER + COB PIX e marca ORC AGUARDA_ADIANTAMENTO.
     * Deve rodar dentro/após o aceite (ORC já APROVADO).
     *
     * @return array<string, mixed>
     */
    public function emitirDoOrcamento(Orcamento $orcamento, int $faixaIndex): array
    {
        $orcamento->loadMissing(['empresa', 'parceiro']);
        $empresa = $orcamento->empresa;
        if ($empresa === null) {
            throw new RuntimeException('ORC sem empresa.');
        }

        if (! $this->exigeAdiantamentoDoOrcamento($empresa, $orcamento)) {
            $orcamento->financeiro_status = self::FIN_LIBERADO;
            $orcamento->save();
            $this->pedidos->garantirDeOrcamentoLiberado($orcamento->fresh(['empresa', 'parceiro', 'pedido']));

            return [
                'exigido' => false,
                'financeiro_status' => self::FIN_LIBERADO,
                'adiantamento' => null,
            ];
        }

        if ($orcamento->adiantamento_titulo_id) {
            return [
                'exigido' => true,
                'financeiro_status' => $orcamento->financeiro_status ?? self::FIN_AGUARDA_ADIANTAMENTO,
                'adiantamento' => $this->dtoPublico($orcamento->fresh(['adiantamentoTitulo.cobrancas'])),
            ];
        }

        $base = OrcamentoAceiteFaixas::valorBaseAdiantamento($orcamento, $faixaIndex);
        $pct = $this->percentualDoDocumento($empresa, $orcamento);
        $valor = PadraoDecimal::roundHalfUp(
            bcmul($base, bcdiv($pct, '100', 8), 8),
            PadraoDecimal::SCALE_MONEY
        );

        if (bccomp($valor, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            throw ValidationException::withMessages([
                'adiantamento' => ['Valor do adiantamento inválido.'],
            ]);
        }

        $natureza = NaturezaGerencial::query()
            ->where(function ($q) {
                $q->where('codigo_exibicao', '1.01.01')
                    ->orWhere('codigo', '1.01.01');
            })
            ->first();

        if ($natureza === null) {
            $natureza = NaturezaGerencial::query()
                ->where('codigo_exibicao', 'like', '1.01.%')
                ->orderBy('codigo_exibicao')
                ->first();
        }
        if ($natureza === null) {
            throw new RuntimeException('Natureza gerencial de receita (1.01.01) não encontrada — rode o seed de naturezas.');
        }

        $conta = $this->contaParaPix($empresa);

        $parceiroId = $orcamento->parceiro_id;
        if (! $parceiroId) {
            throw ValidationException::withMessages([
                'parceiro' => ['Orçamento sem parceiro — não é possível emitir adiantamento.'],
            ]);
        }

        $vencimento = now()->addDays(3)->toDateString();
        $emissao = now()->toDateString();
        $idempotency = 'ORC-ADI-'.$orcamento->id.'-v'.$orcamento->versao.'-f'
            .OrcamentoAceiteFaixas::fingerprint($orcamento, $faixaIndex);

        $resultado = DB::transaction(function () use (
            $empresa,
            $orcamento,
            $parceiroId,
            $natureza,
            $conta,
            $valor,
            $pct,
            $vencimento,
            $emissao,
            $idempotency,
        ) {
            $existente = Cobranca::query()
                ->where('empresa_id', $empresa->id)
                ->where('idempotency_key', $idempotency)
                ->first();
            if ($existente) {
                $orcamento->adiantamento_titulo_id = $existente->titulo_id;
                $orcamento->financeiro_status = self::FIN_AGUARDA_ADIANTAMENTO;
                $orcamento->save();

                return $existente->titulo_id;
            }

            $titulo = $this->titulos->criarReceberAdiantamento(
                $empresa,
                $parceiroId,
                $natureza,
                $orcamento,
                $valor,
                $emissao,
                $vencimento,
                'Adiantamento '.$pct.'% — '.$orcamento->codigo,
            );

            $provider = $this->banks->default();
            $emitida = $provider->emitirCobranca($empresa, $titulo, [
                'valor' => $valor,
                'vencimento' => $vencimento,
                'pagador_nome' => $orcamento->cliente_nome ?: $orcamento->parceiro?->razao_social,
                'pagador_documento' => $orcamento->parceiro?->cnpj_cpf,
                'descricao' => 'Adiantamento '.$orcamento->codigo,
                'idempotency_key' => $idempotency,
                'seu_numero' => substr(preg_replace('/\W+/', '', $orcamento->codigo) ?: (string) $orcamento->id, 0, 15),
            ]);

            $ano = (int) now()->year;
            $codigo = $this->codigos->nextCode($empresa->id, 'COB-'.$ano, 5);

            Cobranca::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $codigo,
                'titulo_id' => $titulo->id,
                'empresa_conta_financeira_id' => $conta->id,
                'provider' => $provider->nome(),
                'provider_ref' => $emitida->providerRef,
                'txid' => $emitida->txid,
                'idempotency_key' => $idempotency,
                'pix_copia_cola' => $emitida->pixCopiaCola,
                'pix_qr_base64' => $emitida->pixQrBase64,
                'linha_digitavel' => $emitida->linhaDigitavel,
                'pdf_url' => $emitida->pdfUrl,
                'vencimento' => $vencimento,
                'status' => $emitida->status,
                'provider_payload' => $emitida->raw,
            ]);

            $orcamento->adiantamento_titulo_id = $titulo->id;
            $orcamento->financeiro_status = self::FIN_AGUARDA_ADIANTAMENTO;
            $orcamento->save();

            return $titulo->id;
        });

        $orcamento->refresh();

        return [
            'exigido' => true,
            'financeiro_status' => self::FIN_AGUARDA_ADIANTAMENTO,
            'adiantamento' => $this->dtoPublico($orcamento),
            'titulo_id' => $resultado,
        ];
    }

    /**
     * Após BX total do TIT de adiantamento → libera ORC financeiramente.
     */
    public function liberarSeAdiantamentoQuitado(Titulo $titulo): void
    {
        if ($titulo->origem !== self::ORIGEM_ADIANTAMENTO || $titulo->tipo !== Titulo::TIPO_RECEBER) {
            return;
        }

        if ($titulo->status !== Titulo::STATUS_QUITADO) {
            return;
        }

        $orcamento = Orcamento::query()
            ->where('adiantamento_titulo_id', $titulo->id)
            ->first();

        if ($orcamento === null && $titulo->orcamento_id) {
            $orcamento = Orcamento::query()->find($titulo->orcamento_id);
        }

        if ($orcamento === null) {
            return;
        }

        Cobranca::query()
            ->where('titulo_id', $titulo->id)
            ->whereIn('status', [Cobranca::STATUS_EMITIDA, Cobranca::STATUS_REGISTRADA])
            ->update(['status' => Cobranca::STATUS_PAGA]);

        if ($orcamento->financeiro_status !== self::FIN_LIBERADO) {
            $orcamento->financeiro_status = self::FIN_LIBERADO;
            $orcamento->save();
        }

        $this->pedidos->garantirDeOrcamentoLiberado($orcamento->fresh(['empresa', 'parceiro', 'pedido']));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function dtoPublico(Orcamento $orcamento): ?array
    {
        $orcamento->loadMissing(['adiantamentoTitulo.cobrancas']);
        $titulo = $orcamento->adiantamentoTitulo;
        if ($titulo === null) {
            return null;
        }

        $cob = $titulo->cobrancas->sortByDesc('id')->first();
        $pct = $orcamento->empresa
            ? $this->percentualDoDocumento($orcamento->empresa, $orcamento)
            : '50';

        return [
            'exigido' => true,
            'financeiro_status' => $orcamento->financeiro_status,
            'status_exibicao' => $orcamento->financeiro_status === self::FIN_AGUARDA_ADIANTAMENTO
                ? 'AGUARDANDO_PAGAMENTO'
                : 'APROVADO',
            'titulo_codigo' => $titulo->codigo,
            'titulo_status' => $titulo->status,
            'cob_codigo' => $cob?->codigo,
            'cob_status' => $cob?->status,
            'provider' => $cob?->provider,
            'pode_simular_pagamento' => $cob?->provider === 'mock'
                && $orcamento->financeiro_status === self::FIN_AGUARDA_ADIANTAMENTO
                && $titulo->status !== Titulo::STATUS_QUITADO,
            'valor' => (string) $titulo->valor,
            'saldo' => (string) $titulo->saldo,
            'percentual' => $pct,
            'vencimento' => optional($titulo->vencimento)?->format('Y-m-d'),
            'pix_copia_cola' => $cob?->pix_copia_cola,
            'pix_qr_base64' => $cob?->pix_qr_base64,
            'linha_digitavel' => $cob?->linha_digitavel,
            'pago' => $titulo->status === Titulo::STATUS_QUITADO
                || $orcamento->financeiro_status === self::FIN_LIBERADO,
        ];
    }

    /**
     * PIX do sinal não pode travar no aceite: se a EMP ainda não tem CFIN, abre uma conta
     * principal (mock/local). Produção: preencher chave PIX na ficha da empresa.
     */
    private function contaParaPix(Empresa $empresa): EmpresaContaFinanceira
    {
        $conta = EmpresaContaFinanceira::query()
            ->where('empresa_id', $empresa->id)
            ->where('ativa', true)
            ->orderByDesc('principal')
            ->orderBy('ordem')
            ->orderBy('id')
            ->first();

        if ($conta !== null) {
            return $conta;
        }

        return EmpresaContaFinanceira::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => $this->codigos->nextCode(null, 'CFIN'),
            'tipo' => EmpresaContaFinanceira::TIPO_BANCO,
            'descricao' => 'Conta PIX (sinal)',
            'tipo_conta' => 'CORRENTE',
            'principal' => true,
            'ativa' => true,
            'ordem' => 0,
            'observacao' => 'Aberta no primeiro sinal. Informe agência, conta e chave PIX na ficha da empresa.',
        ]);
    }

    private function paramBool(Empresa $empresa, string $chave, bool $default): bool
    {
        $v = $this->paramValue($empresa, $chave);
        if ($v === null) {
            return $default;
        }
        $v = strtolower(trim($v));

        return in_array($v, ['1', 'true', 'sim', 'yes', 'on'], true);
    }

    private function paramValue(Empresa $empresa, string $chave): ?string
    {
        $row = ParametroEmpresa::query()
            ->where('empresa_id', $empresa->id)
            ->where('chave', $chave)
            ->first();

        return $row?->valor;
    }
}
