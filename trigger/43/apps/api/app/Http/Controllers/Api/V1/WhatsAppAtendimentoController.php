<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppConversa;
use App\Services\WhatsApp\WhatsAppAtendimentoService;
use App\Services\WhatsApp\WhatsAppGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppAtendimentoController extends Controller
{
    public function __construct(
        private readonly WhatsAppAtendimentoService $atendimento,
        private readonly WhatsAppGateway $gateway,
    ) {}

    public function webhook(Request $request): JsonResponse
    {
        $segredo = trim((string) config('erp.whatsapp_atendimento.webhook_secret', ''));
        if (strlen($segredo) < 32) {
            return response()->json(['message' => 'Atendimento WhatsApp não configurado.'], 503);
        }

        $corpo = $request->getContent();
        $ts = (string) $request->header('X-WhatsApp-Timestamp', '');
        $assinatura = (string) $request->header('X-WhatsApp-Signature', '');
        $esperada = hash_hmac('sha256', $ts.'.'.$corpo, $segredo);
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300 || ! hash_equals($esperada, $assinatura)) {
            return response()->json(['message' => 'Assinatura inválida.'], 401);
        }

        if ($this->atendimento->modo() === 'desligado') {
            return response()->json(['status' => 'desligado']);
        }

        $evento = $request->validate([
            'message_id' => ['required', 'string', 'max:120'],
            'telefone' => ['required', 'string', 'max:20'],
            'nome' => ['nullable', 'string', 'max:255'],
            'da_equipe' => ['nullable', 'boolean'],
            'tipo' => ['required', 'in:text,image,document,other'],
            'texto' => ['nullable', 'string', 'max:8000'],
            'midia_ref' => ['nullable', 'string', 'max:80'],
            'midia_mime' => ['nullable', 'string', 'max:120'],
            'midia_nome' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['status' => $this->atendimento->receber($evento)], 202);
    }

    public function painel(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('orcamento.ler'), 403);
        $empresa = app('empresa');
        $alvo = $this->atendimento->empresa();
        $modo = $this->atendimento->modo();
        $destaEmpresa = $alvo !== null && (int) $alvo->id === (int) $empresa->id;

        $conversas = $destaEmpresa
            ? WhatsAppConversa::query()
                ->where('empresa_id', $empresa->id)
                ->with('parceiro')
                ->orderByDesc('updated_at')
                ->limit(30)
                ->get()
                ->map(fn (WhatsAppConversa $c) => $this->apresentar($c))
            : [];

        $status = $destaEmpresa && $modo !== 'desligado' ? $this->gateway->status() : null;

        return response()->json(['data' => [
            'modo' => $destaEmpresa ? $modo : 'desligado',
            'conexao' => is_array($status) ? ($status['state'] ?? null) : null,
            'pode_conectar' => $destaEmpresa && $modo !== 'desligado' && (bool) $request->user()?->can('empresas.gerir'),
            'conversas' => $conversas,
        ]]);
    }

    public function conectar(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('empresas.gerir'), 403);
        $alvo = $this->atendimento->empresa();
        abort_unless($alvo !== null && (int) $alvo->id === (int) app('empresa')->id, 404);

        $res = $this->gateway->conectar();
        if ($res === null) {
            return response()->json(['message' => 'Gateway do WhatsApp indisponível.'], 502);
        }

        return response()->json(['data' => [
            'conexao' => $res['state'] ?? null,
            'qrcode' => $res['qrcode'] ?? null,
        ]]);
    }

    public function pausar(Request $request, WhatsAppConversa $conversa): JsonResponse
    {
        $this->autorizar($request, $conversa);
        $conversa->pausar('comercial');

        return response()->json(['data' => $this->apresentar($conversa->fresh('parceiro'))]);
    }

    public function retomar(Request $request, WhatsAppConversa $conversa): JsonResponse
    {
        $this->autorizar($request, $conversa);
        $conversa->retomar();

        return response()->json(['data' => $this->apresentar($conversa->fresh('parceiro'))]);
    }

    private function autorizar(Request $request, WhatsAppConversa $conversa): void
    {
        abort_unless($request->user()?->can('orcamento.escrever'), 403);
        abort_unless((int) $conversa->empresa_id === (int) app('empresa')->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function apresentar(WhatsAppConversa $c): array
    {
        return [
            'id' => $c->id,
            'whatsapp' => $c->whatsapp,
            'nome' => $c->parceiro?->razao_social ?: $c->nome_perfil,
            'passo' => $c->passo,
            'pausada' => $c->pausada(),
            'pausa_motivo' => $c->pausada() ? $c->pausa_motivo : null,
            'pausado_ate' => $c->pausada() ? $c->pausado_ate?->toIso8601String() : null,
            'ultima_mensagem_em' => $c->ultima_mensagem_em?->toIso8601String(),
        ];
    }
}
