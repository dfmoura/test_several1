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

    public static function naoSei(string $texto): bool
    {
        $t = rtrim(self::normalizar($texto), '.! ');

        return (bool) preg_match('/\b(nao sei|nao tenho certeza|nao lembro|a definir|depois eu vejo)\b/', $t)
            || in_array($t, ['sei la', 'talvez', 'nao sei dizer'], true);
    }

    /**
     * Quantidade como o cliente disse. Sem mínimo e sem converter para rolo.
     * Número solto, na pergunta de quantidade, vale como etiquetas.
     *
     * @return array{quantidade: int, unidade: 'etiquetas'|'rolos'}|null
     */
    public static function quantidade(string $texto, bool $aceitaNumeroSolto = true): ?array
    {
        $t = self::normalizar($texto);
        $t = (string) preg_replace('/(\d)\.(\d{3})\b/', '$1$2', $t);

        if (preg_match('/(\d+)\s*(?:rolos?|bobinas?)\b/', $t, $m)) {
            return self::pedida((int) $m[1], 'rolos');
        }
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*mil\b/', $t, $m)) {
            return self::pedida((int) round((float) str_replace(',', '.', $m[1]) * 1000), 'etiquetas');
        }
        if (preg_match('/(\d+)\s*(?:unidades?|un|und|etiquetas?|rotulos?|adesivos?|pecas?)\b/', $t, $m)) {
            return self::pedida((int) $m[1], 'etiquetas');
        }
        if ($aceitaNumeroSolto && preg_match('/^(?:quero |preciso de |uns |umas |cerca de )?(\d+)$/', $t, $m)) {
            return self::pedida((int) $m[1], 'etiquetas');
        }

        return null;
    }

    /**
     * @param  'etiquetas'|'rolos'  $unidade
     * @return array{quantidade: int, unidade: 'etiquetas'|'rolos'}|null
     */
    public static function pedida(int $quantidade, string $unidade): ?array
    {
        $teto = $unidade === 'rolos' ? 100000 : 10000000;

        return $quantidade > 0 && $quantidade <= $teto
            ? ['quantidade' => $quantidade, 'unidade' => $unidade]
            : null;
    }

    /** @return 'plastico'|'papel'|null */
    public static function material(string $texto): ?string
    {
        $t = self::normalizar($texto);
        $plastico = (bool) preg_match('/\b(plastico|filme|bopp|vinil|pet)\b/', $t);
        $papel = (bool) preg_match('/\b(papel|kraft|couche)\b/', $t);
        if ($plastico === $papel) {
            return null;
        }

        return $plastico ? 'plastico' : 'papel';
    }

    public static function cores(string $texto): ?int
    {
        $t = self::normalizar($texto);
        if (preg_match('/\b(\d{1,2})\s*(?:cores?|cor)\b/', $t, $m) || preg_match('/^(?:sao |com )?(\d{1,2})$/', $t, $m)) {
            $n = (int) $m[1];

            return $n >= 1 && $n <= 12 ? $n : null;
        }
        $nomes = ['uma' => 1, 'duas' => 2, 'tres' => 3, 'quatro' => 4, 'cinco' => 5, 'seis' => 6];
        foreach ($nomes as $nome => $n) {
            if (preg_match('/\b'.$nome.'\s+cores?\b/', $t) || $t === $nome) {
                return $n;
            }
        }

        return null;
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
