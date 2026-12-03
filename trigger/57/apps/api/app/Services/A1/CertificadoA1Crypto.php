<?php

namespace App\Services\A1;

use Illuminate\Support\Facades\Crypt;

final class CertificadoA1Crypto
{
    public function encryptBinary(string $bytes): string
    {
        return Crypt::encryptString(base64_encode($bytes));
    }

    public function decryptBinary(string $cipher): string
    {
        return base64_decode(Crypt::decryptString($cipher), true) ?: '';
    }

    public function encryptPassword(string $senha): string
    {
        return Crypt::encryptString($senha);
    }

    public function decryptPassword(string $cipher): string
    {
        return Crypt::decryptString($cipher);
    }
}
