<?php

namespace App\Console\Commands;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Console\Command;

/**
 * Baixa NF-e pontuais no AN (consChNFe) e coloca na caixa — padrão 43.
 *
 * Notas comerciais reais exigem ERP_STAGE=production + A1 apto.
 */
class DfeBuscarChavesCommand extends Command
{
    protected $signature = 'dfe:buscar-chaves
                            {chaves?* : Chaves de 44 dígitos}
                            {--file= : Arquivo texto com uma chave por linha}';

    protected $description = 'Busca NF-e por chave no Ambiente Nacional e ingere na caixa de entradas';

    public function handle(DfeCaixaService $caixa): int
    {
        $chaves = array_values(array_filter(array_map('strval', $this->argument('chaves') ?? [])));
        $file = $this->option('file');
        if (is_string($file) && $file !== '') {
            if (! is_file($file)) {
                $this->error('Arquivo inexistente: '.$file);

                return self::FAILURE;
            }
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $chaves[] = $line;
            }
        }

        $chaves = array_values(array_unique(array_filter($chaves)));
        if ($chaves === []) {
            $this->error('Informe chaves ou --file=caminho.');

            return self::FAILURE;
        }

        $this->info('Stage: '.config('literp.stage').' · Driver: '.config('literp.dfe.driver'));
        $this->info('Chaves: '.count($chaves));

        try {
            $out = $caixa->buscarPorChaves($chaves);
        } catch (\Illuminate\Validation\ValidationException $e) {
            foreach ($e->errors() as $msgs) {
                foreach ($msgs as $m) {
                    $this->error($m);
                }
            }

            return self::FAILURE;
        }

        foreach ($out['docs'] as $doc) {
            $this->line(sprintf(
                'OK id=%s chave=%s criado=%s schema=%s status=%s',
                $doc['id'],
                $doc['chave'],
                $doc['criado'] ? 'sim' : 'já existia',
                $doc['schema'],
                $doc['status'],
            ));
        }
        foreach ($out['falhas'] as $f) {
            $this->warn($f['chave'].' → '.$f['erro']);
        }

        $this->info('Resultado: '.$out['ok'].' ok · '.count($out['falhas']).' falha(s).');
        if ($out['ok'] === 0 && strtolower((string) config('literp.stage')) === 'homolog') {
            $this->warn('Dica: NF comercial real quase nunca está no AN de homolog. Use ERP_STAGE=production + A1, ou cole o XML do fornecedor na UI (upload).');
        }

        return $out['ok'] > 0 && $out['falhas'] === [] ? self::SUCCESS : ($out['ok'] > 0 ? self::SUCCESS : self::FAILURE);
    }
}
