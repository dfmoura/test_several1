<?php

namespace App\Http\Controllers;

use App\Services\Cnpj\CnpjLookupPort;
use App\Services\Parceiros\ParceiroService;
use App\Support\Cnpj;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Ficha de fornecedor (edição/consulta). Criação canônica continua via XML de entrada (ADR-004).
 */
class FornecedorController extends Controller
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly CnpjLookupPort $cnpjLookup,
    ) {}

    public function index(): JsonResponse
    {
        $list = $this->parceiros->listarFornecedores();

        return response()->json([
            'fornecedores' => $list->map(fn ($p) => $this->toOut($p)),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->toOut($this->parceiros->obterFornecedor($id)));
    }

    public function upsert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'documento' => ['required', 'string'],
            'nome' => ['required', 'string', 'max:255'],
            'nome_fantasia' => ['nullable', 'string', 'max:255'],
            'ie' => ['nullable', 'string', 'max:30'],
            'im' => ['nullable', 'string', 'max:30'],
            'suframa' => ['nullable', 'string', 'max:20'],
            'regime' => ['nullable', 'string', 'max:30'],
            'cnae' => ['nullable', 'string', 'max:10'],
            'cnae_descricao' => ['nullable', 'string', 'max:255'],
            'cnaes_secundarios' => ['nullable', 'array'],
            'cnaes_secundarios.*.codigo' => ['required_with:cnaes_secundarios', 'string', 'max:16'],
            'cnaes_secundarios.*.descricao' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'cep' => ['nullable', 'string', 'max:9'],
            'logradouro' => ['nullable', 'string', 'max:255'],
            'numero' => ['nullable', 'string', 'max:20'],
            'complemento' => ['nullable', 'string', 'max:255'],
            'bairro' => ['nullable', 'string', 'max:255'],
            'municipio' => ['nullable', 'string', 'max:255'],
            'municipio_ibge' => ['nullable', 'string', 'max:7'],
            'uf' => ['nullable', 'string', 'size:2'],
            'ativo' => ['nullable', 'boolean'],
        ]);

        $par = $this->parceiros->upsertFornecedor($data);

        return response()->json($this->toOut($par));
    }

    public function consultarCnpj(Request $request): JsonResponse
    {
        $data = $request->validate(['cnpj' => ['required', 'string']]);
        $cnpj = Cnpj::onlyDigits($data['cnpj']);
        if (! Cnpj::isValid($cnpj)) {
            throw ValidationException::withMessages(['cnpj' => 'CNPJ inválido.']);
        }

        try {
            $lookup = $this->cnpjLookup->lookup($cnpj);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['cnpj' => $e->getMessage()]);
        } catch (Throwable) {
            throw ValidationException::withMessages(['cnpj' => 'Falha ao consultar CNPJ.']);
        }

        return response()->json([
            'dados' => [
                'documento' => $lookup['cnpj'],
                'nome' => $lookup['razao_social'],
                'nome_fantasia' => $lookup['nome_fantasia'],
                'cnae' => $lookup['cnae'] ?? null,
                'cnae_descricao' => $lookup['cnae_descricao'] ?? null,
                'cnaes_secundarios' => $lookup['cnaes_secundarios'] ?? null,
                'qsa' => $lookup['qsa'] ?? [],
                'situacao_rfb' => $lookup['situacao_rfb'] ?? null,
                'natureza_juridica' => $lookup['natureza_juridica'] ?? null,
                'porte' => $lookup['porte'] ?? null,
                'capital_social' => $lookup['capital_social'] ?? null,
                'regime_sugerido' => $lookup['regime_sugerido'] ?? null,
                'email' => $lookup['email'],
                'telefone' => $lookup['telefone'],
                'cep' => $lookup['cep'],
                'logradouro' => $lookup['logradouro'],
                'numero' => $lookup['numero'],
                'complemento' => $lookup['complemento'],
                'bairro' => $lookup['bairro'],
                'municipio' => $lookup['municipio'],
                'municipio_ibge' => $lookup['municipio_ibge'],
                'uf' => $lookup['uf'],
                'fonte' => $lookup['fonte'] ?? 'brasilapi',
            ],
        ]);
    }

    /**
     * @param  \App\Models\Parceiro  $par
     * @return array<string, mixed>
     */
    private function toOut($par): array
    {
        return [
            'id' => $par->id,
            'codigo' => $par->codigo,
            'papel' => $par->papel,
            'documento' => $par->documento,
            'nome' => $par->nome,
            'nome_fantasia' => $par->nome_fantasia,
            'ie' => $par->ie,
            'ind_ie_dest' => $par->ind_ie_dest,
            'im' => $par->im,
            'suframa' => $par->suframa,
            'regime' => $par->regime,
            'cnae' => $par->cnae,
            'cnae_descricao' => $par->cnae_descricao,
            'cnaes_secundarios' => $par->cnaes_secundarios,
            'email' => $par->email,
            'telefone' => $par->telefone,
            'cep' => $par->cep,
            'logradouro' => $par->logradouro,
            'numero' => $par->numero,
            'complemento' => $par->complemento,
            'bairro' => $par->bairro,
            'municipio' => $par->municipio,
            'municipio_ibge' => $par->municipio_ibge,
            'uf' => $par->uf,
            'ativo' => (bool) $par->ativo,
        ];
    }
}
