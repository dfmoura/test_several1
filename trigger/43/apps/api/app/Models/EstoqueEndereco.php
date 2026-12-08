<?php

namespace App\Models;

use App\Support\PadraoDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Local do almoxarifado — ADR_CADASTRO_INSUMO_VOLUME (emenda 2026-10-16; rótulo 2026-12-08).
 * Identidade operacional: L0001, sequencial por EMP. Sem prateleira/coluna/vão.
 * O conjunto inicial semeado tem 72 números (L0001–L0072).
 * Leitura compatível: L######## e P######## do mesmo número (etiquetas antigas).
 */
class EstoqueEndereco extends Model
{
    /** Quantos locais o comando de semente garante. Não é o limite do cadastro. */
    public const LOCAIS_INICIAIS = 72;

    /** Prefixo do rótulo sequencial impresso (L0001). */
    public const PREFIXO_ROTULO = 'L';

    /** Prefixo impresso antes da emenda 2026-10-16. O QR antigo ainda resolve. */
    public const PREFIXO_ROTULO_LEGADO = 'P';

    /** Largura canônica do número no rótulo novo (L0001). */
    public const PAD_ROTULO = 4;

    /** Largura das etiquetas L/P impressas antes do encurtamento (L00000001 / P00000001). */
    public const PAD_ROTULO_COMPAT = 8;

    /** Maior número representável no rótulo canônico de 4 dígitos. */
    public const NUMERO_MAX = 9999;

    /** Prefixo em codigo_sequences (não aparece na etiqueta). */
    public const SEQ_PREFIXO = 'LOC';

    public const LARGURA_M = '1.500';

    public const PROFUNDIDADE_M = '0.600';

    public const ALTURA_M = '1.000';

    protected $table = 'estoque_enderecos';

    protected $fillable = [
        'empresa_id',
        'codigo',
        'nome',
        'prateleira',
        'coluna',
        'vao',
        'largura_m',
        'profundidade_m',
        'altura_m',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'prateleira' => 'integer',
            'coluna' => 'integer',
            'vao' => 'integer',
            'largura_m' => 'decimal:'.PadraoDecimal::SCALE_DIM,
            'profundidade_m' => 'decimal:'.PadraoDecimal::SCALE_DIM,
            'altura_m' => 'decimal:'.PadraoDecimal::SCALE_DIM,
            'ativo' => 'boolean',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function lotes(): HasMany
    {
        return $this->hasMany(EstoqueLote::class, 'endereco_id');
    }

    /**
     * @return array{id: int, codigo: string, nome: ?string}
     */
    public function resumo(): array
    {
        return [
            'id' => (int) $this->id,
            'codigo' => (string) $this->codigo,
            'nome' => $this->nome,
        ];
    }

    /** Rótulo canônico impresso — L0001. */
    public static function codigoSequencialDe(int $numero): string
    {
        if ($numero < 1 || $numero > self::NUMERO_MAX) {
            throw new InvalidArgumentException(
                'Número de local fora da faixa 1–'.self::NUMERO_MAX.'.'
            );
        }

        return self::PREFIXO_ROTULO.str_pad((string) $numero, self::PAD_ROTULO, '0', STR_PAD_LEFT);
    }

    /**
     * Forma histórica impressa do mesmo número (P00000001).
     * Mantém 8 dígitos — é o que as etiquetas antigas trazem no QR.
     */
    public static function codigoSequencialLegadoDe(int $numero): string
    {
        if ($numero < 1) {
            throw new InvalidArgumentException('Número de local inválido.');
        }

        return self::PREFIXO_ROTULO_LEGADO.str_pad(
            (string) $numero,
            self::PAD_ROTULO_COMPAT,
            '0',
            STR_PAD_LEFT
        );
    }

    /** Forma L######## histórica do mesmo número (checksum de etiquetas antigas). */
    public static function codigoSequencialCompatDe(int $numero): string
    {
        if ($numero < 1) {
            throw new InvalidArgumentException('Número de local inválido.');
        }

        return self::PREFIXO_ROTULO.str_pad(
            (string) $numero,
            self::PAD_ROTULO_COMPAT,
            '0',
            STR_PAD_LEFT
        );
    }

    public static function isCodigoSequencial(string $codigo): bool
    {
        return self::numeroSequencial($codigo, false) !== null;
    }

    /**
     * Número do rótulo.
     * Canônico: L + 4 dígitos. Compatível: L + 8 (armazenado/impresso antes).
     * Com $aceitaLegado: também P + 8 (QR antigo).
     */
    public static function numeroSequencial(string $codigo, bool $aceitaLegado = false): ?int
    {
        $codigo = strtoupper(trim($codigo));
        if ($codigo === '') {
            return null;
        }

        if (preg_match('/^L(\d{'.self::PAD_ROTULO.'})$/', $codigo, $m) === 1
            || preg_match('/^L(\d{'.self::PAD_ROTULO_COMPAT.'})$/', $codigo, $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 ? $n : null;
        }

        if ($aceitaLegado && preg_match('/^P(\d{'.self::PAD_ROTULO_COMPAT.'})$/', $codigo, $m) === 1) {
            $n = (int) $m[1];

            return $n >= 1 ? $n : null;
        }

        return null;
    }

    public function qrPayload(): string
    {
        return 'END:'.$this->empresa_id.':'.$this->id.':'.$this->codigo;
    }
}
