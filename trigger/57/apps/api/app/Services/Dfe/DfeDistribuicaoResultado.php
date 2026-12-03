<?php

namespace App\Services\Dfe;

/** Resposta distNSU / consChNFe do Ambiente Nacional. */
final class DfeDistribuicaoResultado
{
    /**
     * @param  list<DfeDocZip>  $documentos
     */
    public function __construct(
        public readonly string $cStat,
        public readonly string $xMotivo,
        public readonly string $ultNsu,
        public readonly string $maxNsu,
        public readonly array $documentos,
    ) {}

    public function ok(): bool
    {
        return $this->cStat === '137' || $this->cStat === '138';
    }

    public function rejeitado(): bool
    {
        return ! $this->ok() && $this->cStat !== '';
    }

    public function consumoIndevido(): bool
    {
        return $this->cStat === '656';
    }
}
