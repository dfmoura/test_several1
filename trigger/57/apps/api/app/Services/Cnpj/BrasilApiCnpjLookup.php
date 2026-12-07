<?php

namespace App\Services\Cnpj;

use App\Support\CnaeLista;
use App\Support\Cnpj;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Consulta CNPJ via BrasilAPI preservando subníveis (CNAEs secundários, QSA, etc.).
 * Aliases do literp são acrescentados sem descartar o payload original.
 */
final class BrasilApiCnpjLookup implements CnpjLookupPort
{
    public function lookup(string $cnpjDigits): array
    {
        $cnpj = Cnpj::onlyDigits($cnpjDigits);
        if (! Cnpj::isValid($cnpj)) {
            throw new RuntimeException('CNPJ inválido.');
        }

        $ttl = max(300, (int) config('literp.cnpj_cache_ttl_sec', 86400));

        return Cache::remember('literp:cnpj:'.$cnpj, $ttl, function () use ($cnpj) {
            $base = rtrim((string) config('literp.brasilapi_base'), '/');
            $response = Http::timeout(8)
                ->acceptJson()
                ->get("{$base}/cnpj/v1/{$cnpj}");

            if ($response->status() === 404) {
                throw new RuntimeException('CNPJ não encontrado na API free.');
            }

            if (! $response->successful()) {
                throw new RuntimeException('Falha ao consultar CNPJ (API free indisponível).');
            }

            $data = $response->json();
            if (! is_array($data)) {
                throw new RuntimeException('Resposta inválida da API CNPJ.');
            }

            return $this->normalize($cnpj, $data);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalize(string $cnpj, array $payload): array
    {
        $mei = filter_var($payload['opcao_pelo_mei'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $simples = filter_var($payload['opcao_pelo_simples'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // CRT NF-e: 1 Simples · 3 Normal · 4 MEI (evita rejeição SEFAZ 738).
        $crtSugerido = $mei ? 4 : ($simples ? 1 : 3);

        $regime = null;
        if ($mei) {
            $regime = 'MEI';
        } elseif ($simples) {
            $regime = 'SIMPLES_NACIONAL';
        }

        $cnae = CnaeLista::normalizePrincipal(
            $payload['cnae_fiscal'] ?? ($payload['cnae'] ?? null)
        );

        $ibge = isset($payload['codigo_municipio_ibge'])
            ? (string) $payload['codigo_municipio_ibge']
            : (isset($payload['codigo_municipio']) ? (string) $payload['codigo_municipio'] : null);

        $telefone = $payload['ddd_telefone_1'] ?? ($payload['telefone'] ?? null);
        if (is_string($telefone)) {
            $telefone = Cnpj::onlyDigits($telefone) ?: null;
        }

        $qsa = $payload['qsa'] ?? [];
        if (! is_array($qsa)) {
            $qsa = [];
        }

        $cnaesSec = CnaeLista::normalizeSecundarios($payload['cnaes_secundarios'] ?? null);

        // Preserva payload original + aliases do literp (padrão trigger/43).
        return array_merge($payload, [
            'cnpj' => $cnpj,
            'razao_social' => (string) ($payload['razao_social'] ?? $payload['nome'] ?? ''),
            'nome_fantasia' => (string) ($payload['nome_fantasia'] ?? ''),
            'cnae' => $cnae,
            'cnae_descricao' => isset($payload['cnae_fiscal_descricao'])
                ? (string) $payload['cnae_fiscal_descricao']
                : (isset($payload['cnae_descricao']) ? (string) $payload['cnae_descricao'] : null),
            'cnaes_secundarios' => $cnaesSec,
            'qsa' => array_values($qsa),
            'email' => $payload['email'] ?? null,
            'telefone' => $telefone,
            'cep' => Cnpj::onlyDigits((string) ($payload['cep'] ?? '')) ?: null,
            'logradouro' => $payload['logradouro'] ?? null,
            'numero' => isset($payload['numero']) ? (string) $payload['numero'] : null,
            'complemento' => $payload['complemento'] ?? null,
            'bairro' => $payload['bairro'] ?? null,
            'municipio' => $payload['municipio'] ?? null,
            'municipio_ibge' => $ibge,
            'ibge' => $ibge,
            'uf' => isset($payload['uf']) ? strtoupper((string) $payload['uf']) : null,
            'crt_sugerido' => $crtSugerido,
            'opcao_pelo_mei' => $mei,
            'opcao_pelo_simples' => $simples,
            'regime_sugerido' => $regime,
            'situacao_rfb' => $payload['descricao_situacao_cadastral'] ?? null,
            'fonte' => 'brasilapi',
        ]);
    }
}
