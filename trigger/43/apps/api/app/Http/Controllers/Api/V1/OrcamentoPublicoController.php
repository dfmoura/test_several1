<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Comercial\OrcamentoAprovacaoService;
use App\Services\Comercial\OrcArteModeloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Endpoints públicos do link de aprovação (sem Sanctum). */
class OrcamentoPublicoController extends Controller
{
    public function __construct(private readonly OrcamentoAprovacaoService $aprovacao) {}

    public function show(string $token): JsonResponse
    {
        $data = $this->aprovacao->propostaPublica($token);

        return response()->json(['data' => $data]);
    }

    public function arte(string $token, int $empresa, string $arquivo): StreamedResponse
    {
        return app(OrcArteModeloService::class)->streamForPropostaToken($token, $empresa, $arquivo);
    }

    public function adiantamento(string $token): JsonResponse
    {
        $data = $this->aprovacao->adiantamentoPublico($token);

        return response()->json(['data' => $data]);
    }

    public function simularPagamento(string $token): JsonResponse
    {
        $data = app(\App\Services\Financeiro\SimularPagamentoPixService::class)
            ->simularPeloToken($token);

        return response()->json(['data' => $data]);
    }

    public function complementarFiscal(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'ie' => ['nullable', 'string', 'max:32'],
            'finalidade' => ['nullable', 'string', 'max:32'],
            'email_xml' => ['nullable', 'email', 'max:160'],
        ]);

        $result = $this->aprovacao->complementarFiscalPeloLink($token, $data);

        return response()->json(['data' => $result]);
    }

    public function decidir(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'acao' => ['required', 'string', 'in:APROVAR,RECUSAR'],
            'faixa_index' => ['nullable', 'integer', 'min:0'],
            'faixas_itens' => ['nullable', 'array'],
            'faixas_itens.*.ordem' => ['required_with:faixas_itens', 'integer', 'min:1'],
            'faixas_itens.*.faixa_index' => ['required_with:faixas_itens', 'integer', 'min:0'],
            'nome_cliente' => ['nullable', 'string', 'max:160'],
            'motivo' => ['nullable', 'string', 'max:2000'],
            'cadastro' => ['nullable', 'array'],
            'cadastro.tipo_pessoa' => ['nullable', 'string', 'in:PJ,PF'],
            'cadastro.cnpj_cpf' => ['nullable', 'string', 'max:18'],
            'cadastro.razao_social' => ['nullable', 'string', 'max:255'],
            'cadastro.cep' => ['nullable', 'string', 'max:10'],
            'cadastro.logradouro' => ['nullable', 'string', 'max:255'],
            'cadastro.numero' => ['nullable', 'string', 'max:32'],
            'cadastro.complemento' => ['nullable', 'string', 'max:255'],
            'cadastro.bairro' => ['nullable', 'string', 'max:255'],
            'cadastro.municipio' => ['nullable', 'string', 'max:120'],
            'cadastro.uf' => ['nullable', 'string', 'size:2'],
        ]);

        $result = $this->aprovacao->decidirPeloLink(
            $token,
            $data,
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['data' => $result]);
    }

    public function decidirModelo(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'acao' => ['required', 'string', 'in:APROVAR,REPROVAR'],
            'item_ordem' => ['nullable', 'integer', 'min:1'],
            'modelo_ordem' => ['required', 'integer', 'min:1'],
        ]);

        $result = $this->aprovacao->decidirModeloPeloLink(
            $token,
            $data,
            $request->ip(),
            $request->userAgent(),
        );

        return response()->json(['data' => $result]);
    }
}
