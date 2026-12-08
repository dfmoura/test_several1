<?php

namespace App\Services\Frete;

/**
 * Catálogo de serviços SuperFrete (developers.superfrete.com).
 * Correios usam NF-e na etiqueta; Jadlog/Loggi/J&T exigem declaração de conteúdo.
 */
final class FreteServicos
{
    public const PAC = 1;

    public const SEDEX = 2;

    public const JADLOG = 3;

    public const MINI_ENVIOS = 17;

    public const LOGGI = 31;

    public const JT = 33;

    /** Default cotação alinhada ao site/API (J&T só retorna se a conta liberar). */
    public const DEFAULT_COTACAO = '1,2,17,3,31,33';

    /** @var list<int> */
    private const CORREIOS = [self::PAC, self::SEDEX, self::MINI_ENVIOS];

    /** @var list<int> */
    private const DECLARACAO = [self::JADLOG, self::LOGGI, self::JT];

    public static function exigeDeclaracaoConteudo(int $servicoId): bool
    {
        return in_array($servicoId, self::DECLARACAO, true);
    }

    public static function eCorreios(int $servicoId): bool
    {
        return in_array($servicoId, self::CORREIOS, true);
    }

    public static function exigeTelefoneDestinatario(int $servicoId): bool
    {
        return $servicoId === self::JT;
    }

    public static function listaCotacao(): string
    {
        $raw = trim((string) config('literp.frete.services', self::DEFAULT_COTACAO));

        return $raw !== '' ? $raw : self::DEFAULT_COTACAO;
    }
}
