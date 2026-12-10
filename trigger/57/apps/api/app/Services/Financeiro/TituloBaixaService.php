<?php

namespace App\Services\Financeiro;

use App\Models\Titulo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Baixa de títulos (BL-013) — eixo dinheiro, independente do fisco.
 */
final class TituloBaixaService
{
    public function baixar(Titulo $titulo, User $user, ?string $observacao = null): Titulo
    {
        return DB::transaction(function () use ($titulo, $user, $observacao) {
            $titulo = Titulo::query()->where('id', $titulo->id)->lockForUpdate()->firstOrFail();

            if ($titulo->status === 'BAIXADO') {
                return $titulo->fresh(['cliente', 'faturamento']);
            }
            if ($titulo->status !== 'ABERTO') {
                throw ValidationException::withMessages([
                    'titulo' => "Título {$titulo->status} não pode ser baixado.",
                ]);
            }

            $titulo->status = 'BAIXADO';
            $titulo->baixado_em = now();
            $titulo->baixa_origem = Titulo::BAIXA_MANUAL;
            $titulo->saldo = '0';
            $titulo->save();

            // audit leve via observação no futuro; user reservado para audit trail BL-014
            unset($user, $observacao);

            return $titulo->fresh(['cliente', 'faturamento']);
        });
    }

    public function obter(int $id): Titulo
    {
        return Titulo::query()
            ->with(['cliente:id,codigo,nome,documento', 'faturamento:id,codigo,status'])
            ->findOrFail($id);
    }
}
