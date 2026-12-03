<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Empresa;
use App\Models\NfeSerieControle;
use Illuminate\Support\Facades\DB;

/**
 * Reserva atômica de nNF por série. Stub local não consome.
 */
final class NfeNumeracaoService
{
    /**
     * @return array{serie: int, numero: int}
     */
    public function reservar(?Empresa $empresa = null, ?int $serie = null): array
    {
        $serie = $serie ?? (int) ($empresa?->serie_nfe_default ?: 1);

        return DB::transaction(function () use ($serie) {
            $row = NfeSerieControle::query()
                ->where('serie', $serie)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                $row = NfeSerieControle::query()->create([
                    'serie' => $serie,
                    'ultimo_numero' => 0,
                ]);
                $row = NfeSerieControle::query()
                    ->where('id', $row->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $row->ultimo_numero = (int) $row->ultimo_numero + 1;
            $row->save();

            return [
                'serie' => (int) $row->serie,
                'numero' => (int) $row->ultimo_numero,
            ];
        });
    }

    public function seedUltimo(int $ultimoNumero, ?int $serie = null, ?Empresa $empresa = null): void
    {
        $serie = $serie ?? (int) ($empresa?->serie_nfe_default ?: 1);
        NfeSerieControle::query()->updateOrCreate(
            ['serie' => $serie],
            ['ultimo_numero' => max(0, $ultimoNumero)]
        );
    }

    public function status(?Empresa $empresa = null): array
    {
        $serie = (int) ($empresa?->serie_nfe_default ?: 1);
        $row = NfeSerieControle::query()->where('serie', $serie)->first();

        return [
            'serie' => $serie,
            'ultimo_numero' => (int) ($row?->ultimo_numero ?? 0),
            'proximo' => (int) ($row?->ultimo_numero ?? 0) + 1,
        ];
    }
}
