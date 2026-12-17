<?php

namespace App\Services\Mail;

/**
 * Diagnóstico ops do motor de e-mail da instalação (ADR-022).
 * Sem segredo, sem I/O SMTP — só leitura de config.
 */
class MailInstalacaoDiagnostico
{
    /**
     * @return array{
     *   mailer: string,
     *   from_configurado: bool,
     *   from_address: string|null,
     *   smtp_pronto: bool,
     *   reply_to_empresa_hint: string
     * }
     */
    public function snapshot(): array
    {
        $mailer = strtolower(trim((string) config('mail.default', 'log')));
        $from = trim((string) config('mail.from.address', ''));
        $fromOk = $from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) !== false;

        $host = trim((string) config('mail.mailers.smtp.host', ''));
        $user = trim((string) config('mail.mailers.smtp.username', ''));
        $pass = (string) config('mail.mailers.smtp.password', '');

        $smtpPronto = $mailer === 'smtp'
            && $host !== ''
            && $user !== ''
            && $pass !== ''
            && $fromOk;

        return [
            'mailer' => $mailer !== '' ? $mailer : 'log',
            'from_configurado' => $fromOk,
            // Endereço From é público no envelope; útil para ops. Nunca password.
            'from_address' => $fromOk ? $from : null,
            'smtp_pronto' => $smtpPronto,
            'reply_to_empresa_hint' => 'empresas.email',
        ];
    }
}
