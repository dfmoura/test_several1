<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Cnpj\CnpjLookupPort;
use App\Services\Empresa\EmpresaService;
use App\Support\Cnpj;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EmpresaController extends Controller
{
    public function __construct(
        private readonly EmpresaService $empresas,
        private readonly CnpjLookupPort $cnpjLookup,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function show(): JsonResponse
    {
        $empresa = Empresa::query()->first();

        return response()->json([
            'empresa' => $empresa,
            'aptidao' => $this->empresas->aptidao($empresa),
        ]);
    }

    public function upsert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cnpj' => ['required', 'string'],
            'razao_social' => ['required', 'string', 'max:255'],
            'nome_fantasia' => ['nullable', 'string', 'max:255'],
            'crt' => ['nullable', 'integer', Rule::in([1, 2, 3, 4])],
            'ie' => ['nullable', 'string', 'max:30'],
            'im' => ['nullable', 'string', 'max:30'],
            'cnae' => ['nullable', 'string', 'max:10'],
            'cnae_descricao' => ['nullable', 'string', 'max:255'],
            'cnaes_secundarios' => ['nullable', 'array'],
            'cnaes_secundarios.*.codigo' => ['required_with:cnaes_secundarios', 'string', 'max:16'],
            'cnaes_secundarios.*.descricao' => ['nullable', 'string', 'max:255'],
            'suframa' => ['nullable', 'string', 'max:20'],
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
            'serie_nfe_default' => ['nullable', 'integer', 'min:1', 'max:999'],
        ]);

        $antes = Empresa::query()->first();
        $before = $antes ? $antes->only(['cnpj', 'razao_social', 'crt', 'ie']) : null;
        $empresa = $this->empresas->upsert($data);
        $this->auditoria->registrar(
            'empresa.upsert',
            $request->user(),
            'empresa',
            $empresa->id,
            $before,
            $empresa->only(['cnpj', 'razao_social', 'crt', 'ie']),
            request: $request,
        );

        return response()->json([
            'empresa' => $empresa,
            'aptidao' => $this->empresas->aptidao($empresa),
        ]);
    }

    public function consultarCnpj(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cnpj' => ['required', 'string'],
        ]);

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

        return response()->json(['dados' => $lookup]);
    }

    public function aptidao(): JsonResponse
    {
        $empresa = Empresa::query()->first();

        return response()->json($this->empresas->aptidao($empresa));
    }
}
