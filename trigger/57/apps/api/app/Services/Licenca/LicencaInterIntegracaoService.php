<?php

namespace App\Services\Licenca;

use App\Models\LicencaIntegracaoInter;
use Illuminate\Support\Facades\Crypt;

/**
 * Cofre Inter do dono (TRIGGER) — separado do Inter de vendas (ADR-021).
 */
final class LicencaInterIntegracaoService
{
    public function singleton(): LicencaIntegracaoInter
    {
        $row = LicencaIntegracaoInter::query()->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        return LicencaIntegracaoInter::query()->create([
            'ambiente' => 'SANDBOX',
            'ativo' => true,
        ]);
    }

    /**
     * @return array{configurado: bool, ambiente: string, conta_corrente: ?string, ativo: bool, tem_cert: bool}
     */
    public function status(): array
    {
        $row = $this->singleton();

        return [
            'configurado' => filled($row->client_id_cipher) && filled($row->client_secret_cipher),
            'ambiente' => (string) $row->ambiente,
            'conta_corrente' => $row->conta_corrente,
            'ativo' => (bool) $row->ativo,
            'tem_cert' => filled($row->cert_pem_cipher) && filled($row->key_pem_cipher),
        ];
    }

    /**
     * @param  array{
     *   conta_corrente?: ?string,
     *   client_id?: ?string,
     *   client_secret?: ?string,
     *   cert_pem?: ?string,
     *   key_pem?: ?string,
     *   ambiente?: string,
     *   webhook_secret?: ?string,
     *   ativo?: bool
     * }  $data
     */
    public function salvar(array $data): LicencaIntegracaoInter
    {
        $row = $this->singleton();
        if (array_key_exists('conta_corrente', $data)) {
            $row->conta_corrente = $data['conta_corrente'] !== null
                ? mb_substr(trim((string) $data['conta_corrente']), 0, 32)
                : null;
        }
        if (! empty($data['client_id'])) {
            $row->client_id_cipher = Crypt::encryptString((string) $data['client_id']);
        }
        if (! empty($data['client_secret'])) {
            $row->client_secret_cipher = Crypt::encryptString((string) $data['client_secret']);
        }
        if (! empty($data['cert_pem'])) {
            $row->cert_pem_cipher = Crypt::encryptString((string) $data['cert_pem']);
        }
        if (! empty($data['key_pem'])) {
            $row->key_pem_cipher = Crypt::encryptString((string) $data['key_pem']);
        }
        if (! empty($data['webhook_secret'])) {
            $row->webhook_secret_cipher = Crypt::encryptString((string) $data['webhook_secret']);
        }
        if (! empty($data['ambiente'])) {
            $amb = strtoupper(trim((string) $data['ambiente']));
            $row->ambiente = in_array($amb, ['SANDBOX', 'PROD', 'PRODUCTION'], true)
                ? ($amb === 'PRODUCTION' ? 'PROD' : $amb)
                : 'SANDBOX';
        }
        if (array_key_exists('ativo', $data)) {
            $row->ativo = (bool) $data['ativo'];
        }
        $row->save();

        return $row->fresh() ?? $row;
    }

    public function plainClientId(): ?string
    {
        return $this->decrypt($this->singleton()->client_id_cipher);
    }

    public function plainClientSecret(): ?string
    {
        return $this->decrypt($this->singleton()->client_secret_cipher);
    }

    public function plainCertPem(): ?string
    {
        return $this->decrypt($this->singleton()->cert_pem_cipher);
    }

    public function plainKeyPem(): ?string
    {
        return $this->decrypt($this->singleton()->key_pem_cipher);
    }

    public function plainWebhookSecret(): ?string
    {
        return $this->decrypt($this->singleton()->webhook_secret_cipher);
    }

    private function decrypt(?string $cipher): ?string
    {
        if (! filled($cipher)) {
            return null;
        }
        try {
            return Crypt::decryptString((string) $cipher);
        } catch (\Throwable) {
            return null;
        }
    }
}
