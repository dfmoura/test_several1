<?php

namespace Tests\Unit;

use App\Models\Parceiro;
use App\Services\Audit\AuditLogger;
use App\Services\Cadastros\ParceiroComplementoFiscalAceite;
use App\Services\Consulta\CepLookupService;
use PHPUnit\Framework\TestCase;

class ParceiroComplementoFiscalAceiteTest extends TestCase
{
    private function service(): ParceiroComplementoFiscalAceite
    {
        return new ParceiroComplementoFiscalAceite(
            $this->createMock(AuditLogger::class),
            $this->createMock(CepLookupService::class),
        );
    }

    public function test_dto_publico_pede_finalidade_e_email_sem_bloquear_ie_em_branco(): void
    {
        $parceiro = new Parceiro([
            'papel_cliente' => true,
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '60746948000112',
            'razao_social' => 'Cliente Teste',
            'logradouro' => 'Rua Teste Comercial',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Betim',
            'uf' => 'MG',
            'cep' => '32600000',
            'ibge' => '3106705',
            'emite_documento_fiscal' => true,
            'situacao' => 'ATIVO',
            'email' => 'contato@cliente.test',
        ]);

        $dto = $this->service()->dtoPublico($parceiro);

        $this->assertTrue($dto['precisa']);
        $this->assertTrue($dto['campos']['finalidade']);
        $this->assertTrue($dto['campos']['email_xml']);
        $this->assertTrue($dto['campos']['ie']);
        $this->assertSame('contato@cliente.test', $dto['sugestao_email']);
    }

    public function test_dto_publico_nao_reabre_so_por_ie_em_branco(): void
    {
        $parceiro = new Parceiro([
            'papel_cliente' => true,
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '60746948000112',
            'razao_social' => 'Cliente Teste',
            'logradouro' => 'Rua Teste Comercial',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Betim',
            'uf' => 'MG',
            'cep' => '32600000',
            'ibge' => '3106705',
            'finalidade' => 'REVENDA',
            'email_xml' => 'xml@cliente.test',
            'emite_documento_fiscal' => true,
            'situacao' => 'ATIVO',
        ]);

        $dto = $this->service()->dtoPublico($parceiro);
        $interno = $this->service()->dtoInterno($parceiro);

        $this->assertFalse($dto['precisa']);
        $this->assertNotNull($interno['aviso']);
        $this->assertTrue($interno['apto_cadastro']);
    }
}
