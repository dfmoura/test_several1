<?php

namespace App\Support;

use App\Models\EstoqueVolume;
use App\Models\Produto;
use Illuminate\Support\Collection;

/**
 * Rótulos comerciais de modelo (ADR_016) — UI / infAdProd / DANFE.
 * Nunca altera xProd, cProd, ide/mod ou MOV.
 */
final class ModeloRotulo
{
    public static function nome(?Produto $produto): ?string
    {
        if (! $produto) {
            return null;
        }
        $produto->loadMissing('modelo');
        $n = trim((string) ($produto->modelo?->nome ?? ''));

        return $n !== '' ? $n : null;
    }

    /**
     * Preferência: modelo dos rolos (SKU×modelo); se vários, junta; senão default do SKU.
     *
     * @param  Collection<int, EstoqueVolume>|list<EstoqueVolume>|null  $volumes
     */
    public static function nomeDaLinha(?Produto $produto, Collection|array|null $volumes = null): ?string
    {
        $nomes = [];
        foreach ($volumes ?? [] as $vol) {
            if (! $vol instanceof EstoqueVolume) {
                continue;
            }
            $vol->loadMissing('modelo');
            $n = trim((string) ($vol->modelo?->nome ?? ''));
            if ($n !== '') {
                $nomes[$n] = true;
            }
        }
        if ($nomes !== []) {
            return implode(' · ', array_keys($nomes));
        }

        return self::nome($produto);
    }

    /**
     * Texto para infAdProd / linha extra DANFE (≤500).
     */
    public static function infAdProd(?string $nomeModelo, ?string $composicao): string
    {
        $parts = [];
        $nome = trim((string) ($nomeModelo ?? ''));
        if ($nome !== '') {
            $parts[] = 'MODELO '.$nome;
        }
        $comp = trim((string) ($composicao ?? ''));
        if ($comp !== '') {
            $parts[] = $comp;
        }

        if ($parts === []) {
            return '';
        }

        return mb_substr(implode('. ', $parts), 0, 500);
    }
}
