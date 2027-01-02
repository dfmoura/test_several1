<?php

namespace App\Services\WhatsApp;

use App\Models\IaProvedor;
use App\Services\Ia\IaClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Apoio de IA ao atendimento: entende a mensagem e suaviza a resposta.
 * Quem valida e decide é o roteiro. Qualquer falha volta para o roteiro fixo.
 */
class WhatsAppIa
{
    private ?bool $ativa = null;

    public function __construct(private readonly IaClient $ia) {}

    /**
     * @return array<string, mixed>
     */
    public function interpretar(string $texto, string $passo): array
    {
        if ($texto === '' || ! $this->disponivel()) {
            return [];
        }

        $sistema = <<<'TXT'
Você interpreta mensagens de clientes de uma fábrica de etiquetas no WhatsApp.
Responda somente com um objeto JSON. Use null no que não foi dito. Não invente.
{
 "intencao": "orcamento|repetir|humano|outro|null",
 "confirmacao": "sim|nao|null",
 "uso": "para que serve a etiqueta, curto",
 "tamanho": "largura x altura com unidade, ex 10x12 cm",
 "rolos": número inteiro de rolos se dito em rolos,
 "unidades": número inteiro de etiquetas se dito em unidades,
 "material": "plastico|papel|null",
 "cores": número inteiro de cores se dito,
 "acabamento": "sim|nao|null",
 "tipo_pessoa": "PF|PJ|null",
 "nome": "nome da pessoa ou empresa",
 "escolha": número da opção escolhida
}
"outro" é assunto fora de orçamento (entrega, boleto, nota, reclamação).
TXT;

        try {
            $res = $this->ia->chat([
                ['role' => 'system', 'content' => $sistema],
                ['role' => 'user', 'content' => "Etapa atual: {$passo}\nMensagem: ".mb_substr($texto, 0, 1500)],
            ], $this->timeout(), ['json_mode' => true, 'temperature' => 0, 'max_tokens' => 300]);

            $bruto = (string) $res['texto'];
            $ini = strpos($bruto, '{');
            $fim = strrpos($bruto, '}');
            if ($ini === false || $fim === false || $fim < $ini) {
                return [];
            }
            $json = json_decode(substr($bruto, $ini, $fim - $ini + 1), true);

            return is_array($json) ? array_filter($json, fn ($v) => is_scalar($v) && $v !== '' && $v !== 'null') : [];
        } catch (Throwable $e) {
            $this->ativa = false;
            Log::notice('whatsapp.ia_indisponivel', ['erro' => $e->getMessage()]);

            return [];
        }
    }

    public function redigir(string $resposta, string $mensagemCliente, string $empresa): string
    {
        if (! $this->disponivel()) {
            return $resposta;
        }

        $sistema = "Você é o atendimento automático da {$empresa} no WhatsApp. "
            .'Reescreva a resposta abaixo em português do Brasil, com tom cordial e frases curtas. '
            .'Mantenha exatamente os números, as opções numeradas, os nomes e as perguntas. '
            .'Não acrescente informação, preço, prazo ou promessa. Responda só com o texto final.';

        try {
            $res = $this->ia->chat([
                ['role' => 'system', 'content' => $sistema],
                ['role' => 'user', 'content' => 'Cliente disse: '.mb_substr($mensagemCliente, 0, 500)."\n\nResposta: {$resposta}"],
            ], $this->timeout(), ['temperature' => 0.3, 'max_tokens' => 400]);
            $novo = trim((string) $res['texto']);

            return $this->seguro($resposta, $novo) ? $novo : $resposta;
        } catch (Throwable $e) {
            $this->ativa = false;
            Log::notice('whatsapp.ia_indisponivel', ['erro' => $e->getMessage()]);

            return $resposta;
        }
    }

    private function seguro(string $original, string $novo): bool
    {
        if ($novo === '' || mb_strlen($novo) > max(400, mb_strlen($original) * 2)) {
            return false;
        }
        preg_match_all('/\d+/', $original, $a);
        preg_match_all('/\d+/', $novo, $b);
        $antes = $a[0];
        $depois = $b[0];
        sort($antes);
        sort($depois);
        if ($antes !== $depois) {
            return false;
        }
        foreach (['r$', 'reais', 'prazo', 'desconto', 'http'] as $proibido) {
            if (str_contains(mb_strtolower($novo), $proibido) && ! str_contains(mb_strtolower($original), $proibido)) {
                return false;
            }
        }

        return true;
    }

    private function disponivel(): bool
    {
        if ($this->ativa === null) {
            $this->ativa = (bool) config('erp.whatsapp_atendimento.ia', true)
                && IaProvedor::query()->where('ativo', true)->exists();
        }

        return $this->ativa;
    }

    private function timeout(): float
    {
        return max(3, min(20, (float) config('erp.whatsapp_atendimento.ia_timeout_sec', 12)));
    }
}
