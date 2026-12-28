<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cliente do gateway WhatsApp (whatsapp-gateway/). Sem URL própria, usa VIAZAP_*.
 */
class WhatsAppGateway
{
    public function configurado(): bool
    {
        return $this->baseUrl() !== null && $this->token() !== '';
    }

    public function enviarTexto(string $destino, string $texto, string $externalId): bool
    {
        if (! $this->configurado()) {
            return false;
        }

        try {
            $resp = $this->client()->asJson()->post($this->baseUrl().'/v1/messages', [
                'external_id' => $externalId,
                'to' => $destino,
                'type' => 'text',
                'body' => mb_substr($texto, 0, 4000),
            ]);
            if (in_array($resp->status(), [200, 202], true)) {
                return true;
            }
            Log::warning('whatsapp.envio_falhou', ['status' => $resp->status(), 'external_id' => $externalId]);
        } catch (Throwable $e) {
            Log::warning('whatsapp.envio_falhou', ['erro' => $e->getMessage(), 'external_id' => $externalId]);
        }

        return false;
    }

    public function baixarMidia(string $ref): ?string
    {
        if (! $this->configurado() || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/', $ref)) {
            return null;
        }

        try {
            $resp = $this->client(20)->get($this->baseUrl().'/v1/midia/'.$ref);
            if ($resp->successful() && $resp->body() !== '') {
                return $resp->body();
            }
        } catch (Throwable $e) {
            Log::warning('whatsapp.midia_falhou', ['erro' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(): ?array
    {
        return $this->json('get', '/v1/status');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function conectar(): ?array
    {
        return $this->json('post', '/v1/conexao');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function json(string $metodo, string $path): ?array
    {
        if (! $this->configurado()) {
            return null;
        }
        try {
            $resp = $this->client(15)->acceptJson()->{$metodo}($this->baseUrl().$path);
            $body = $resp->successful() ? $resp->json() : null;

            return is_array($body) ? $body : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function client(int $timeout = 10): PendingRequest
    {
        return Http::timeout($timeout)->connectTimeout(5)->withToken($this->token());
    }

    private function baseUrl(): ?string
    {
        $raw = trim((string) config('erp.whatsapp_atendimento.gateway_url', ''));
        if ($raw === '') {
            $raw = trim((string) config('erp.viazap.base_url', ''));
        }
        $url = rtrim(stripslashes($raw), '/');

        return preg_match('#^https?://#i', $url) ? $url : null;
    }

    private function token(): string
    {
        $proprio = trim((string) config('erp.whatsapp_atendimento.gateway_url', '')) !== '';

        return trim((string) config($proprio ? 'erp.whatsapp_atendimento.gateway_token' : 'erp.viazap.token', ''));
    }
}
