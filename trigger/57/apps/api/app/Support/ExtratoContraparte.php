<?php

namespace App\Support;

use App\Models\Parceiro;
use Illuminate\Support\Str;

/**
 * Identifica a contraparte e o meio de pagamento a partir da descrição do extrato (ADR-023).
 */
final class ExtratoContraparte
{
    private const IGNORAR = ['DA', 'DE', 'DO', 'DAS', 'DOS', 'E', 'LTDA', 'ME', 'EPP', 'SA', 'EIRELI', 'MEI'];

    public static function normalizar(?string $texto): string
    {
        $t = strtoupper(Str::ascii((string) $texto));

        return trim(preg_replace('/[^A-Z0-9]+/', ' ', $t) ?? '');
    }

    public static function ehPix(?string $descricao): bool
    {
        return preg_match('/\bPIX\b/', self::normalizar($descricao)) === 1;
    }

    /** 'documento' | 'nome' | null */
    public static function corresponde(?string $descricao, ?Parceiro $parceiro): ?string
    {
        if (! $parceiro || $parceiro->codigo === 'PAR-AVULSO' || trim((string) $descricao) === '') {
            return null;
        }

        $doc = preg_replace('/\D/', '', (string) $parceiro->documento) ?: '';
        if (strlen($doc) === 11 || strlen($doc) === 14) {
            $semPontuacao = preg_replace('/[.\-\/]/', '', (string) $descricao) ?: '';
            if (preg_match('/(?<!\d)'.$doc.'(?!\d)/', $semPontuacao) === 1) {
                return 'documento';
            }
        }

        $desc = ' '.self::normalizar($descricao).' ';
        foreach ([$parceiro->nome, $parceiro->nome_fantasia] as $nome) {
            $tokens = array_values(array_filter(
                explode(' ', self::normalizar($nome)),
                fn (string $t) => strlen($t) >= 2 && ! ctype_digit($t) && ! in_array($t, self::IGNORAR, true),
            ));
            if (count($tokens) < 2) {
                continue;
            }
            $achados = 0;
            foreach ($tokens as $t) {
                if (str_contains($desc, ' '.$t.' ')) {
                    $achados++;
                }
            }
            $primeiro = str_contains($desc, ' '.$tokens[0].' ');
            if ($primeiro && $achados >= 2 && $achados / count($tokens) >= 0.75) {
                return 'nome';
            }
        }

        return null;
    }
}
