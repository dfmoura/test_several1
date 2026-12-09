<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Services\Cadastros\CondicaoPagamentoSugestaoService;
use App\Services\Cadastros\DepartamentoService;
use App\Services\Cadastros\FatorConversaoSugeridor;
use App\Services\Cadastros\NaturezaGerencialService;
use App\Services\Cadastros\ProdutoGrupoService;
use App\Services\Consulta\BrasilApiClient;
use App\Services\Consulta\FiscalCatalogService;
use App\Services\Consulta\GeoEnderecoService;
use App\Services\Consulta\OpenRouteServiceClient;
use App\Services\Financeiro\CondicaoPagamentoParser;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsultaController extends Controller
{
    public function __construct(
        private readonly BrasilApiClient $brasilApiClient,
        private readonly OpenRouteServiceClient $openRouteServiceClient,
        private readonly GeoEnderecoService $geoEnderecoService,
        private readonly FiscalCatalogService $fiscalCatalogService,
        private readonly ProdutoGrupoService $produtoGrupoService,
        private readonly NaturezaGerencialService $naturezaGerencialService,
        private readonly DepartamentoService $departamentoService,
        private readonly CondicaoPagamentoSugestaoService $condicaoPagamentoSugestaoService,
    ) {}

    public function cnpj(string $cnpj): JsonResponse
    {
        try {
            return response()->json(['data' => $this->brasilApiClient->getCnpj($cnpj)]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RequestException $e) {
            return response()->json(['message' => 'Consulta CNPJ indisponível.'], $e->response?->status() ?? 502);
        }
    }

    public function cep(Request $request, string $cep): JsonResponse
    {
        try {
            $data = $this->brasilApiClient->getCep($cep);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $status = (int) $e->getCode() === 502 ? 502 : 422;

            return response()->json(['message' => $e->getMessage()], $status);
        } catch (RequestException $e) {
            return response()->json(['message' => 'Consulta CEP indisponível.'], $e->response?->status() ?? 502);
        }

        $wantRota = $request->boolean('rota');
        $wantGeo = $request->boolean('geo') || $wantRota;

        if ($wantGeo) {
            try {
                $geo = $this->brasilApiClient->getCepGeo($cep);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            $data['latitude'] = $geo['latitude'];
            $data['longitude'] = $geo['longitude'];
            $data['geo_fonte'] = $geo['fonte'];
            $data['geo_cache'] = $geo['cache_hit'];
            if ($geo['sem_ponto']) {
                $data['geo_sem_ponto'] = true;
            }
            if ($geo['erro'] !== null) {
                $data['geo_erro'] = $geo['erro'];
            }
        }

        if ($wantRota) {
            $empresa = app('empresa');
            if (! $empresa instanceof Empresa) {
                abort(400, 'Empresa não selecionada.');
            }
            $data = $this->enrichRotaCarro($data, $empresa, $cep);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Geocodifica endereço: Nominatim (rua) → BrasilAPI CEP v2.
     * Parceiro (ponto B) e origem da EMP (ponto A) usam a mesma cadeia.
     * Não inventa centroide como se fosse a planta.
     */
    public function geoEndereco(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'logradouro' => ['nullable', 'string', 'max:180'],
            'numero' => ['nullable', 'string', 'max:30'],
            'municipio' => ['nullable', 'string', 'max:80'],
            'uf' => ['nullable', 'string', 'max:2'],
            'cep' => ['nullable', 'string', 'max:9'],
        ]);

        $geo = $this->geoEnderecoService->resolver(
            (string) ($validated['logradouro'] ?? ''),
            (string) ($validated['numero'] ?? ''),
            (string) ($validated['municipio'] ?? ''),
            (string) ($validated['uf'] ?? ''),
            (string) ($validated['cep'] ?? ''),
        );

        return response()->json(['data' => $geo]);
    }

    /**
     * Km de carro: origem operacional da EMP (A) → lat/lng do destino (B).
     * Não usa CEP. Não inventa linha reta. Não altera B.
     */
    public function rota(Request $request): JsonResponse
    {
        $empresa = app('empresa');
        if (! $empresa instanceof Empresa) {
            abort(400, 'Empresa não selecionada.');
        }

        $validated = $request->validate([
            'lat' => array_merge(['required'], \App\Support\PadraoDecimal::coordinateRules('latitude')),
            'lng' => array_merge(['required'], \App\Support\PadraoDecimal::coordinateRules('longitude')),
        ]);

        $data = $this->enrichRotaCarro(
            [
                'latitude' => $validated['lat'],
                'longitude' => $validated['lng'],
            ],
            $empresa,
            null,
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Passo 2 da BL-056: só calcula km se B (lat/lng) ok. Falha de rota não apaga B.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function enrichRotaCarro(array $data, Empresa $empresa, ?string $cepConsultado = null): array
    {
        $data['distancia_km'] = null;
        $data['distancia_fonte'] = null;
        $data['distancia_cache'] = false;
        $data['distancia_atribuicao'] = OpenRouteServiceClient::ATRIBUICAO;
        $data['origem_latitude'] = $empresa->origem_latitude;
        $data['origem_longitude'] = $empresa->origem_longitude;

        $latB = $data['latitude'] ?? null;
        $lngB = $data['longitude'] ?? null;
        if ($latB === null || $latB === '' || $lngB === null || $lngB === '') {
            $data['distancia_erro'] = ! empty($data['geo_sem_ponto']) ? 'sem_ponto' : ($data['geo_erro'] ?? 'sem_destino');

            return $data;
        }

        if (! $this->openRouteServiceClient->empresaTemOrigem($empresa)) {
            $data['distancia_erro'] = 'sem_origem';

            return $data;
        }

        $rota = $this->openRouteServiceClient->drivingCarKm(
            (string) $empresa->origem_latitude,
            (string) $empresa->origem_longitude,
            (string) $latB,
            (string) $lngB,
        );

        $data['distancia_km'] = $rota['distancia_km'];
        $data['distancia_fonte'] = $rota['fonte'];
        $data['distancia_cache'] = $rota['cache_hit'];
        $data['distancia_atribuicao'] = $rota['atribuicao'];
        if ($rota['erro'] !== null) {
            $data['distancia_erro'] = $rota['erro'];
        }

        // Só no fluxo CEP: dois CEPs no mesmo centroide não são 0 km.
        // Com lat/lng explícitos (A da EMP × B do parceiro), o ponto é o que está gravado.
        if ($cepConsultado !== null
            && ($rota['fonte'] ?? null) === OpenRouteServiceClient::FONTE_MESMO_PONTO
            && $this->cepsDistintos($empresa->cep, $cepConsultado)) {
            $data['distancia_km'] = null;
            $data['distancia_fonte'] = null;
            $data['distancia_erro'] = 'geo_impreciso';
        }

        return $data;
    }

    private function cepsDistintos(mixed $cepA, mixed $cepB): bool
    {
        $a = preg_replace('/\D/', '', (string) $cepA) ?? '';
        $b = preg_replace('/\D/', '', (string) $cepB) ?? '';

        return strlen($a) === 8 && strlen($b) === 8 && $a !== $b;
    }

    public function bancos(): JsonResponse
    {
        try {
            return response()->json(['data' => $this->brasilApiClient->getBanks()]);
        } catch (RequestException $e) {
            return response()->json(['message' => 'Consulta de bancos indisponível.'], $e->response?->status() ?? 502);
        }
    }

    public function ncm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $data = $this->fiscalCatalogService->searchNcm(
            $validated['q'] ?? null,
            (int) ($validated['limit'] ?? 20)
        );

        return response()->json(['data' => $data]);
    }

    public function cest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'ncm' => ['nullable', 'string', 'max:8'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $data = $this->fiscalCatalogService->searchCest(
            $validated['q'] ?? null,
            $validated['ncm'] ?? null,
            (int) ($validated['limit'] ?? 20)
        );

        return response()->json(['data' => $data]);
    }

    public function csosn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $data = $this->fiscalCatalogService->searchCsosn(
            $validated['q'] ?? null,
            (int) ($validated['limit'] ?? 20)
        );

        return response()->json(['data' => $data]);
    }

    public function cfop(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'tipo' => ['nullable', 'string', 'in:ENTRADA,SAIDA,entrada,saida'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $tipo = isset($validated['tipo']) ? strtoupper($validated['tipo']) : null;

        $data = $this->fiscalCatalogService->searchCfop(
            $validated['q'] ?? null,
            $tipo,
            (int) ($validated['limit'] ?? 20)
        );

        return response()->json(['data' => $data]);
    }

    public function cstIcms(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->fiscalCatalogService->searchCstIcms(
                $validated['q'] ?? null,
                (int) ($validated['limit'] ?? 20)
            ),
        ]);
    }

    public function cstPisCofins(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->fiscalCatalogService->searchCstPisCofins(
                $validated['q'] ?? null,
                (int) ($validated['limit'] ?? 20)
            ),
        ]);
    }

    public function cstCbs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->fiscalCatalogService->searchCstCbs(
                $validated['q'] ?? null,
                (int) ($validated['limit'] ?? 20)
            ),
        ]);
    }

    public function cClassTrib(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->fiscalCatalogService->searchCClassTrib(
                $validated['q'] ?? null,
                (int) ($validated['limit'] ?? 20)
            ),
        ]);
    }

    public function tiposItemSped(): JsonResponse
    {
        return response()->json(['data' => $this->fiscalCatalogService->tiposItemSped()]);
    }

    public function origensMercadoria(): JsonResponse
    {
        return response()->json(['data' => $this->fiscalCatalogService->origens()]);
    }

    public function unidadesMedida(): JsonResponse
    {
        return response()->json(['data' => $this->fiscalCatalogService->unidadesMedida()]);
    }

    public function fatorConversao(Request $request, FatorConversaoSugeridor $sugeridor): JsonResponse
    {
        $validated = $request->validate([
            'de' => ['nullable', 'string', 'max:8'],
            'para' => ['nullable', 'string', 'max:8'],
            'largura_mm' => ['nullable', 'string', 'max:32'],
            'comprimento_m' => ['nullable', 'string', 'max:32'],
            'gramatura_g_m2' => ['nullable', 'string', 'max:32'],
            'qtd_por_caixa' => ['nullable', 'string', 'max:32'],
            'densidade_g_ml' => ['nullable', 'string', 'max:32'],
            'metragem_por_milheiro' => ['nullable', 'string', 'max:32'],
        ]);

        $attrs = array_filter([
            'largura_mm' => $validated['largura_mm'] ?? null,
            'comprimento_m' => $validated['comprimento_m'] ?? null,
            'gramatura_g_m2' => $validated['gramatura_g_m2'] ?? null,
            'qtd_por_caixa' => $validated['qtd_por_caixa'] ?? null,
            'densidade_g_ml' => $validated['densidade_g_ml'] ?? null,
            'metragem_por_milheiro' => $validated['metragem_por_milheiro'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        return response()->json([
            'data' => $sugeridor->sugerir(
                $validated['de'] ?? null,
                $validated['para'] ?? null,
                $attrs
            ),
        ]);
    }

    public function produtoGrupos(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'familia' => ['nullable', 'string', 'in:MP,EMB,REV,PA,SVC,FAC,MUC'],
            'natureza' => ['nullable', 'string', 'in:COMPRA,VENDA,AMBOS'],
            'todos' => ['nullable', 'boolean'],
        ]);

        $data = $this->produtoGrupoService->list(
            $validated['familia'] ?? null,
            $validated['natureza'] ?? null,
            ! ($validated['todos'] ?? false)
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Folhas ativas de naturezas gerenciais (picker futuro TIT/BX).
     * Não confundir com /consulta/produto-grupos?natureza=COMPRA|VENDA.
     */
    public function naturezasGerenciais(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'grupo' => ['nullable', 'integer', 'min:1', 'max:5'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $grupo = isset($validated['grupo']) ? (int) $validated['grupo'] : null;
        $data = $this->naturezaGerencialService
            ->folhasAtivas($grupo, $validated['q'] ?? null)
            ->map(fn ($n) => $this->naturezaGerencialService->toArray($n))
            ->values()
            ->all();

        return response()->json(['data' => $data]);
    }

    /**
     * Departamentos ativos da EMP (picker colaborador).
     * Não confundir com centro de custo (financeiro).
     */
    public function departamentos(Request $request): JsonResponse
    {
        $empresa = app('empresa');
        if (! $empresa instanceof Empresa) {
            abort(400, 'Empresa não selecionada.');
        }

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->departamentoService->consultaAtivos($empresa, $validated['q'] ?? null);

        return response()->json(['data' => $data]);
    }

    public function condicoesPagamentoSugestoes(Request $request): JsonResponse
    {
        $empresa = app('empresa');
        if (! $empresa instanceof Empresa) {
            abort(400, 'Empresa não selecionada.');
        }

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->condicaoPagamentoSugestaoService->consultaAtivos(
            $empresa,
            $validated['q'] ?? null,
        );

        return response()->json(['data' => $data]);
    }

    /**
     * Prévia das parcelas que o FAT gerará a partir do texto da condição (mesmo parser).
     */
    public function condicaoPagamentoPreview(Request $request): JsonResponse
    {
        $empresa = app('empresa');
        if (! $empresa instanceof Empresa) {
            abort(400, 'Empresa não selecionada.');
        }

        $validated = $request->validate([
            'texto' => ['nullable', 'string', 'max:64'],
        ]);

        $data = (new CondicaoPagamentoParser)->preview($validated['texto'] ?? null);

        return response()->json(['data' => $data]);
    }
}
