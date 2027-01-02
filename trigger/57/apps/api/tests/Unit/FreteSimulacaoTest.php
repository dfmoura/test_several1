<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\Venda;
use App\Services\Frete\FakeSuperFreteClient;
use App\Services\Frete\FreteCotacaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Simulação de frete: CEP + rolos, sem gravar venda. */
class FreteSimulacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_simular_nao_cria_venda_nem_exige_cliente(): void
    {
        $this->seedEmpresa();
        $svc = new FreteCotacaoService(new FakeSuperFreteClient);

        $out = $svc->simular([
            'destino_cep' => '20040-002',
            'n_rolos' => 2,
        ]);

        $this->assertTrue($out['simulacao']);
        $this->assertSame('20040002', $out['destino_cep']);
        $this->assertSame(2, $out['n_rolos']);
        $this->assertGreaterThanOrEqual(1, count($out['opcoes']));
        $this->assertSame(0, Venda::query()->count());
        $this->assertSame(0, Parceiro::query()->count());
    }

    public function test_simular_cep_invalido(): void
    {
        $this->seedEmpresa();
        $svc = new FreteCotacaoService(new FakeSuperFreteClient);

        $this->expectException(ValidationException::class);
        $svc->simular(['destino_cep' => '123', 'n_rolos' => 1]);
    }

    public function test_cotar_venda_continua_exigindo_cliente(): void
    {
        $this->seedEmpresa();
        $svc = new FreteCotacaoService(new FakeSuperFreteClient);

        $this->expectException(ValidationException::class);
        $svc->cotar(['parceiro_id' => 999, 'n_rolos' => 1]);
    }

    private function seedEmpresa(): void
    {
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '12345678000199',
            'razao_social' => 'Lab Ltda',
            'cep' => '30130000',
            'uf' => 'MG',
            'municipio' => 'Belo Horizonte',
            'ativa' => true,
        ]);
    }
}
