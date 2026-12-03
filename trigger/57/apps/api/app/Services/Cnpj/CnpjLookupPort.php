<?php

namespace App\Services\Cnpj;

interface CnpjLookupPort
{
    /**
     * @return array<string, mixed>
     */
    public function lookup(string $cnpjDigits): array;
}
