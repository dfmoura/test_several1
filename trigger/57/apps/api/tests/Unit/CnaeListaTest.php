<?php

namespace Tests\Unit;

use App\Support\CnaeLista;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

class CnaeListaTest extends TestCase
{
    public function test_normalize_principal_pads_digits(): void
    {
        $this->assertSame('1813099', CnaeLista::normalizePrincipal('1813099'));
        $this->assertSame('0181309', CnaeLista::normalizePrincipal('181309'));
        $this->assertNull(CnaeLista::normalizePrincipal(''));
        $this->assertNull(CnaeLista::normalizePrincipal(null));
    }

    public function test_normalize_secundarios_keeps_codigo_and_descricao(): void
    {
        $out = CnaeLista::normalizeSecundarios([
            ['codigo' => '47.11-3-02', 'descricao' => 'Comércio varejista'],
            ['codigo' => '', 'descricao' => 'ignorado'],
            ['codigo' => 6201500, 'descricao' => null],
        ]);

        $this->assertSame([
            ['codigo' => '4711302', 'descricao' => 'Comércio varejista'],
            ['codigo' => '6201500', 'descricao' => null],
        ], $out);
    }

    public function test_normalize_secundarios_rejects_non_list(): void
    {
        $this->expectException(ValidationException::class);
        CnaeLista::normalizeSecundarios('nao-lista');
    }
}
