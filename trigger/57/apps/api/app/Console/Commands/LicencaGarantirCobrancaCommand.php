<?php

namespace App\Console\Commands;

use App\Services\Licenca\LicencaCobrancaService;
use Illuminate\Console\Command;

/**
 * ADR-021 — emite fatura na janela de alerta / pós ciclo (sem depender só do login).
 */
class LicencaGarantirCobrancaCommand extends Command
{
    protected $signature = 'licenca:garantir-cobranca';

    protected $description = 'Garante fatura de mensalidade aberta na janela de aviso (7 dias) ou após o fim do ciclo';

    public function handle(LicencaCobrancaService $cobranca): int
    {
        try {
            $fatura = $cobranca->garantirCobrancaInicial(null);
        } catch (\Throwable $e) {
            $this->error('falha: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($fatura === null) {
            $this->info('sem_emissao (fora da janela ou já quitado no ciclo)');

            return self::SUCCESS;
        }

        $this->info('fatura='.$fatura->codigo.' status='.$fatura->status.' vencimento='.$fatura->vencimento?->toDateString());

        return self::SUCCESS;
    }
}
