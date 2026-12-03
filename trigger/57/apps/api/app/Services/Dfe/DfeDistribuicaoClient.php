<?php

namespace App\Services\Dfe;

/** Cliente NFeDistribuicaoDFe (Ambiente Nacional). */
interface DfeDistribuicaoClient
{
    /**
     * @param  non-empty-string  $cnpj
     * @param  non-empty-string  $cUfAutor
     * @param  non-empty-string  $ultNsu
     * @param  non-empty-string  $pfxPath
     */
    public function distNsu(
        string $cnpj,
        string $cUfAutor,
        string $ultNsu,
        string $pfxPath,
        string $senhaPfx,
        int $tpAmb,
    ): DfeDistribuicaoResultado;

    /**
     * @param  non-empty-string  $chave  44 dígitos
     */
    public function consChNFe(
        string $cnpj,
        string $cUfAutor,
        string $chave,
        string $pfxPath,
        string $senhaPfx,
        int $tpAmb,
    ): DfeDistribuicaoResultado;
}
