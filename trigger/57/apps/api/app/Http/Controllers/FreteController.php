<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use App\Services\Frete\FreteCotacaoService;
use App\Services\Frete\FreteEtiquetaService;
use App\Services\Faturamento\FaturamentoService;
use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FreteController extends Controller
{
    public function __construct(
        private readonly FreteCotacaoService $cotacao,
        private readonly FreteEtiquetaService $etiquetas,
        private readonly FaturamentoService $faturamentos,
        private readonly AuditoriaService $auditoria,
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    public function cotar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parceiro_id' => ['required', 'integer', 'exists:parceiros,id'],
            'endereco_entrega_id' => ['nullable', 'integer', 'min:1'],
            'venda_id' => ['nullable', 'integer', 'min:1'],
            'n_rolos' => ['nullable', 'integer', 'min:1'],
            'volume_ids' => ['sometimes', 'array'],
            'volume_ids.*' => ['integer', 'min:1'],
            'insurance_value' => ['nullable', 'numeric', 'min:0'],
            // Override opcional da cubagem do rolo (default = literp.frete.rolo).
            'rolo_altura_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_largura_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_comprimento_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_peso_kg' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
        ]);

        return response()->json($this->cotacao->cotar($data));
    }

    /**
     * Estimativa de frete sem cliente e sem venda. Não persiste.
     */
    public function simular(Request $request): JsonResponse
    {
        $data = $request->validate([
            'destino_cep' => ['required', 'string', 'max:9'],
            'n_rolos' => ['required', 'integer', 'min:1'],
            'insurance_value' => ['nullable', 'numeric', 'min:0'],
            'rolo_altura_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_largura_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_comprimento_cm' => ['nullable', 'numeric', 'min:1', 'max:200'],
            'rolo_peso_kg' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
        ]);

        return response()->json($this->cotacao->simular($data));
    }

    /**
     * BL-041: 200 = PDF pronto (reimpressão); 202 = job enfileirado / em andamento.
     */
    public function emitirEtiqueta(Request $request, int $id): JsonResponse
    {
        $fat = $this->faturamentos->obter($id);
        $out = $this->etiquetas->solicitarParaFaturamento($fat, $request->user());
        $status = (int) ($out['http_status'] ?? 200);
        unset($out['http_status']);

        $this->auditoria->registrar(
            $status === 202 ? 'frete.etiqueta_enqueue' : 'frete.etiqueta_print',
            $request->user(),
            'faturamento',
            $fat->id,
            after: [
                'enfileirado' => (bool) ($out['enfileirado'] ?? false),
                'etiqueta_id' => $out['etiqueta_id'] ?? null,
                'status' => $out['status'] ?? null,
                'job' => $out['frete_etiqueta_job'] ?? null,
            ],
            request: $request,
        );

        return response()->json($out, $status);
    }

    /**
     * PDF lab do driver fake (ADR-017) — abre no browser em vez do SPA do SuperFrete.
     */
    public function etiquetaFakePdf(string $id): Response
    {
        if ($this->integracoes->driverSuperfrete() !== 'fake') {
            throw new NotFoundHttpException;
        }

        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $id) ?: 'fake';
        $pdf = $this->montarPdfEtiquetaFake($safe);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="etiqueta-'.$safe.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function montarPdfEtiquetaFake(string $id): string
    {
        $line1 = 'LITERP etiqueta lab (driver fake)';
        $line2 = 'ID: '.$id;
        $line3 = 'Tracking: FAKE'.strtoupper(substr(md5($id), 0, 10));
        $stream = 'BT /F1 14 Tf 36 160 Td ('.$this->pdfEscape($line1).") Tj\n"
            .'0 -22 Td /F1 12 Tf ('.$this->pdfEscape($line2).") Tj\n"
            .'0 -18 Td ('.$this->pdfEscape($line3).') Tj ET';

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 220]'
                .' /Contents 4 0 R /Resources<< /Font<< /F1 5 0 R >> >> >>',
            4 => '<< /Length '.strlen($stream)." >>stream\n{$stream}\nendstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "{$n} 0 obj{$body}endobj\n";
        }
        $xrefPos = strlen($pdf);
        // xref deve usar LF real (não a literal "\n" com aspas simples).
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= 'trailer<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    private function pdfEscape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
