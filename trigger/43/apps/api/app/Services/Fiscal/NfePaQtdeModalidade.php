<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\PaEmbalagem;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Services\Producao\PaEmbalagemService;
use App\Support\PadraoDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Quantidade comercial na NF-e de PA: rolo (RL) ou etiqueta (UN).
 * Não altera FAT/TIT/COM/SAIDA_VENDA — só o documento fiscal.
 *
 * @see docs/ADR_PA_EMBALAGEM_BOBINA_CAIXA.md
 */
final class NfePaQtdeModalidade
{
    public const MODO_ROLO = 'ROLO';

    public const MODO_ETIQUETA = 'ETIQUETA';

    public const UNIDADE_ROLO = 'RL';

    public function __construct(private readonly PaEmbalagemService $embalagem) {}

    /**
     * @return list<string>
     */
    public static function modos(): array
    {
        return [self::MODO_ROLO, self::MODO_ETIQUETA];
    }

    public static function label(?string $modo): ?string
    {
        return match ($modo) {
            self::MODO_ROLO => 'Por rolo (bobina)',
            self::MODO_ETIQUETA => 'Por etiqueta (UN)',
            default => null,
        };
    }

    public static function ehFamiliaPa(?string $familia): bool
    {
        $fam = strtoupper(trim((string) $familia));

        return str_starts_with($fam, 'PA-') || $fam === 'PA';
    }

    /**
     * @return list<array{value: string, label: string|null, exige_embalagem: bool}>
     */
    public function opcoes(): array
    {
        return [
            [
                'value' => self::MODO_ROLO,
                'label' => self::label(self::MODO_ROLO),
                'exige_embalagem' => true,
            ],
            [
                'value' => self::MODO_ETIQUETA,
                'label' => self::label(self::MODO_ETIQUETA),
                'exige_embalagem' => false,
            ],
        ];
    }

