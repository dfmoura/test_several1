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
