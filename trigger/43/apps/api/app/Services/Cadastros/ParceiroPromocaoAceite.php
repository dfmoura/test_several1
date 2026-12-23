<?php

namespace App\Services\Cadastros;

use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\ParceiroContato;
use App\Services\Audit\AuditLogger;
use Illuminate\Validation\ValidationException;

/**
 * Promove o mesmo PAR no aceite (ou no painel de envio).
 * Não cria cadastro novo, não funde duplicata e não altera preço.
 *
 * Norma: ADR_ORC_LINK_APROVACAO (emenda 2026-12-23).
 */
class ParceiroPromocaoAceite
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{
     *   precisa: bool,
     *   tipo_pessoa: string|null,
     *   cnpj_cpf: string|null,
     *   razao_social: string|null,
     *   cep: string|null,
     *   logradouro: string|null,
     *   numero: string|null,
     *   complemento: string|null,
     *   bairro: string|null,
     *   municipio: string|null,
     *   uf: string|null
     * }
     */
    public function dtoPublico(?Parceiro $parceiro): array
    {
        $vazio = [
            'precisa' => false,
            'tipo_pessoa' => null,
            'cnpj_cpf' => null,
            'razao_social' => null,
            'cep' => null,
            'logradouro' => null,
            'numero' => null,
            'complemento' => null,
            'bairro' => null,
            'municipio' => null,
            'uf' => null,
        ];

        if ($parceiro === null || ! ParceiroProntidaoProposta::precisaCadastroNoAceite($parceiro)) {
            return $vazio;
        }

        $doc = preg_replace('/\D/', '', (string) ($parceiro->cnpj_cpf ?? '')) ?: null;
        $tipo = mb_strtoupper(trim((string) ($parceiro->tipo_pessoa ?? '')), 'UTF-8');
        if (! in_array($tipo, ['PJ', 'PF'], true)) {
            $tipo = $doc !== null && strlen($doc) === 11 ? 'PF' : 'PJ';
        }

        return [
            'precisa' => true,
            'tipo_pessoa' => $tipo,
            'cnpj_cpf' => $doc,
            'razao_social' => trim((string) $parceiro->razao_social) ?: null,
            'cep' => preg_replace('/\D/', '', (string) ($parceiro->cep ?? '')) ?: null,
            'logradouro' => $this->texto($parceiro->logradouro),
            'numero' => $this->texto($parceiro->numero),
            'complemento' => $this->texto($parceiro->complemento),
            'bairro' => $this->texto($parceiro->bairro),
            'municipio' => $this->texto($parceiro->municipio),
            'uf' => $this->texto($parceiro->uf),
        ];
    }

    /**
     * Valida e promove. Chamar dentro da transação do aceite.
     *
     * @param  array<string, mixed>  $data
     */
    public function promoverNoAceite(Orcamento $orcamento, Parceiro $parceiro, array $data): Parceiro
    {
        if ((int) $parceiro->empresa_id !== (int) $orcamento->empresa_id) {
            throw ValidationException::withMessages([
                'cadastro' => ['Cliente da proposta não encontrado.'],
            ]);
        }

        if (! ParceiroProntidaoProposta::precisaCadastroNoAceite($parceiro)) {
            return $parceiro;
        }

        $attrs = $this->normalizar($data, $parceiro);
        $this->assertDocumentoLivre($parceiro, $attrs['cnpj_cpf']);
        $this->assertUfDoOrcamento($parceiro, $attrs['uf']);

        return $this->gravarPromocao($parceiro, $attrs, $orcamento, 'ACEITE_LINK');
    }

    /**
     * Completa o cadastro pelo comercial, com o orçamento ainda editável.
     *
     * @param  array<string, mixed>  $data
     */
    public function completarPeloComercial(Orcamento $orcamento, array $data): Parceiro
    {
        if (! $orcamento->isEditavel()) {
            throw ValidationException::withMessages([
                'status' => ['Só é possível completar o cadastro com o orçamento em preparação.'],
            ]);
        }

        $parceiro = Parceiro::query()->find($orcamento->parceiro_id);
        if ($parceiro === null || (int) $parceiro->empresa_id !== (int) $orcamento->empresa_id) {
            throw ValidationException::withMessages([
                'parceiro_id' => ['Parceiro do orçamento não encontrado.'],
            ]);
        }

        $attrs = $this->normalizar($data, $parceiro);
        $this->assertDocumentoLivre($parceiro, $attrs['cnpj_cpf']);
        $this->assertUfDoOrcamento($parceiro, $attrs['uf']);

        $promovido = $this->gravarPromocao($parceiro, $attrs, $orcamento, 'COMERCIAL');
        if (trim((string) $orcamento->cliente_nome) !== trim((string) $promovido->razao_social)) {
            $orcamento->cliente_nome = $promovido->razao_social;
            $orcamento->save();
        }

        return $promovido;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizar(array $data, Parceiro $parceiro): array
    {
        $doc = preg_replace('/\D/', '', (string) ($data['cnpj_cpf'] ?? $parceiro->cnpj_cpf ?? '')) ?: '';
        $tipo = mb_strtoupper(trim((string) ($data['tipo_pessoa'] ?? '')), 'UTF-8');
        if (! in_array($tipo, ['PJ', 'PF'], true)) {
            $tipo = strlen($doc) === 11 ? 'PF' : 'PJ';
        }

        if ($tipo === 'PJ' && ! EmpresaFiscalRules::isValidCnpj($doc)) {
            throw ValidationException::withMessages([
                'cnpj_cpf' => ['Informe um CNPJ válido.'],
            ]);
        }
        if ($tipo === 'PF' && ! EmpresaFiscalRules::isValidCpf($doc)) {
            throw ValidationException::withMessages([
                'cnpj_cpf' => ['Informe um CPF válido.'],
            ]);
        }

        $razao = trim((string) ($data['razao_social'] ?? $parceiro->razao_social ?? ''));
        if ($razao === '') {
            throw ValidationException::withMessages([
                'razao_social' => ['Informe a razão social ou o nome do cliente.'],
            ]);
        }

        $endereco = [];
        foreach ([
            'logradouro' => 'o logradouro',
            'numero' => 'o número',
            'bairro' => 'o bairro',
            'municipio' => 'a cidade',
        ] as $field => $label) {
            $valor = trim((string) ($data[$field] ?? $parceiro->{$field} ?? ''));
            if ($valor === '') {
                throw ValidationException::withMessages([
                    $field => ['Informe '.$label.' do endereço.'],
                ]);
            }
            $endereco[$field] = $valor;
        }

        $uf = strtoupper(trim((string) ($data['uf'] ?? $parceiro->uf ?? '')));
        if (strlen($uf) !== 2) {
            throw ValidationException::withMessages([
                'uf' => ['Informe a UF do endereço.'],
            ]);
        }

        $cep = preg_replace('/\D/', '', (string) ($data['cep'] ?? $parceiro->cep ?? '')) ?: '';
        if (strlen($cep) !== 8) {
            throw ValidationException::withMessages([
                'cep' => ['Informe o CEP com 8 dígitos.'],
            ]);
        }

        $complemento = trim((string) ($data['complemento'] ?? $parceiro->complemento ?? ''));

        return [
            'tipo_pessoa' => $tipo,
            'cnpj_cpf' => $doc,
            'razao_social' => $razao,
            'cep' => $cep,
            'logradouro' => $endereco['logradouro'],
            'numero' => $endereco['numero'],
            'complemento' => $complemento !== '' ? $complemento : null,
            'bairro' => $endereco['bairro'],
            'municipio' => $endereco['municipio'],
            'uf' => $uf,
            'is_prospect' => false,
            'papel_cliente' => true,
        ];
    }

    private function assertDocumentoLivre(Parceiro $parceiro, string $doc): void
    {
        $existe = Parceiro::withTrashed()
            ->where('empresa_id', $parceiro->empresa_id)
            ->where('cnpj_cpf', $doc)
            ->where('id', '!=', $parceiro->id)
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages([
                'cnpj_cpf' => [
                    'Este documento já está em outro cadastro. Fale com o comercial para concluir a aprovação.',
                ],
            ]);
        }
    }

    private function assertUfDoOrcamento(Parceiro $parceiro, string $uf): void
    {
        $ufOrcada = strtoupper(trim((string) ($parceiro->uf ?? '')));
        if ($ufOrcada !== '' && $uf !== $ufOrcada) {
            throw ValidationException::withMessages([
                'uf' => [
                    'O endereço informado é de outro estado. O comercial precisa revisar a proposta antes do aceite.',
                ],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function gravarPromocao(Parceiro $parceiro, array $attrs, Orcamento $orcamento, string $origem): Parceiro
    {
        $before = $parceiro->only([
            'is_prospect', 'papel_cliente', 'tipo_pessoa', 'cnpj_cpf', 'razao_social',
            'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'municipio', 'uf',
        ]);

        $atualizado = $this->parceiros->update($parceiro, $attrs);
        $this->garantirContatoAprovador($atualizado);

        if (trim((string) $orcamento->cliente_nome) !== trim((string) $atualizado->razao_social)) {
            $orcamento->cliente_nome = $atualizado->razao_social;
            $orcamento->save();
        }

        $this->audit->log('PROMOVER_CLIENTE', 'parceiro', $atualizado->id, $before, [
            'is_prospect' => false,
            'papel_cliente' => true,
            'origem' => $origem,
            'orcamento_id' => $orcamento->id,
            'cnpj_cpf' => $atualizado->cnpj_cpf,
        ]);

        return $atualizado->fresh();
    }

    private function garantirContatoAprovador(Parceiro $parceiro): void
    {
        $parceiro->loadMissing('contatos');
        if ($parceiro->contatos->isNotEmpty()) {
            return;
        }

        $whatsapp = $parceiro->whatsapp ?: $parceiro->telefone;
        $email = trim((string) ($parceiro->email ?? '')) ?: null;
        if (! $whatsapp && ! $email) {
            return;
        }

        ParceiroContato::query()->create([
            'parceiro_id' => $parceiro->id,
            'nome' => trim((string) ($parceiro->contato_nome ?: $parceiro->razao_social)) ?: 'Contato',
            'funcao' => $parceiro->contato_funcao,
            'whatsapp' => $whatsapp,
            'telefone' => $parceiro->telefone ?: $whatsapp,
            'email' => $email,
            'principal' => true,
            'autorizado_aprovar' => true,
            'ordem' => 0,
        ]);
    }

    private function texto(mixed $value): ?string
    {
        $t = trim((string) ($value ?? ''));

        return $t === '' ? null : $t;
    }
}
