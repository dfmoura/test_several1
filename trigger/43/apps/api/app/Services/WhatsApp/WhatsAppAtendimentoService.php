<?php

namespace App\Services\WhatsApp;

use App\Jobs\ProcessarMensagemWhatsAppJob;
use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\WhatsAppConversa;
use App\Models\WhatsAppMensagem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recebe mensagens do gateway, conduz o atendimento e grava o pré-orçamento.
 */
class WhatsAppAtendimentoService
{
    private const MIDIAS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    private const MAX_ARTE = 8 * 1024 * 1024;

    public function __construct(
        private readonly WhatsAppGateway $gateway,
        private readonly WhatsAppRoteiro $roteiro,
        private readonly WhatsAppIa $ia,
        private readonly WhatsAppParceiroService $parceiros,
        private readonly PreOrcamentoService $preOrcamentos,
    ) {}

    public function modo(): string
    {
        $modo = strtolower(trim((string) config('erp.whatsapp_atendimento.modo', 'desligado')));

        return in_array($modo, ['teste', 'ativo'], true) ? $modo : 'desligado';
    }

    public function empresa(): ?Empresa
    {
        $codigo = trim((string) config('erp.whatsapp_atendimento.empresa_codigo', ''));

        return $codigo === '' ? null : Empresa::query()->where('codigo', $codigo)->first();
    }

    public function permitido(string $whatsapp): bool
    {
        $modo = $this->modo();
        if ($modo === 'desligado' || strlen($whatsapp) < 10 || strlen($whatsapp) > 11) {
            return false;
        }
        if (in_array($whatsapp, $this->lista('numeros_ignorados'), true)) {
            return false;
        }

        return $modo === 'ativo' || in_array($whatsapp, $this->lista('numeros_teste'), true);
    }

    /**
     * Grava a mensagem e enfileira. Rápido: roda dentro do webhook.
     *
     * @param  array<string, mixed>  $evento
     */
    public function receber(array $evento): string
    {
        $destino = WhatsAppTexto::digitos((string) ($evento['telefone'] ?? ''));
        $whatsapp = WhatsAppParceiroService::telefone($destino);
        if (! $this->permitido($whatsapp)) {
            return 'ignorada';
        }
        $empresa = $this->empresa();
        if ($empresa === null) {
            Log::warning('whatsapp.empresa_ausente');

            return 'ignorada';
        }

        $messageId = (string) $evento['message_id'];
        if (WhatsAppMensagem::query()->where('empresa_id', $empresa->id)->where('message_id', $messageId)->exists()) {
            return 'duplicada';
        }

        $equipe = (bool) ($evento['da_equipe'] ?? false);
        $conversa = WhatsAppConversa::query()->firstOrCreate(
            ['empresa_id' => $empresa->id, 'whatsapp' => $whatsapp],
            ['destino' => $destino, 'sessao' => (string) Str::uuid(), 'passo' => 'inicio', 'estado' => []],
        );
        if (! $equipe) {
            $conversa->destino = $destino;
            $nome = trim((string) ($evento['nome'] ?? ''));
            if ($nome !== '') {
                $conversa->nome_perfil = mb_substr($nome, 0, 180);
            }
        }

        try {
            $msg = WhatsAppMensagem::query()->create([
                'empresa_id' => $empresa->id,
                'conversa_id' => $conversa->id,
                'sessao' => $conversa->sessao,
                'message_id' => $messageId,
                'autor' => $equipe ? WhatsAppMensagem::AUTOR_EQUIPE : WhatsAppMensagem::AUTOR_CLIENTE,
                'tipo' => (string) ($evento['tipo'] ?? 'text'),
                'texto' => mb_substr((string) ($evento['texto'] ?? ''), 0, 4000),
                'midia_ref' => $evento['midia_ref'] ?? null,
                'midia_mime' => isset($evento['midia_mime']) ? mb_substr((string) $evento['midia_mime'], 0, 80) : null,
                'midia_nome' => isset($evento['midia_nome']) ? mb_substr((string) $evento['midia_nome'], 0, 180) : null,
                'status' => $equipe ? 'OK' : 'PENDENTE',
            ]);
        } catch (UniqueConstraintViolationException) {
            return 'duplicada';
        }

        if ($equipe) {
            $conversa->ultima_mensagem_em = now();
            $conversa->pausar('equipe');

            return 'pausada';
        }

        $conversa->save();
        ProcessarMensagemWhatsAppJob::dispatch($msg->id);

        return 'recebida';
    }

