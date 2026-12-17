<?php

namespace Tests\Unit;

use App\Services\Mail\MailInstalacaoDiagnostico;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class MailInstalacaoDiagnosticoTest extends TestCase
{
    public function test_lab_log_nao_marca_smtp_pronto(): void
    {
        Config::set('mail.default', 'log');
        Config::set('mail.from.address', 'hello@example.com');
        Config::set('mail.mailers.smtp.host', '127.0.0.1');
        Config::set('mail.mailers.smtp.username', null);
        Config::set('mail.mailers.smtp.password', null);

        $snap = (new MailInstalacaoDiagnostico)->snapshot();

        $this->assertSame('log', $snap['mailer']);
        $this->assertTrue($snap['from_configurado']);
        $this->assertSame('hello@example.com', $snap['from_address']);
        $this->assertFalse($snap['smtp_pronto']);
        $this->assertSame('empresas.email', $snap['reply_to_empresa_hint']);
    }

    public function test_gmail_smtp_completo_marca_pronto(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.from.address', 'ops@empresa.test');
        Config::set('mail.mailers.smtp.host', 'smtp.gmail.com');
        Config::set('mail.mailers.smtp.username', 'ops@empresa.test');
        Config::set('mail.mailers.smtp.password', 'app-password-fake');

        $snap = (new MailInstalacaoDiagnostico)->snapshot();

        $this->assertSame('smtp', $snap['mailer']);
        $this->assertTrue($snap['smtp_pronto']);
        $this->assertArrayNotHasKey('password', $snap);
    }

    public function test_smtp_sem_senha_nao_pronto(): void
    {
        Config::set('mail.default', 'smtp');
        Config::set('mail.from.address', 'ops@empresa.test');
        Config::set('mail.mailers.smtp.host', 'smtp.gmail.com');
        Config::set('mail.mailers.smtp.username', 'ops@empresa.test');
        Config::set('mail.mailers.smtp.password', '');

        $this->assertFalse((new MailInstalacaoDiagnostico)->snapshot()['smtp_pronto']);
    }
}
