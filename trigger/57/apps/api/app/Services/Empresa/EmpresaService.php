<?php

namespace App\Services\Empresa;

use App\Models\Empresa;
use App\Services\A1\CertificadoA1Service;
use App\Services\Fiscal\SetupFiscalService;
use App\Support\CnaeLista;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EmpresaService
{
    public function __construct(
        private readonly CertificadoA1Service $a1,
        private readonly SetupFiscalService $setupFiscal,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function upsert(array $input): Empresa
    {
        $cnpj = Cnpj::onlyDigits((string) ($input['cnpj'] ?? ''));
        if (! Cnpj::isValid($cnpj)) {
            throw ValidationException::withMessages(['cnpj' => 'CNPJ inválido.']);
        }

        return DB::transaction(function () use ($input, $cnpj) {
            $existing = Empresa::query()->lockForUpdate()->first();

            if ($existing && Cnpj::onlyDigits((string) $existing->cnpj) !== $cnpj) {
                throw ValidationException::withMessages([
                    'cnpj' => 'CNPJ desta instalação é fixo ('.$existing->cnpj.'). Edite os demais campos; troca de CNPJ exige instalação nova (ADR-001).',
                ]);
            }

            if (! $existing && Empresa::query()->exists()) {
                throw ValidationException::withMessages([
                    'cnpj' => 'Somente uma empresa por sistema.',
                ]);
            }

            $payload = [
                'codigo' => $existing?->codigo ?? 'EMP-00001',
                'cnpj' => $cnpj,
                'razao_social' => trim((string) ($input['razao_social'] ?? '')),
                'nome_fantasia' => $this->nullableString($input['nome_fantasia'] ?? null),
                'crt' => isset($input['crt']) && $input['crt'] !== '' ? (int) $input['crt'] : null,
                'ie' => $this->nullableString($input['ie'] ?? null),
                'im' => $this->nullableString($input['im'] ?? null),
                'cnae' => CnaeLista::normalizePrincipal($input['cnae'] ?? null),
                'cnae_descricao' => $this->nullableString($input['cnae_descricao'] ?? null),
                'cnaes_secundarios' => array_key_exists('cnaes_secundarios', $input)
                    ? CnaeLista::normalizeSecundarios($input['cnaes_secundarios'])
                    : ($existing?->cnaes_secundarios),
                'suframa' => $this->nullableString($input['suframa'] ?? null),
                'email' => $this->nullableString($input['email'] ?? null),
                'telefone' => $this->nullableString($input['telefone'] ?? null),
                'cep' => Cnpj::onlyDigits((string) ($input['cep'] ?? '')) ?: null,
                'logradouro' => $this->nullableString($input['logradouro'] ?? null),
                'numero' => $this->nullableString($input['numero'] ?? null),
                'complemento' => $this->nullableString($input['complemento'] ?? null),
                'bairro' => $this->nullableString($input['bairro'] ?? null),
                'municipio' => $this->nullableString($input['municipio'] ?? null),
                'municipio_ibge' => $this->nullableString($input['municipio_ibge'] ?? null),
                'uf' => isset($input['uf']) ? strtoupper(substr((string) $input['uf'], 0, 2)) : null,
                'serie_nfe_default' => (int) ($input['serie_nfe_default'] ?? 1),
                'ativa' => true,
            ];

            if ($payload['razao_social'] === '') {
                throw ValidationException::withMessages(['razao_social' => 'Razão social é obrigatória.']);
            }

            if ($existing) {
                $existing->fill($payload);
                $existing->save();
                $fresh = $existing->fresh();
                $this->setupFiscal->garantirSeed($fresh);

                return $fresh;
            }

            $criada = Empresa::query()->create($payload);
            $this->setupFiscal->garantirSeed($criada);

            return $criada;
        });
    }

    /**
     * @return array{apto: bool, itens: array<string, bool>}
     */
    public function aptidao(?Empresa $empresa): array
    {
        $itens = [
            'cnpj' => (bool) ($empresa && Cnpj::isValid($empresa->cnpj)),
            'razao_social' => (bool) ($empresa && filled($empresa->razao_social)),
            'crt' => (bool) ($empresa && $empresa->crt !== null),
            'ie' => (bool) ($empresa && filled($empresa->ie)),
            'endereco' => (bool) ($empresa && filled($empresa->logradouro) && filled($empresa->cep) && filled($empresa->uf)),
            'municipio_ibge' => (bool) ($empresa && filled($empresa->municipio_ibge)),
            'email' => (bool) ($empresa && filled($empresa->email)),
            'telefone' => (bool) ($empresa && filled($empresa->telefone)),
            'serie_nfe' => (bool) ($empresa && $empresa->serie_nfe_default > 0),
            'setup_fiscal' => $this->setupFiscal->apto($empresa),
            'certificado_a1' => $this->a1->aptoOperacional($empresa),
        ];

        if ($empresa) {
            $this->setupFiscal->garantirSeed($empresa);
            $itens['setup_fiscal'] = $this->setupFiscal->apto($empresa);
        }

        $fichaOk = ! in_array(false, array_diff_key($itens, ['certificado_a1' => false]), true);

        return [
            'apto' => $fichaOk && $itens['certificado_a1'],
            'ficha_ok' => $fichaOk,
            'itens' => $itens,
            'proximo' => $this->proximoPasso($itens),
            'certificado' => $this->a1->metadados($empresa),
        ];
    }

    /**
     * @param  array<string, bool>  $itens
     */
    private function proximoPasso(array $itens): string
    {
        if (! $itens['cnpj'] || ! $itens['razao_social']) {
            return 'cadastrar_empresa';
        }
        foreach (['crt', 'ie', 'endereco', 'municipio_ibge', 'email', 'telefone', 'serie_nfe'] as $k) {
            if (! $itens[$k]) {
                return 'completar_empresa';
            }
        }
        if (! ($itens['setup_fiscal'] ?? true)) {
            return 'completar_setup_fiscal';
        }
        if (! $itens['certificado_a1']) {
            return 'certificado_a1';
        }

        return 'operar';
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }
}
