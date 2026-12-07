<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garante SQLite em memória antes do bootstrap.
     * Env do Docker (DB_*=mysql) não pode apontar RefreshDatabase no lab.
     */
    public function createApplication()
    {
        $this->forceSqliteInMemory();
        // Lab: não exigir Bolepix nos testes legados (ADR-018). Testes de checkout ligam o gate.
        putenv('CHECKOUT_REQUIRE_PAGAMENTO=false');
        $_ENV['CHECKOUT_REQUIRE_PAGAMENTO'] = 'false';
        $_SERVER['CHECKOUT_REQUIRE_PAGAMENTO'] = 'false';
        putenv('INTER_COBRANCA_DRIVER=fake');
        $_ENV['INTER_COBRANCA_DRIVER'] = 'fake';
        $_SERVER['INTER_COBRANCA_DRIVER'] = 'fake';
        // Docker lab costuma ter ERP_STAGE=homolog no ambiente — não pode vazar para PHPUnit.
        putenv('ERP_STAGE=local');
        $_ENV['ERP_STAGE'] = 'local';
        $_SERVER['ERP_STAGE'] = 'local';
        // Flags de login do lab/prod não devem vazar para a suíte (exceto testes que ligam).
        putenv('AUTH_MFA_REQUIRED=false');
        $_ENV['AUTH_MFA_REQUIRED'] = 'false';
        $_SERVER['AUTH_MFA_REQUIRED'] = 'false';
        putenv('AUTH_LICENCA_ENFORCE=false');
        $_ENV['AUTH_LICENCA_ENFORCE'] = 'false';
        $_SERVER['AUTH_LICENCA_ENFORCE'] = 'false';

        return parent::createApplication();
    }

    private function forceSqliteInMemory(): void
    {
        putenv('DB_CONNECTION=sqlite');
        putenv('DB_DATABASE=:memory:');
        putenv('DB_URL');
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';
        $_SERVER['DB_DATABASE'] = ':memory:';
        unset($_ENV['DB_URL'], $_SERVER['DB_URL']);
    }
}
