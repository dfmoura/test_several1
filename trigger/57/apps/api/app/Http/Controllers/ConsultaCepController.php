<?php

namespace App\Http\Controllers;

use App\Services\Consulta\CepLookupService;
use Illuminate\Http\JsonResponse;

/**
 * Consulta CEP free (ViaCEP + BrasilAPI + OpenCEP) — padrão trigger/43 lite.
 */
class ConsultaCepController extends Controller
{
    public function __construct(
        private readonly CepLookupService $cep,
    ) {}

    public function __invoke(string $cep): JsonResponse
    {
        try {
            return response()->json([
                'data' => $this->cep->getCep($cep),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $status = (int) $e->getCode() === 502 ? 502 : 422;

            return response()->json(['message' => $e->getMessage()], $status);
        }
    }
}