    public function processar(int $mensagemId): void
    {
        $msg = WhatsAppMensagem::query()->find($mensagemId);
        if ($msg === null || $msg->status !== 'PENDENTE') {
            return;
        }

        $lock = Cache::lock('whatsapp-conversa-'.$msg->conversa_id, 85);
        try {
            $lock->block(30);
        } catch (Throwable) {
            ProcessarMensagemWhatsAppJob::dispatch($mensagemId)->delay(now()->addSeconds(5));

            return;
        }

        try {
            $msg->refresh();
            if ($msg->status !== 'PENDENTE') {
                return;
            }
            $this->atender($msg);
            $msg->update(['status' => 'OK']);
        } catch (Throwable $e) {
            Log::error('whatsapp.atendimento_falhou', ['mensagem_id' => $msg->id, 'erro' => $e->getMessage()]);
            $msg->update(['status' => 'ERRO', 'erro' => mb_substr($e->getMessage(), 0, 255)]);
            $conversa = $msg->conversa()->first();
            if ($conversa !== null && ! $conversa->pausada()) {
                $conversa->pausar('erro');
                $this->responder($conversa, 'Tive um problema para continuar por aqui. Alguém da nossa equipe vai falar com você.', $msg);
            }
        } finally {
            $lock->release();
        }
    }

    private function atender(WhatsAppMensagem $msg): void
    {
        $conversa = $msg->conversa()->firstOrFail();
        $empresa = Empresa::query()->findOrFail($msg->empresa_id);
        $anterior = $conversa->ultima_mensagem_em;
        $conversa->ultima_mensagem_em = now();

        if ($conversa->pausada() || ! $this->permitido($conversa->whatsapp)) {
            $conversa->save();

            return;
        }

        // Mensagem antiga demais (fila parada) não recebe resposta atrasada.
        if ($msg->created_at !== null && $msg->created_at->lt(now()->subMinutes(30))) {
            $conversa->save();

            return;
        }

        $expirou = $anterior !== null && $anterior->lt(now()->subHours(24));
        if ($conversa->pausado_ate !== null || $expirou) {
            $this->novaSessao($conversa);
        } elseif ($conversa->passo === 'concluido') {
            if ($anterior !== null && $anterior->gt(now()->subHours(2))) {
                $conversa->pausar('pos_pedido');

                return;
            }
            $this->novaSessao($conversa);
        }
        if ($msg->sessao !== $conversa->sessao) {
            $msg->update(['sessao' => $conversa->sessao]);
        }

        $texto = trim((string) $msg->texto);
        $arte = null;
        if (in_array($msg->tipo, ['image', 'document'], true)) {
            $arte = $this->guardarArte($conversa, $msg);
            if ($arte === null) {
                $conversa->save();
                $this->responder($conversa, 'Não consegui abrir esse arquivo. Pode enviar a arte em JPG, PNG ou PDF de até 8 MB?', $msg);

                return;
            }
        } elseif ($msg->tipo !== 'text' || $texto === '') {
            $conversa->save();
            if ($conversa->passo !== 'inicio') {
                $this->responder($conversa, 'Por aqui eu consigo ler só mensagens escritas e arquivos de arte. Pode escrever, por favor?', $msg);
            }

            return;
        }

        $interpretacao = $this->precisaIa($conversa->passo, $texto) ? $this->ia->interpretar($texto, $conversa->passo) : [];
        $r = $this->roteiro->avancar($empresa, $conversa, $texto, $arte, $interpretacao);

        $artesAntes = $this->artesTemporarias(is_array($conversa->estado) ? $conversa->estado : []);
        $conversa->passo = $r['passo'];
        $conversa->estado = $r['estado'];
        $resposta = $r['resposta'];

        if ($r['gravar']) {
            $resposta = $this->gravar($empresa, $conversa);
            $conversa->passo = 'concluido';
        }

        if ($r['humano']) {
            $conversa->pausar(! empty($r['estado']['silencioso']) ? 'contato_interno' : 'cliente_pediu');
        } else {
            $conversa->save();
        }

        if (! $r['gravar']) {
            $artesDepois = $this->artesTemporarias(is_array($conversa->estado) ? $conversa->estado : []);
            foreach (array_diff($artesAntes, $artesDepois) as $path) {
                Storage::disk('local')->delete($path);
            }
        }

        if ($resposta === null) {
            return;
        }

        if (! in_array($conversa->passo, ['confirmar', 'menu_existente', 'escolher_repeticao', 'escolher_parceiro', 'confirma_cnpj'], true)) {
            $resposta = $this->ia->redigir($resposta, $texto, (string) ($empresa->nome_fantasia ?: $empresa->razao_social));
        }
        if (($r['humano'] || $r['gravar']) && $this->foraDoHorario()) {
            $resposta .= ' Estamos fora do horário de atendimento e retornamos no próximo dia útil.';
        }

        // A equipe pode ter respondido pelo celular enquanto a resposta era montada.
        if (! $r['humano'] && WhatsAppConversa::query()->find($conversa->id)?->pausada()) {
            return;
        }

        $this->responder($conversa, $resposta, $msg);
    }

