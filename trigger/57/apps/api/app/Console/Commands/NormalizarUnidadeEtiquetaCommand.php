<?php

namespace App\Console\Commands;

use App\Services\Produtos\UnidadeEtiquetaService;
use Illuminate\Console\Command;

/**
 * ADR_015 — SKUs com rolos cadastrados em unidade de rolo passam para UN.
 * Sem --aplicar apenas lista.
 */
class NormalizarUnidadeEtiquetaCommand extends Command
{
    protected $signature = 'produtos:unidade-etiqueta {--aplicar : Grava a troca para UN}';

    protected $description = 'Ajusta para UN a unidade de produtos controlados em etiquetas (ADR_015)';

    public function handle(UnidadeEtiquetaService $unidades): int
    {
        $pendentes = $unidades->pendentes();
        if ($pendentes === []) {
            $this->info('Nenhum produto com unidade de rolo.');

            return self::SUCCESS;
        }

        $aplicar = (bool) $this->option('aplicar');
        foreach ($pendentes as $p) {
            $this->line("{$p->codigo} · {$p->descricao} · {$p->unidade_comercial}/{$p->unidade_interna} → UN");
            if ($aplicar) {
                $unidades->normalizar($p, null, 'comando produtos:unidade-etiqueta');
            }
        }

        $this->info($aplicar
            ? count($pendentes).' produto(s) ajustado(s).'
            : 'Prévia: rode com --aplicar para gravar.');

        return self::SUCCESS;
    }
}
