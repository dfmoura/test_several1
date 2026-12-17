<?php

namespace App\Models;

use App\Support\PadraoDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrdemProducaoMaterial extends Model
{
    protected $table = 'ordem_producao_materiais';

    /**
     * Fora do kit / baixa da OP: tubete (pacote) e caixa (embalagem PA pós-conclusão).
     * Snapshot/ORC e PaEmbalagem seguem; linha legada no banco só é ocultada.
     *
     * @var list<string>
     */
    public const COMPONENTES_FORA_DO_KIT = ['TUBETE', 'CAIXA'];

    protected $fillable = [
        'empresa_id',
        'ordem_producao_id',
        'produto_id',
        'qtde_planejada',
        'qtde_requisitada',
        'qtde_avaria',
        'motivo_avaria',
        'avaria_em',
        'avaria_por',
        'avaria_lotes',
        'partida_prevista',
        'qtde_consumida',
        'qtde_retorno',
        'qtde_perda',
        'unidade',
        'componente',
        'origem_texto',
        'grupo_id',
        'motivo_grupo',
        'saida_movimento_id',
        'retorno_movimento_id',
        'ordem',
    ];

    protected function casts(): array
    {
        return [
            'qtde_planejada' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'qtde_requisitada' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'qtde_avaria' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'avaria_em' => 'datetime',
            'avaria_lotes' => 'array',
            'partida_prevista' => 'array',
            'qtde_consumida' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'qtde_retorno' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'qtde_perda' => 'decimal:'.PadraoDecimal::SCALE_QTY,
            'ordem' => 'integer',
        ];
    }

    public function isPendente(): bool
    {
        return $this->saida_movimento_id === null;
    }

    /** Tubete e caixa não entram no kit nem na fila A buscar. */
    public static function foraDoKit(?string $componente): bool
    {
        return in_array(
            strtoupper(trim((string) $componente)),
            self::COMPONENTES_FORA_DO_KIT,
            true
        );
    }

    /**
     * Escopo SQL: null ou componente que ainda faz parte do kit.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\OrdemProducaoMaterial>  $query
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\OrdemProducaoMaterial>
     */
    public function scopeNoKit($query)
    {
        $placeholders = implode(',', array_fill(0, count(self::COMPONENTES_FORA_DO_KIT), '?'));

        return $query->where(function ($q) use ($placeholders) {
            $q->whereNull('componente')
                ->orWhereRaw(
                    'UPPER(TRIM(componente)) NOT IN ('.$placeholders.')',
                    self::COMPONENTES_FORA_DO_KIT
                );
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ordemProducao(): BelongsTo
    {
        return $this->belongsTo(OrdemProducao::class, 'ordem_producao_id');
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(ProdutoGrupo::class, 'grupo_id');
    }

    public function saidaMovimento(): BelongsTo
    {
        return $this->belongsTo(EstoqueMovimento::class, 'saida_movimento_id');
    }

    public function retornoMovimento(): BelongsTo
    {
        return $this->belongsTo(EstoqueMovimento::class, 'retorno_movimento_id');
    }
}
