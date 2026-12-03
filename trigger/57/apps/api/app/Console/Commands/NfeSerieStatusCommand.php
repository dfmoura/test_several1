<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\A1\CertificadoA1Service;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeNumeracaoService;
use Illuminate\Console\Command;

class NfeSerieStatusCommand extends Command
{
    protected $signature = 'nfe:serie
                            {acao=status : status|seed}
                            {--ultimo= : Último nNF já autorizado (seed)}
                            {--serie= : Série (default da empresa)}';

    protected $description = 'Status/seed da numeração NF-e e prontidão SEFAZ';

    public function handle(
        NfeNumeracaoService $numeracao,
        NfeSaidaService $saida,
        CertificadoA1Service $a1,
    ): int {
        $empresa = Empresa::query()->first();
        $cap = $saida->capacidades($empresa);
        $serie = $numeracao->status($empresa);

        $this->info('Stage: '.$cap['stage']);
        $this->info('SEFAZ disponível: '.($cap['sefaz_disponivel'] ? 'SIM' : 'NÃO'));
        $this->info('A1 apto: '.($cap['a1_apto'] ? 'SIM' : 'NÃO'));
        $this->info('Série '.$serie['serie'].' · último '.$serie['ultimo_numero'].' · próximo '.$serie['proximo']);
        $this->info('Modo padrão UI: '.$cap['modo_padrao'].' · '.$cap['rotulo_emitir']);

        $acao = $this->argument('acao');
        if ($acao === 'seed') {
            $ultimo = (int) $this->option('ultimo');
            $ser = $this->option('serie') !== null ? (int) $this->option('serie') : null;
            $numeracao->seedUltimo($ultimo, $ser, $empresa);
            $this->info('Seed ok — último_numero='.$ultimo);

            return self::SUCCESS;
        }

        $pronto = $cap['sefaz_disponivel'] && $cap['a1_apto'] && $empresa;
        $this->info('Pronto para emitir SEFAZ = '.($pronto ? 'SIM' : 'NÃO'));

        return self::SUCCESS;
    }
}
