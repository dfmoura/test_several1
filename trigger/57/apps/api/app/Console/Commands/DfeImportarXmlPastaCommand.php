<?php

namespace App\Console\Commands;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Console\Command;

class DfeImportarXmlPastaCommand extends Command
{
    protected $signature = 'dfe:importar-xml-pasta {pasta : Diretório com XMLs NF-e}';

    protected $description = 'Lab: importa XMLs da pasta para a caixa DF-e (sem SEFAZ)';

    public function handle(DfeCaixaService $caixa): int
    {
        $pasta = (string) $this->argument('pasta');
        $res = $caixa->importarPasta($pasta);
        $this->info('Importados: '.$res['importados'].' · Ignorados (chave já existe): '.$res['ignorados']);
        foreach ($res['erros'] as $err) {
            $this->warn($err);
        }

        return self::SUCCESS;
    }
}
