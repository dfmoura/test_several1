<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\A1\CertificadoA1Service;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CertificadoA1Controller extends Controller
{
    public function __construct(
        private readonly CertificadoA1Service $a1,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function show(): JsonResponse
    {
        $empresa = Empresa::query()->first();

        return response()->json([
            'certificado' => $this->a1->metadados($empresa),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages([
                'empresa' => 'Cadastre a empresa antes do certificado A1.',
            ]);
        }

        $data = $request->validate([
            'arquivo' => ['required', 'file', 'max:2048'],
            'senha' => ['required', 'string', 'max:255'],
        ]);

        $out = $this->a1->armazenar(
            $request->file('arquivo'),
            $data['senha'],
            $request->user(),
            $empresa,
        );

        $this->auditoria->registrar(
            'a1.upload',
            $request->user(),
            'certificado_a1',
            null,
            after: [
                'status' => $out['status'] ?? null,
                'cnpj_certificado' => $out['cnpj_certificado'] ?? null,
                'fingerprint_sha256' => $out['fingerprint_sha256'] ?? null,
                'valido_ate' => $out['valido_ate'] ?? null,
            ],
            request: $request,
        );

        return response()->json(['certificado' => $out]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->a1->remover();
        $this->auditoria->registrar(
            'a1.remover',
            $request->user(),
            'certificado_a1',
            request: $request,
        );

        return response()->json(['ok' => true]);
    }
}
