<?php

namespace App\Support;

/**
 * Superfície do produto nesta instalação (fatia comercial até envio do link).
 * Esqueleto financeiro/sinal permanece no código — só não expõe nem dispara na UX.
 *
 * @see docs/ADR_FATIA_COMERCIAL_SAAS.md
 */
final class FlexorcSuperficie
{
    /** Orçamento até enviar link de aprovar/reprovar — sem sinal PIX nem menu financeiro. */
    public static function ateEnvioLink(): bool
    {
        return (bool) config('erp.flexorc.ate_envio_link', false);
    }

    public static function expoeFinanceiro(): bool
    {
        return ! self::ateEnvioLink();
    }

    public static function emiteSinalNoAceite(): bool
    {
        return ! self::ateEnvioLink();
    }

    /**
     * Pré-orçamentos só entram no menu da empresa que recebe o WhatsApp,
     * e somente com o atendimento ligado.
     */
    public static function expoePreOrcamentos(): bool
    {
        $modo = strtolower(trim((string) config('erp.whatsapp_atendimento.modo', 'desligado')));
        if (! in_array($modo, ['teste', 'ativo'], true) || ! app()->bound('empresa')) {
            return false;
        }

        $codigo = trim((string) config('erp.whatsapp_atendimento.empresa_codigo', ''));
        $empresa = app('empresa');

        return $codigo !== '' && $empresa && (string) $empresa->codigo === $codigo;
    }

    /**
     * @return array{ate_envio_link: bool, sinal: bool, financeiro: bool, pre_orcamentos: bool}
     */
    public static function dto(): array
    {
        return [
            'ate_envio_link' => self::ateEnvioLink(),
            'sinal' => self::emiteSinalNoAceite(),
            'financeiro' => self::expoeFinanceiro(),
            'pre_orcamentos' => self::expoePreOrcamentos(),
        ];
    }
}