    private function gravar(Empresa $empresa, WhatsAppConversa $conversa): string
    {
        $e = $conversa->estado ?? [];
        $cadastro = array_filter([
            'nome' => $e['razao_social'] ?? $e['contato_nome'] ?? null,
            'razao_social' => $e['razao_social'] ?? null,
            'cnpj_cpf' => $e['cnpj_cpf'] ?? null,
            'contato_nome' => $e['contato_nome'] ?? null,
            'email' => $e['email'] ?? null,
            'cep' => $e['cep'] ?? null,
            'logradouro' => $e['logradouro'] ?? null,
            'numero' => $e['numero'] ?? null,
            'complemento' => $e['complemento'] ?? null,
            'bairro' => $e['bairro'] ?? null,
            'municipio' => $e['municipio'] ?? null,
            'uf' => $e['uf'] ?? null,
            'ibge' => $e['ibge'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $pendencias = ['faca', 'papel', 'cores', 'acabamento', 'tubete', 'maquina', 'colunas', 'saida_etiqueta'];
        $parceiroId = $e['parceiro']['id'] ?? null;
        if (! empty($e['documento_conflito'])) {
            $pendencias[] = 'conferir cadastro: documento já usado em '.$e['documento_conflito'];
        }

        $historico = WhatsAppMensagem::query()
            ->where('conversa_id', $conversa->id)
            ->where('sessao', $conversa->sessao)
            ->orderBy('id')
            ->limit(120)
            ->get()
            ->map(fn (WhatsAppMensagem $m) => [
                'papel' => $m->autor,
                'texto' => trim((string) $m->texto) !== '' ? $m->texto : '['.$m->tipo.']',
            ])
            ->all();

        $itens = is_array($e['itens'] ?? null) ? $e['itens'] : [];
        $arte = $e['arte'] ?? null;
        $pre = DB::transaction(function () use ($empresa, $conversa, $e, $cadastro, $pendencias, $parceiroId, $historico, $arte, $itens) {
            if ($parceiroId !== null) {
                $parceiro = Parceiro::query()->where('empresa_id', $empresa->id)->find($parceiroId);
                if ($parceiro !== null && $cadastro !== []) {
                    $this->parceiros->completarExistente($parceiro, $cadastro, $conversa->whatsapp);
                }
                $parceiroId = $parceiro?->id;
            } elseif (empty($e['documento_conflito'])) {
                $res = $this->parceiros->gravar($empresa, $cadastro + ['whatsapp' => $conversa->whatsapp]);
                if (! empty($res['conflito'])) {
                    $pendencias[] = 'conferir cadastro';
                } else {
                    $parceiroId = $res['parceiro']['id'];
                }
            }

            $pre = $this->preOrcamentos->abrir($empresa, [
                'conversa_ref' => $conversa->sessao,
                'parceiro_id' => $parceiroId,
                'whatsapp' => $conversa->whatsapp,
                'contato_nome' => $e['contato_nome'] ?? $e['parceiro']['contato_nome'] ?? $conversa->nome_perfil,
                'uso_etiqueta' => $e['uso_etiqueta'] ?? null,
                'tamanho_texto' => $e['tamanho_texto'] ?? null,
                'largura_mm' => $e['largura_mm'] ?? null,
                'altura_mm' => $e['altura_mm'] ?? null,
                'quantidade' => $e['quantidade'] ?? null,
                'quantidade_unidade' => $e['quantidade_unidade'] ?? null,
                'quantidade_texto' => $e['quantidade_texto'] ?? null,
                'material' => $e['material'] ?? null,
                'cores' => $e['cores'] ?? null,
                'acabamento' => array_key_exists('acabamento', $e) ? $e['acabamento'] : null,
                'acabamento_texto' => $e['acabamento_texto'] ?? null,
                'quantidade_rolos' => $e['quantidade_rolos'] ?? null,
                'arte_link' => $e['arte_link'] ?? null,
                'arte_origem' => $arte['path'] ?? null,
                'arte_mime' => $arte['mime'] ?? null,
                'arte_nome' => $arte['nome'] ?? null,
                'itens' => $itens,
                'pendencias' => $pendencias,
                'cadastro_snapshot' => $cadastro,
                'conversa_snapshot' => $historico,
            ]);
            $conversa->parceiro_id = $parceiroId;

            return $pre;
        });

        foreach ($this->artesTemporarias($e) as $path) {
            Storage::disk('local')->delete($path);
        }
        $conversa->estado = ['pre_orcamento' => $pre->codigo];

        return "Pedido {$pre->codigo} registrado! A nossa equipe vai preparar a proposta e enviar o link por aqui.";
    }

    private function responder(WhatsAppConversa $conversa, string $texto, WhatsAppMensagem $origem): void
    {
        $limite = max(1, (int) config('erp.whatsapp_atendimento.respostas_por_minuto', 60));
        $recentes = WhatsAppMensagem::query()
            ->where('conversa_id', $conversa->id)
            ->where('autor', WhatsAppMensagem::AUTOR_ATENDIMENTO)
            ->where('created_at', '>=', now()->subMinute())
            ->count();
        if ($recentes >= $limite) {
            Log::warning('whatsapp.limite_respostas', ['conversa_id' => $conversa->id]);
            $conversa->pausar('limite');

            return;
        }

        $id = 'atd-'.$origem->id;
        $enviada = WhatsAppMensagem::query()->firstOrCreate(
            ['empresa_id' => $conversa->empresa_id, 'message_id' => $id],
            [
                'conversa_id' => $conversa->id,
                'sessao' => $conversa->sessao,
                'autor' => WhatsAppMensagem::AUTOR_ATENDIMENTO,
                'tipo' => 'text',
                'texto' => $texto,
                'status' => 'ENVIANDO',
            ],
        );
        if (! $enviada->wasRecentlyCreated) {
            return;
        }
        $ok = $this->gateway->enviarTexto($conversa->destino, $texto, $id);
        $enviada->update(['status' => $ok ? 'OK' : 'ERRO']);
    }

    /**
     * @return array{path: string, mime: string, nome: string}|null
     */
    private function guardarArte(WhatsAppConversa $conversa, WhatsAppMensagem $msg): ?array
    {
        if (! $msg->midia_ref) {
            return null;
        }
        $bin = $this->gateway->baixarMidia($msg->midia_ref);
        if ($bin === null || strlen($bin) > self::MAX_ARTE) {
            return null;
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bin);
        $ext = self::MIDIAS[$mime] ?? null;
        if ($ext === null) {
            return null;
        }
        $path = 'whatsapp-artes/'.$conversa->empresa_id.'/'.$conversa->sessao.'-'.$msg->id.'.'.$ext;
        Storage::disk('local')->put($path, $bin);

        $antiga = $conversa->estado['arte']['path'] ?? null;
        if (is_string($antiga) && $antiga !== $path && ! $this->arteJaFechada($conversa->estado ?? [], $antiga)) {
            Storage::disk('local')->delete($antiga);
        }

        return ['path' => $path, 'mime' => $mime, 'nome' => $msg->midia_nome ?: 'arte.'.$ext];
    }

    /**
     * @param  array<string, mixed>  $estado
     * @return list<string>
     */
    private function artesTemporarias(array $estado): array
    {
        $paths = [];
        $atual = $estado['arte']['path'] ?? null;
        if (is_string($atual) && $atual !== '') {
            $paths[] = $atual;
        }
        foreach (['modelos', 'itens'] as $grupo) {
            $lista = $estado[$grupo] ?? [];
            if ($grupo === 'itens') {
                $modelos = [];
                foreach (is_array($lista) ? $lista : [] as $item) {
                    foreach (($item['modelos'] ?? []) as $modelo) {
                        $modelos[] = $modelo;
                    }
                }
                $lista = $modelos;
            }
            foreach (is_array($lista) ? $lista : [] as $modelo) {
                $path = $modelo['arte_origem'] ?? null;
                if (is_string($path) && $path !== '') {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param  array<string, mixed>  $estado
     */
    private function arteJaFechada(array $estado, string $path): bool
    {
        $fechadas = $this->artesTemporarias($estado);
        $atual = $estado['arte']['path'] ?? null;
        if (is_string($atual)) {
            $fechadas = array_values(array_filter($fechadas, fn (string $item) => $item !== $atual));
        }

        return in_array($path, $fechadas, true);
    }

    private function novaSessao(WhatsAppConversa $conversa): void
    {
        foreach ($this->artesTemporarias(is_array($conversa->estado) ? $conversa->estado : []) as $path) {
            Storage::disk('local')->delete($path);
        }
        $conversa->sessao = (string) Str::uuid();
        $conversa->passo = 'inicio';
        $conversa->estado = [];
        $conversa->parceiro_id = null;
        $conversa->pausado_ate = null;
        $conversa->pausa_motivo = null;
    }

    private function precisaIa(string $passo, string $texto): bool
    {
        if ($texto === '' || in_array($passo, ['documento', 'cep', 'email', 'numero', 'complemento', 'logradouro', 'razao_social'], true)) {
            return false;
        }

        // Respostas curtas e diretas o roteiro já entende sozinho.
        return mb_strlen($texto) > 12;
    }

    private function foraDoHorario(): bool
    {
        $agora = now('America/Sao_Paulo');
        $ini = (int) config('erp.whatsapp_atendimento.horario_inicio', 8);
        $fim = (int) config('erp.whatsapp_atendimento.horario_fim', 18);

        return $agora->isWeekend() || $agora->hour < $ini || $agora->hour >= $fim;
    }

    /**
     * @return list<string>
     */
    private function lista(string $chave): array
    {
        $itens = preg_split('/[,;]+/', (string) config('erp.whatsapp_atendimento.'.$chave, '')) ?: [];

        return array_values(array_filter(array_map(fn ($n) => WhatsAppParceiroService::telefone($n), $itens)));
    }
}
