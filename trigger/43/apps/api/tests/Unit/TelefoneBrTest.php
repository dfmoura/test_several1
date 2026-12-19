<?php

namespace Tests\Unit;

use App\Support\TelefoneBr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelefoneBrTest extends TestCase
{
    #[DataProvider('canonicalProvider')]
    public function test_canonical(mixed $entrada, string $esperado): void
    {
        $this->assertSame($esperado, TelefoneBr::canonical($entrada));
    }

    /**
     * @return list<array{0: mixed, 1: string}>
     */
    public static function canonicalProvider(): array
    {
        return [
            ['3432383955', '3432383955'],
            ['(34) 3238-3955', '3432383955'],
            ['01938013437', '1938013437'],
            ['(19) 3801-3437', '1938013437'],
            ['553432383955', '3432383955'],
            ['5534999999999', '34999999999'],
            ['5501938013437', '1938013437'],
            ['31999994444', '31999994444'],
            ['08001234567', '08001234567'],
            ['03001234567', '03001234567'],
            ['3491807742', '3491807742'],
            ['', ''],
            [null, ''],
        ];
    }

    public function test_canonical_or_null(): void
    {
        $this->assertNull(TelefoneBr::canonicalOrNull(''));
        $this->assertNull(TelefoneBr::canonicalOrNull(null));
        $this->assertSame('1938013437', TelefoneBr::canonicalOrNull('01938013437'));
    }
}
