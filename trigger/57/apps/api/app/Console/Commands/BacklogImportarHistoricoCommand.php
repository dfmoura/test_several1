<?php

namespace App\Console\Commands;

use App\Services\Backlog\BacklogService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BacklogImportarHistoricoCommand extends Command
{
    protected $signature = 'backlog:importar-historico
                            {arquivo : JSON com demanda, inicio, fim e observacao}';

    protected $description = 'Importa lançamentos históricos do backlog (início, fim e observação), sem duplicar';

    public function handle(BacklogService $backlog): int
    {
        $caminho = (string) $this->argument('arquivo');
        if (! is_readable($caminho)) {
            $this->error('Arquivo não encontrado: '.$caminho);

            return self::FAILURE;
        }

        $bruto = file_get_contents($caminho);
        $dados = json_decode((string) $bruto, true);
        if (! is_array($dados)) {
            $this->error('JSON inválido.');

            return self::FAILURE;
        }

        $criados = 0;
        $pulados = 0;

        foreach ($dados as $i => $linha) {
            if (! is_array($linha)) {
                $this->error('Linha '.($i + 1).' inválida.');

                return self::FAILURE;
            }

            try {
                $res = $backlog->lancarHistorico(
                    (string) ($linha['demanda'] ?? ''),
                    (string) ($linha['inicio'] ?? ''),
                    (string) ($linha['fim'] ?? ''),
                    (string) ($linha['observacao'] ?? ''),
                );
            } catch (ValidationException $e) {
                $this->error('Linha '.($i + 1).':');
                foreach ($e->errors() as $mensagens) {
                    foreach ($mensagens as $mensagem) {
                        $this->error('  '.$mensagem);
                    }
                }

                return self::FAILURE;
            }

            if ($res['criado']) {
                $criados++;
                $this->line($res['item']['codigo'].'  '.$res['item']['tempo_rotulo'].'  '.$res['item']['demanda']);
            } else {
                $pulados++;
            }
        }

        $this->info("Importação concluída. Novos: {$criados}. Já existiam: {$pulados}.");

        return self::SUCCESS;
    }
}
