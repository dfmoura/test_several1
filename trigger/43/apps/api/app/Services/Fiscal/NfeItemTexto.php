<?php

namespace App\Services\Fiscal;

use App\Models\FaturamentoItem;
use App\Services\Cadastros\EmpresaFiscalRules;

/**
 * xProd e texto de tributos da NF-e.
 * A descrição identifica o item do pedido; embalagem e tributos ficam fora dela.
 */
final class NfeItemTexto
{
    public static function xProd(?string $fiscal, ?string $linha, ?string $codigo = null): string
    {
        $fiscal = trim((string) $fiscal);
        $linha = self::limparLinha($linha, $codigo);
        if ($fiscal === '') {
            return mb_substr($linha, 0, 120);
        }
        if ($linha === '' || self::equivale($fiscal, $linha)) {
            return mb_substr($fiscal, 0, 120);
        }
        if (self::contem($linha, $fiscal)) {
            return mb_substr($linha, 0, 120);
        }

        return mb_substr($fiscal.' · '.$linha, 0, 120);
    }

    /**
     * InfCpl nomeia cada mercadoria quando a nota tem mais de um item.
     *
     * @param  iterable<int, FaturamentoItem|mixed>  $itens
     */
    public static function complementoItens(iterable $itens): ?string
    {
        $nomes = [];
        foreach ($itens as $item) {
            if (! $item instanceof FaturamentoItem) {
                continue;
            }
            $desc = trim((string) $item->descricao);
            if ($desc === '' || FaturamentoItem::eLinhaDeSetup($desc)) {
                continue;
            }
            if (! FaturamentoItem::eLinhaDeEstoque($desc, $item->familia_fiscal)) {
                continue;
            }
            $nomes[] = mb_substr($desc, 0, 120);
        }
        if (count($nomes) < 2) {
            return null;
        }
        $partes = [];
        foreach ($nomes as $i => $nome) {
            $partes[] = ($i + 1).') '.$nome;
        }

        return implode(' | ', $partes);
    }

    /**
     * @param  array<string, mixed>  $trib  perfil resolvido (opcional)
     */
    public static function complementoTributos(int $crt, array $trib = []): string
    {
        if (EmpresaFiscalRules::isCrtSimples($crt)) {
            $csosn = preg_replace('/\D/', '', (string) ($trib['csosn'] ?? '')) ?: FiscalSaidaDefaults::CSOSN_SIMPLES;

            return 'ICMS CSOSN '.$csosn
                .' · PIS CST '.(($trib['cst_pis'] ?? null) ?: FiscalSaidaDefaults::CST_PIS)
                .' · COFINS CST '.(($trib['cst_cofins'] ?? null) ?: FiscalSaidaDefaults::CST_COFINS);
        }

        $cstIcms = preg_replace('/\D/', '', (string) ($trib['cst_icms'] ?? '')) ?: '';
        $cstIcms = $cstIcms !== '' ? str_pad(substr($cstIcms, -2), 2, '0', STR_PAD_LEFT) : '—';
        $icms = 'ICMS CST '.$cstIcms;
        if ($cstIcms === '00' && isset($trib['p_icms']) && bccomp((string) $trib['p_icms'], '0', 4) > 0) {
            $icms .= ' '.$trib['p_icms'].'%';
        } elseif (in_array($cstIcms, ['40', '41', '50'], true)) {
            $icms .= ' isento';
        }

        $parts = [
            $icms,
            'PIS CST '.(($trib['cst_pis'] ?? null) ?: FiscalSaidaDefaults::CST_PIS),
            'COFINS CST '.(($trib['cst_cofins'] ?? null) ?: FiscalSaidaDefaults::CST_COFINS),
        ];
        $cstIpi = preg_replace('/\D/', '', (string) ($trib['cst_ipi'] ?? '')) ?: '';
        if ($cstIpi !== '') {
            $parts[] = 'IPI CST '.$cstIpi;
        }
        $parts[] = 'IBS UF 0,10% · IBS mun 0% · CBS 0,90%';

        return implode(' · ', $parts);
    }

    /**
     * Pedido / OC do cliente (referência externa do comprador) para infCpl.
     * Não usar <xPed> aqui — limite SEFAZ 15 chars; vai em Dados adicionais.
     */
    public static function complementoPedidoCliente(?string $valor): ?string
    {
        $limpo = preg_replace('/\s+/u', ' ', trim((string) $valor)) ?? '';
        if ($limpo === '') {
            return null;
        }

        return 'Ped. cliente: '.mb_substr($limpo, 0, 60);
    }

    private static function limparLinha(?string $linha, ?string $codigo): string
    {
        $t = trim((string) $linha);
        $t = preg_replace('/\s*·\s*Q\s+[\d.]+$/u', '', $t) ?? $t;
        $codigo = trim((string) $codigo);
        if ($codigo !== '') {
            $q = preg_quote($codigo, '/');
            $t = preg_replace('/^'.$q.'\s*·\s*/u', '', $t) ?? $t;
        }

        return trim($t);
    }

    private static function equivale(string $a, string $b): bool
    {
        return mb_strtoupper($a) === mb_strtoupper($b);
    }

    private static function contem(string $haystack, string $needle): bool
    {
        return mb_stripos($haystack, $needle) !== false;
    }
}
