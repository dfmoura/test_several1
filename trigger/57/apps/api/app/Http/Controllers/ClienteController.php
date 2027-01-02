<?php

namespace App\Http\Controllers;

use App\Services\Cnpj\CnpjLookupPort;
use App\Services\Parceiros\EnderecoEntregaService;
use App\Services\Parceiros\ParceiroService;
use App\Support\Cnpj;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ClienteController extends Controller
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly CnpjLookupPort $cnpjLookup,
        private readonly EnderecoEntregaService $enderecosEntrega,
    ) {}

    public function adicionarEnderecoEntrega(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(EnderecoEntregaService::regras());
        $end = $this->enderecosEntrega->adicionar($this->parceiros->obterCliente($id), $data);

        return response()->json($end->toOut(), 201);
    }

    public function index(): JsonResponse
    {
        $list = $this->parceiros->listarClientes();

        return response()->json([
            'clientes' => $list->map(fn ($p) => $this->toOut($p)),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $par = $this->parceiros->obterCliente($id);

        return response()->json($this->toOut($par));
    }

    public function upsert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'documento' => ['required', 'string'],
            'nome' => ['required', 'string', 'max:255'],
            'nome_fantasia' => ['nullable', 'string', 'max:255'],
            'ie' => ['nullable', 'string', 'max:30'],
            'ind_ie_dest' => ['nullable', 'integer', Rule::in([1, 2, 9])],
            'finalidade' => ['nullable', 'string', Rule::in(ParceiroService::FINALIDADES)],
            'consumidor_final' => ['nullable', 'boolean'],
            'im' => ['nullable', 'string', 'max:30'],
            'suframa' => ['nullable', 'string', 'max:20'],
            'regime' => ['nullable', 'string', 'max:30'],
            'cnae' => ['nullable', 'string', 'max:10'],
            'cnae_descricao' => ['nullable', 'string', 'max:255'],
            'cnaes_secundarios' => ['nullable', 'array'],
            'cnaes_secundarios.*.codigo' => ['required_with:cnaes_secundarios', 'string', 'max:16'],
            'cnaes_secundarios.*.descricao' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'email_xml' => ['nullable', 'email', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'cep' => ['nullable', 'string', 'max:9'],
            'logradouro' => ['nullable', 'string', 'max:255'],
            'numero' => ['nullable', 'string', 'max:20'],
            'complemento' => ['nullable', 'string', 'max:255'],
            'bairro' => ['nullable', 'string', 'max:255'],
            'municipio' => ['nullable', 'string', 'max:255'],
            'municipio_ibge' => ['nullable', 'string', 'max:7'],
            'uf' => ['nullable', 'string', 'size:2'],
            'enderecos_entrega' => ['sometimes', 'array', 'max:'.EnderecoEntregaService::LIMITE],
            'enderecos_entrega.*.id' => ['nullable', 'integer'],
            ...EnderecoEntregaService::regras('enderecos_entrega.*.'),
        ]);

        $par = $this->parceiros->upsertCliente($data);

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
        $apt = $this->parceiros->aptidaoCliente($par);

        return [
            'id' => $par->id,
            'codigo' => $par->codigo,
            'papel' => $par->papel,
            'documento' => $par->documento,
            'nome' => $par->nome,
            'nome_fantasia' => $par->nome_fantasia,
            'ie' => $par->ie,
            'ind_ie_dest' => $par->ind_ie_dest,
            'finalidade' => $par->finalidade,
            'consumidor_final' => (bool) $par->consumidor_final,
            'im' => $par->im,
            'suframa' => $par->suframa,
            'regime' => $par->regime,
            'cnae' => $par->cnae,
            'cnae_descricao' => $par->cnae_descricao,
            'cnaes_secundarios' => $par->cnaes_secundarios,
            'email' => $par->email,
            'email_xml' => $par->email_xml,
            'telefone' => $par->telefone,
            'cep' => $par->cep,
            'logradouro' => $par->logradouro,
            'numero' => $par->numero,
            'complemento' => $par->complemento,
            'bairro' => $par->bairro,
            'municipio' => $par->municipio,
            'municipio_ibge' => $par->municipio_ibge,
            'uf' => $par->uf,
            'enderecos_entrega' => $par->enderecosEntrega->map(fn ($e) => $e->toOut())->values()->all(),
            'ativo' => $par->ativo,
            'aptidao' => $apt,
        ];
    }
}
