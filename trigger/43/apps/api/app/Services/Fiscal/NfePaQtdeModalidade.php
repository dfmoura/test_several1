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
        foreach ($embs as $emb) {
            if ((int) $emb->qtde_bobinas >= 1) {
                return self::MODO_ROLO;
            }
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

        if ($modo === self::MODO_ROLO) {
            $bruto = PadraoDecimal::roundHalfUp((string) ($linha['valor'] ?? '0'), PadraoDecimal::SCALE_MONEY);
            $qRolos = (string) (int) $emb->qtde_bobinas;
            $unit = $this->vUnComCompativel($qRolos, $bruto);
            $linha['qtde'] = PadraoDecimal::roundHalfUp($qRolos, PadraoDecimal::SCALE_QTY);
            $linha['unidade'] = self::UNIDADE_ROLO;
            $linha['preco_unitario'] = $unit;

            return [
                'linha' => $linha,
                'inf_ad' => $this->embalagem->textoFiscalModo($emb, self::MODO_ROLO, $espec),
            ];
        }

        // ETIQUETA: qCom permanece; bobinas só em obs.
        return [
            'linha' => $linha,
            'inf_ad' => $this->embalagem->textoFiscalModo($emb, self::MODO_ETIQUETA, $espec),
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