    public function pedidoTemPa(Pedido $pedido): bool
    {
        $pedido->loadMissing('itens');
        foreach ($pedido->itens as $item) {
            if ($item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            if (self::ehFamiliaPa($item->familia_fiscal)) {
                return true;
            }
        }

        return false;
    }

    public function sugerir(Empresa $empresa, Pedido $pedido): string
    {
        $embs = $this->embalagem->confirmadasDoPedido($empresa, $pedido);
        if ($this->multiModeloSemTagBobina($pedido, $embs)) {
            return self::MODO_ETIQUETA;
        }
        foreach ($embs as $emb) {
            if ((int) $emb->qtde_bobinas < 1) {
                continue;
            }
            // Rolo incompleto (qtde distinta entre bobinas): NF em UN/etiquetas, não RL.
            if ($this->bobinasHeterogeneas($emb)) {
                return self::MODO_ETIQUETA;
            }

            return self::MODO_ROLO;
        }

        return self::MODO_ETIQUETA;
    }

    /**
     * Resolve modalidade a partir do request (ou default inteligente).
     * ROLO exige embalagem PA com bobinas.
     *
     * @param  array<string, mixed>  $data
     */
    public function resolver(
        Empresa $empresa,
        Pedido $pedido,
        array $data,
        bool $obrigatorio = false,
    ): string {
        $raw = array_key_exists('nfe_qtde_modo', $data)
            ? strtoupper(trim((string) $data['nfe_qtde_modo']))
            : '';

        if ($raw === '') {
            if ($obrigatorio) {
                throw ValidationException::withMessages([
                    'nfe_qtde_modo' => ['Informe ROLO ou ETIQUETA.'],
                ]);
            }

            return $this->sugerir($empresa, $pedido);
        }

        if (! in_array($raw, self::modos(), true)) {
            throw ValidationException::withMessages([
                'nfe_qtde_modo' => ['Informe ROLO ou ETIQUETA.'],
            ]);
        }

        $this->assertPermitido($empresa, $pedido, $raw);

        return $raw;
    }

    public function assertPermitido(Empresa $empresa, Pedido $pedido, string $modo): void
    {
        if ($modo !== self::MODO_ROLO) {
            return;
        }

        $embs = $this->embalagem->confirmadasDoPedido($empresa, $pedido);
        $temBobina = $embs->contains(fn ($e) => (int) $e->qtde_bobinas >= 1);
        if (! $temBobina) {
            throw ValidationException::withMessages([
                'nfe_qtde_modo' => ['Para emitir por rolo, confirme a embalagem PA (bobinas) na OP.'],
            ]);
        }
        if ($this->multiModeloSemTagBobina($pedido, $embs)) {
            throw ValidationException::withMessages([
                'nfe_qtde_modo' => [
                    'Job com vários modelos sem bobina etiquetada por arte. Use ETIQUETA ou reembaralhe (1 bobina = 1 modelo).',
                ],
            ]);
        }
        foreach ($embs as $emb) {
            if ((int) $emb->qtde_bobinas < 1) {
                continue;
            }
            if ($this->bobinasHeterogeneas($emb)) {
                throw ValidationException::withMessages([
                    'nfe_qtde_modo' => [
                        'Há rolos com quantidades diferentes de etiquetas. Use ETIQUETA (UN) — RL distorce qCom (parecer Maná 4.1).',
                    ],
                ]);
            }
        }
    }

    /**
     * Multi-arte na NF exige modelo_ordem nas bobinas para ROLO.
     *
     * @param  Collection<int, PaEmbalagem>  $embs
     */
    public function multiModeloSemTagBobina(Pedido $pedido, Collection $embs): bool
    {
        $pedido->loadMissing('itens');
        $precisa = false;
        foreach ($pedido->itens as $item) {
            if ($item->status === PedidoItem::STATUS_CANCELADO) {
                continue;
            }
            if (NfeModelosFiscais::itemTemMultiplosModelos($item)) {
                $precisa = true;
                break;
            }
        }
        if (! $precisa) {
            return false;
        }
        foreach ($embs as $emb) {
            if ((int) $emb->qtde_bobinas < 1) {
                continue;
            }
            $emb->loadMissing('bobinas');
            // Multi-arte + ROLO: toda bobina precisa de modelo_ordem (não basta “alguma”).
            if ($emb->bobinas->isEmpty()) {
                return true;
            }
            foreach ($emb->bobinas as $b) {
                if ((int) ($b->modelo_ordem ?? 0) < 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Bobinas com qtde de etiquetas distinta (ex.: 35×1000 + 1×500).
     * Com $modeloOrdem, avalia só as bobinas daquele modelo.
     */
    public function bobinasHeterogeneas(PaEmbalagem $emb, ?int $modeloOrdem = null): bool
    {
        $emb->loadMissing('bobinas');
        $bobinas = $emb->bobinasDoModelo($modeloOrdem);
        if ($bobinas->isEmpty()) {
            if ($modeloOrdem !== null && $modeloOrdem > 0) {
                return false;
            }
            $porRolo = (int) ($emb->etiq_por_rolo ?? 0);
            $total = PadraoDecimal::roundHalfUp((string) ($emb->qtde_etiquetas ?? '0'), PadraoDecimal::SCALE_QTY);
            $nBob = (int) ($emb->qtde_bobinas ?? 0);
            if ($porRolo < 1 || $nBob < 2 || bccomp($total, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                return false;
            }
            $cheias = bcmul((string) ($nBob - 1), (string) $porRolo, PadraoDecimal::SCALE_QTY);
            $resto = bcsub($total, $cheias, PadraoDecimal::SCALE_QTY);
            if (bccomp($resto, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                return false;
            }

            return bccomp($resto, (string) $porRolo, PadraoDecimal::SCALE_QTY) !== 0;
        }

        $vistas = [];
        foreach ($bobinas as $b) {
            $q = PadraoDecimal::roundHalfUp((string) $b->qtde_etiquetas, PadraoDecimal::SCALE_QTY);
            $vistas[$q] = true;
        }

        return count($vistas) > 1;
    }

    public function efetivo(Faturamento $fat, Empresa $empresa, ?Pedido $pedido): string
    {
        $raw = strtoupper(trim((string) ($fat->nfe_qtde_modo ?? '')));
        if (in_array($raw, self::modos(), true)) {
            return $raw;
        }
        if ($pedido) {
            return $this->sugerir($empresa, $pedido);
        }

        return self::MODO_ETIQUETA;
    }

    /**
     * Ajusta qtde/unidade/unitário e texto fiscal do item PA.
     *
     * @param  array<string, mixed>  $linha
     * @param  Collection<int, PaEmbalagem>  $embs
     * @return array{linha: array<string, mixed>, inf_ad: ?string}
     */
    public function aplicarItem(array $linha, Collection $embs, string $modo): array
    {
        $pedidoItemId = isset($linha['pedido_item_id']) ? (int) $linha['pedido_item_id'] : null;
        $modeloOrdem = isset($linha['modelo_ordem']) ? (int) $linha['modelo_ordem'] : null;
        if ($modeloOrdem !== null && $modeloOrdem < 1) {
            $modeloOrdem = null;
        }
        $fam = strtoupper(trim((string) ($linha['familia_fiscal'] ?? '')));
        // Só PA leva embalagem → infAdProd. REV/SVC/setup não herdam bobina/medida da etiqueta
        // (PED misto: 1 embalagem do job PA não pode virar obs do ribbon).
        if (! self::ehFamiliaPa($fam)) {
            return [
                'linha' => $linha,
                'inf_ad' => null,
            ];
        }

        $emb = $this->embalagem->resolverParaItem($embs, $pedidoItemId);
        $espec = is_array($linha['especificacao'] ?? null) ? $linha['especificacao'] : null;

        if (! $emb || (int) $emb->qtde_bobinas < 1) {
            return [
                'linha' => $linha,
                'inf_ad' => null,
            ];
        }

        $nBobModelo = $emb->qtdeBobinasDoModelo($modeloOrdem);
        // Split por modelo sem bobinas daquele modelo → mantém qtde em etiquetas.
        if ($modeloOrdem !== null && $nBobModelo < 1) {
            return [
                'linha' => $linha,
                'inf_ad' => $this->embalagem->textoFiscalModo(
                    $emb,
                    self::MODO_ETIQUETA,
                    $espec,
                    $modeloOrdem
                ),
            ];
        }

        if ($modo === self::MODO_ROLO) {
            // Defesa em profundidade: se chegar heterogeneidade, emite em milheiro.
            if ($this->bobinasHeterogeneas($emb, $modeloOrdem)) {
                return $this->aplicarMilheiro($linha, $emb, $espec, $modeloOrdem);
            }
            $bruto = PadraoDecimal::roundHalfUp((string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY);
            $qRolos = (string) ($modeloOrdem !== null ? $nBobModelo : (int) $emb->qtde_bobinas);
            $unit = $this->vUnComCompativel($qRolos, $bruto);
            $linha['qtde'] = PadraoDecimal::roundHalfUp($qRolos, PadraoDecimal::SCALE_QTY);
            $linha['unidade'] = self::UNIDADE_ROLO;
            $linha['preco_unitario'] = $unit;

            return [
                'linha' => $linha,
                'inf_ad' => $this->embalagem->textoFiscalModo(
                    $emb,
                    self::MODO_ROLO,
                    $espec,
                    $modeloOrdem
                ),
            ];
        }

        // ETIQUETA: qCom permanece; bobinas só em obs.
        return [
            'linha' => $linha,
            'inf_ad' => $this->embalagem->textoFiscalModo(
                $emb,
                self::MODO_ETIQUETA,
                $espec,
                $modeloOrdem
            ),
        ];
    }

    public const UNIDADE_MILHEIRO = 'MIL';

    /**
     * @param  array<string, mixed>  $linha
     * @param  array<string, mixed>|null  $espec
     * @return array{linha: array<string, mixed>, inf_ad: ?string}
     */
    private function aplicarMilheiro(
        array $linha,
        PaEmbalagem $emb,
        ?array $espec,
        ?int $modeloOrdem = null,
    ): array {
        $bruto = PadraoDecimal::roundHalfUp((string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY);
        if ($modeloOrdem !== null && $modeloOrdem > 0) {
            $totalEtiq = PadraoDecimal::roundHalfUp((string) ($linha['qtde'] ?? '0'), PadraoDecimal::SCALE_QTY);
        } else {
            $totalEtiq = PadraoDecimal::roundHalfUp(
                (string) ($emb->qtde_etiquetas ?? $linha['qtde'] ?? '0'),
                PadraoDecimal::SCALE_QTY
            );
        }
        $qMil = PadraoDecimal::roundHalfUp(
            bcdiv($totalEtiq, '1000', PadraoDecimal::SCALE_QTY + 4),
            PadraoDecimal::SCALE_QTY
        );
        if (bccomp($qMil, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            return [
                'linha' => $linha,
                'inf_ad' => $this->embalagem->textoFiscalModo(
                    $emb,
                    self::MODO_ETIQUETA,
                    $espec,
                    $modeloOrdem
                ),
            ];
        }
        $unit = $this->vUnComCompativel($qMil, $bruto);
        $linha['qtde'] = $qMil;
        $linha['unidade'] = self::UNIDADE_MILHEIRO;
        $linha['preco_unitario'] = $unit;

        return [
            'linha' => $linha,
            'inf_ad' => $this->embalagem->textoFiscalModo(
                $emb,
                self::MODO_ETIQUETA,
                $espec,
                $modeloOrdem
            ),
        ];
    }

    /**
     * Unitário tal que round(qCom × vUnCom, 2) === vProd.
     */
    private function vUnComCompativel(string $qCom, string $vProd): string
    {
        if (bccomp($qCom, '0', PadraoDecimal::SCALE_QTY) === 0) {
            return '0.'.str_repeat('0', PadraoDecimal::SCALE_NF_UNIT);
        }
        $scale = PadraoDecimal::SCALE_NF_UNIT;
        $unit = bcdiv($vProd, $qCom, $scale + 4);
        for ($i = 0; $i < 20; $i++) {
            $unit = PadraoDecimal::roundHalfUp($unit, $scale);
            $prod = PadraoDecimal::roundHalfUp(
                bcmul($qCom, $unit, $scale + 4),
                PadraoDecimal::SCALE_MONEY
            );
            if (bccomp($prod, $vProd, PadraoDecimal::SCALE_MONEY) === 0) {
                return $unit;
            }
            $diff = bcsub($vProd, $prod, PadraoDecimal::SCALE_MONEY + 2);
            $ajuste = bcdiv($diff, $qCom, $scale + 4);
            $unit = bcadd($unit, $ajuste, $scale + 4);
        }

        return PadraoDecimal::roundHalfUp(bcdiv($vProd, $qCom, $scale + 4), $scale);
    }
}
