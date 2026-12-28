<?php

namespace App\Services\WhatsApp;

use App\Services\Cadastros\EmpresaFiscalRules;
use Illuminate\Support\Str;

/**
 * Leitura determinística das respostas do cliente.
 */
final class WhatsAppTexto
{
    public static function normalizar(string $texto): string
    {
        $t = mb_strtolower(Str::ascii($texto));

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    public static function digitos(string $texto): string
    {
        return (string) preg_replace('/\D/', '', $texto);
    }

    public static function sim(string $texto): bool
    {
        $t = rtrim(self::normalizar($texto), '.! ');

        return (bool) preg_match('/^(s|sim|isso|isso mesmo|confirmo|confirmado|ok|okay|certo|correto|exato|pode|pode ser|claro|quero|perfeito|beleza|blz|uhum|aham|ta certo|esta certo|confere|positivo)(,? .*)?$/u', $t);
    }

    public static function nao(string $texto): bool
    {
        $t = rtrim(self::normalizar($texto), '.! ');

        return (bool) preg_match('/^(n|nao|negativo|errado|incorreto|nope)(,? .*)?$/u', $t);
    }

    public static function querHumano(string $texto): bool
    {
        $t = self::normalizar($texto);

        return (bool) preg_match('/\b(atendente|humano|vendedor|vendedora)\b|\bfalar com (uma |um |o |a |alguem|pessoa|comercial|equipe|alguem da)/', $t)
            || in_array($t, ['comercial', 'pessoa'], true);
    }

    public static function outroAssunto(string $texto): bool
    {
        $t = self::normalizar($texto);

        return (bool) preg_match('/\b(boleto|nota fiscal|nf|nfe|entrega|rastreio|pagamento|cobranca|reclamacao|segunda via|2a via|status do pedido|meu pedido)\b/', $t);
    }

    /**
     * @return array{tamanho_texto: string, largura_mm: float, altura_mm: float}|null
     */
    public static function tamanho(string $texto): ?array
    {
        $t = self::normalizar(str_replace('×', 'x', $texto));
        if (! preg_match('/(\d+(?:[.,]\d+)?)\s*(cm|mm)?\s*(?:x|por|\*)\s*(\d+(?:[.,]\d+)?)\s*(cm|mm)?/', $t, $m)) {
            return null;
        }
        $a = (float) str_replace(',', '.', $m[1]);
        $b = (float) str_replace(',', '.', $m[3]);
        $unidade = ($m[2] ?? '') !== '' ? $m[2] : (($m[4] ?? '') !== '' ? $m[4] : 'cm');
        $fator = $unidade === 'mm' ? 1 : 10;
        $largura = round($a * $fator, 2);
        $altura = round($b * $fator, 2);
        if ($largura <= 0 || $altura <= 0 || $largura > 5000 || $altura > 5000) {
            return null;
        }

        return [
            'tamanho_texto' => $m[1].'x'.$m[3].' '.$unidade,
            'largura_mm' => $largura,
            'altura_mm' => $altura,
        ];
    }

    /**
     * @return array{rolos: int, unidades: int|null}|null
     */
    public static function quantidade(string $texto, bool $aceitaNumeroSolto = true): ?array
    {
        $t = self::normalizar($texto);
        $t = (string) preg_replace('/(\d)\.(\d{3})\b/', '$1$2', $t);

        if (preg_match('/(\d+)\s*(?:rolos?|bobinas?)\b/', $t, $m)) {
            return self::rolos((int) $m[1], null);
        }
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*mil\b/', $t, $m)) {
            return self::unidades((int) round((float) str_replace(',', '.', $m[1]) * 1000));
        }
        if (preg_match('/(\d+)\s*(?:unidades?|un|und|etiquetas?|rotulos?|adesivos?|pecas?)\b/', $t, $m)) {
            return self::unidades((int) $m[1]);
        }
        if ($aceitaNumeroSolto && preg_match('/^(?:quero |preciso de |uns |umas |cerca de )?(\d+)$/', $t, $m)) {
            $n = (int) $m[1];

            return $n >= 1000 ? self::unidades($n) : self::rolos($n, null);
        }

        return null;
    }

    /**
     * @return array{rolos: int, unidades: int|null}|null
     */
    public static function unidades(int $unidades): ?array
    {
        if ($unidades <= 0) {
            return null;
        }

        return self::rolos((int) ceil($unidades / PreOrcamentoService::ETIQ_POR_ROLO), $unidades);
    }

    /**
     * @return array{rolos: int, unidades: int|null}|null
     */
    public static function rolos(int $rolos, ?int $unidades): ?array
    {
        return $rolos > 0 && $rolos <= 100000 ? ['rolos' => $rolos, 'unidades' => $unidades] : null;
    }

    public static function documento(string $texto): ?string
    {
        if (! preg_match('/\d[\d.\-\/\s]{9,20}\d/', $texto, $m)) {
            return null;
        }
        $d = self::digitos($m[0]);
        if (strlen($d) === 11 && EmpresaFiscalRules::isValidCpf($d)) {
            return $d;
        }
        if (strlen($d) === 14 && EmpresaFiscalRules::isValidCnpj($d)) {
            return $d;
        }

        return null;
    }

    public static function cep(string $texto): ?string
    {
        return preg_match('/(?<!\d)(\d{2})\.?(\d{3})-?(\d{3})(?!\d)/', $texto, $m) ? $m[1].$m[2].$m[3] : null;
    }

    public static function email(string $texto): ?string
    {
        if (! preg_match('/[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}/i', $texto, $m)) {
            return null;
        }
        $email = strtolower(rtrim($m[0], '.,;'));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function link(string $texto): ?string
    {
        return preg_match('#https?://[^\s]+#i', $texto, $m) ? mb_substr($m[0], 0, 500) : null;
    }

    public static function tipoPessoa(string $texto): ?string
    {
        $t = self::normalizar($texto);
        if (preg_match('/\b(fisica|cpf|pf|1)\b/', $t)) {
            return 'PF';
        }
        if (preg_match('/\b(juridica|cnpj|pj|empresa|2)\b/', $t)) {
            return 'PJ';
        }

        return null;
    }
}
