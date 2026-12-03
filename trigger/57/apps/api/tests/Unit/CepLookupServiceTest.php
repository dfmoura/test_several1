<?php

namespace Tests\Unit;

use App\Services\Consulta\CepLookupService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * CEP free (ViaCEP + BrasilAPI + OpenCEP) — padrão 43 lite, sem HTTP real.
 */
class CepLookupServiceTest extends TestCase
{
    private CepLookupService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->svc = $this->app->make(CepLookupService::class);
    }

    public function test_viacep_completo_nao_chama_fallback(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response($this->viaCepCompleto(), 200),
            '*' => Http::response('unexpected', 599),
        ]);

        $data = $this->svc->getCep('38400328');

        $this->assertSame('Avenida João Naves de Ávila', $data['logradouro']);
        $this->assertSame('Santa Mônica', $data['bairro']);
        $this->assertSame('3170206', $data['ibge']);
        $this->assertSame('viacep', $data['fonte']);
        $this->assertSame(1, $this->countUrl('viacep.com.br'));
        $this->assertSame(0, $this->countUrl('brasilapi.com.br'));
        $this->assertSame(0, $this->countUrl('opencep.com'));
    }

    public function test_viacep_incompleto_completa_com_fallbacks(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response($this->viaCepIncompleto(), 200),
            'brasilapi.com.br/api/cep/v1/*' => Http::response($this->brasilApiCepV1(), 200),
            'opencep.com/*' => Http::response($this->openCepCompleto(), 200),
        ]);

        $data = $this->svc->getCep('38400-328');

        $this->assertSame('Avenida João Naves de Ávila', $data['logradouro']);
        $this->assertSame('Santa Mônica', $data['bairro']);
        $this->assertSame('Uberlândia', $data['localidade']);
        $this->assertSame('MG', $data['uf']);
        $this->assertSame('3170206', $data['ibge']);
        $this->assertStringContainsString('viacep', (string) $data['fonte']);
        $this->assertStringContainsString('brasilapi_cep', (string) $data['fonte']);
    }

    public function test_viacep_fora_opencep_responde(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response(['message' => 'timeout'], 503),
            'brasilapi.com.br/api/cep/v1/*' => Http::response(['message' => 'down'], 503),
            'opencep.com/*' => Http::response($this->openCepCompleto(), 200),
        ]);

        $data = $this->svc->getCep('38400328');

        $this->assertSame('Avenida João Naves de Ávila', $data['logradouro']);
        $this->assertSame('3170206', $data['ibge']);
        $this->assertSame('opencep', $data['fonte']);
    }

    public function test_todos_fora_lanca_indisponivel(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response(['message' => 'timeout'], 503),
            'brasilapi.com.br/api/cep/v1/*' => Http::response(['message' => 'timeout'], 503),
            'opencep.com/*' => Http::response(['message' => 'timeout'], 503),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Consulta CEP indisponível.');
        $this->svc->getCep('38400328');
    }

    public function test_cep_inexistente_lanca_nao_encontrado(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response(['erro' => true], 200),
            'brasilapi.com.br/api/cep/v1/*' => Http::response(['message' => 'CEP não encontrado'], 404),
            'opencep.com/*' => Http::response(['message' => 'CEP não encontrado'], 404),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CEP não encontrado.');
        $this->svc->getCep('00000000');
    }

    public function test_cache_completo_nao_reconsulta(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response($this->viaCepCompleto(), 200),
            '*' => Http::response('unexpected', 599),
        ]);

        $this->svc->getCep('38400328');
        $this->svc->getCep('38400328');

        $this->assertSame(1, $this->countUrl('viacep.com.br'));
        $this->assertTrue(Cache::has('cep:38400328'));
    }

    public function test_brasilapi_ibge_objeto_nao_quebra(): void
    {
        Http::fake([
            'viacep.com.br/*' => Http::response($this->viaCepIncompleto(), 200),
            'brasilapi.com.br/api/cep/v1/*' => Http::response([
                'cep' => '38400328',
                'state' => 'MG',
                'city' => 'Uberlândia',
                'neighborhood' => 'Santa Mônica',
                'street' => 'Avenida João Naves de Ávila',
                'ibge' => ['city' => 3170206],
            ], 200),
            'opencep.com/*' => Http::response(['message' => 'skip'], 404),
        ]);

        $data = $this->svc->getCep('38400328');

        $this->assertSame('3170206', $data['ibge']);
        $this->assertSame('Avenida João Naves de Ávila', $data['logradouro']);
    }

    public function test_cep_invalido_lanca_argumento(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->svc->getCep('123');
    }

    /**
     * @return array<string, mixed>
     */
    private function viaCepCompleto(): array
    {
        return [
            'cep' => '38400-328',
            'logradouro' => 'Avenida João Naves de Ávila',
            'complemento' => '',
            'bairro' => 'Santa Mônica',
            'localidade' => 'Uberlândia',
            'uf' => 'MG',
            'ibge' => '3170206',
            'gia' => '',
            'ddd' => '34',
            'siafi' => '5403',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function viaCepIncompleto(): array
    {
        return [
            'cep' => '38400-328',
            'logradouro' => '',
            'complemento' => '',
            'bairro' => '',
            'localidade' => 'Uberlândia',
            'uf' => 'MG',
            'ibge' => '',
            'gia' => '',
            'ddd' => '34',
            'siafi' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function brasilApiCepV1(): array
    {
        return [
            'cep' => '38400328',
            'state' => 'MG',
            'city' => 'Uberlândia',
            'neighborhood' => 'Santa Mônica',
            'street' => 'Avenida João Naves de Ávila',
            'ibge' => '3170206',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function openCepCompleto(): array
    {
        return [
            'cep' => '38400-328',
            'logradouro' => 'Avenida João Naves de Ávila',
            'complemento' => '',
            'bairro' => 'Santa Mônica',
            'localidade' => 'Uberlândia',
            'uf' => 'MG',
            'ibge' => '3170206',
        ];
    }

    private function countUrl(string $needle): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), $needle))
            ->count();
    }
}
