<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\EstoqueEndereco;
use App\Models\User;
use App\Services\Estoque\EstoqueViradaCatalogData;
use App\Services\Estoque\EstoqueViradaService;
use Illuminate\Console\Command;

/**
 * Popula saldo de abertura (virada) via AJU A03 — estudo 32.
 * Idempotente: não sobrescreve saldo existente.
 */
class SeedEstoqueViradaCommand extends Command
{
    protected $signature = 'erp:seed-estoque-virada
                            {--empresa=EMP-00001 : Código da empresa (instalação)}
                            {--solicitante= : E-mail quem solicita (estoque.escrever); default: 1º não-admin com estoque.escrever}
                            {--aprovador= : E-mail quem aprova (estoque.aprovar); default: admin}
                            {--endereco= : Local do estoque (ex.: L0001); dispensado se a empresa tem um só ativo}
                            {--incluir-demos : Inclui ribbons sintéticos (REV) para teste}
                            {--sem-minimos : Não grava estoque_minimo do catálogo}
                            {--dry-run : Só simula; não cria AJU/MOV/saldo}';

    protected $description = 'Virada Camada A via AJU A03 (consolidado 32 + tintas operacionais) — sem editar saldo direto';

    public function handle(EstoqueViradaService $service): int
    {
        $codigoEmp = (string) $this->option('empresa');
        $empresa = Empresa::query()->where('codigo', $codigoEmp)->first();

        if (! $empresa) {
            $this->error("Empresa {$codigoEmp} não encontrada.");

            return self::FAILURE;
        }

        $aprovador = $this->resolveAprovador();
        if (! $aprovador) {
            return self::FAILURE;
        }

        $solicitante = $this->resolveSolicitante($aprovador);
        if (! $solicitante) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $incluirDemos = (bool) $this->option('incluir-demos');

        $endereco = $this->resolveEndereco($empresa);
        if (! $endereco && ! $dryRun) {
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Virada estoque · %s · fonte=%s · solicitante=%s · aprovador=%s%s%s',
            $codigoEmp,
            EstoqueViradaCatalogData::FONTE,
            $solicitante->email,
            $aprovador->email,
            $incluirDemos ? ' · +demos' : '',
            $dryRun ? ' · DRY-RUN' : ''
        ));

        $result = $service->popular($empresa, $solicitante, $aprovador, [
            'incluir_demos' => $incluirDemos,
            'set_minimos' => ! $this->option('sem-minimos'),
            'dry_run' => $dryRun,
            'endereco_id' => $endereco?->id,
        ]);

        foreach ($result['itens'] as $item) {
            $acao = $item['acao'];
            $codigo = $item['codigo'];
            $lotesInfo = isset($item['lotes']) ? sprintf(' · %d lote(s)', (int) $item['lotes']) : '';
            $line = match ($acao) {
                'aplicado' => sprintf(
                    '  ✓ %s → %s %s · %s / %s%s%s',
                    $codigo,
                    $item['qtde'],
                    $item['unidade'] ?? '',
                    $item['ajuste'] ?? '-',
                    $item['movimento'] ?? '-',
                    $lotesInfo,
                    ($item['fonte'] ?? '') === 'backfill_lotes' ? ' · backfill' : ''
                ),
                'dry_run' => sprintf('  · %s → %s %s (dry-run)', $codigo, $item['qtde'], $item['unidade'] ?? ''),
                'pulado' => sprintf('  – %s pulado: %s', $codigo, $item['motivo'] ?? ''),
                'faltando' => sprintf('  ? %s faltando: %s', $codigo, $item['motivo'] ?? ''),
                'erro' => sprintf('  ✗ %s erro: %s', $codigo, $item['motivo'] ?? ''),
                default => sprintf('  · %s %s', $codigo, $acao),
            };
            $this->line($line);
        }

        $this->newLine();
        $this->info(sprintf(
            'Resumo · aplicados=%d · pulados=%d · faltando=%d · erros=%d',
            $result['aplicados'],
            $result['pulados'],
            $result['faltando'],
            $result['erros']
        ));

        return $result['erros'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function resolveEndereco(Empresa $empresa): ?EstoqueEndereco
    {
        $ativos = EstoqueEndereco::query()
            ->where('empresa_id', $empresa->id)
            ->where('ativo', true);

        $codigo = trim((string) $this->option('endereco'));
        if ($codigo !== '') {
            $endereco = $ativos->where('codigo', $codigo)->first();
            if (! $endereco) {
                $this->error("Local {$codigo} não encontrado ou inativo em {$empresa->codigo}.");
            }

            return $endereco;
        }

        $primeiros = $ativos->orderBy('codigo')->limit(2)->get();
        if ($primeiros->count() === 1) {
            return $primeiros->first();
        }

        $this->error($primeiros->isEmpty()
            ? 'Nenhum local de estoque ativo. Cadastre um local ou rode erp:seed-estoque-enderecos.'
            : 'Informe o local da abertura com --endereco (ex.: --endereco='.$primeiros->first()->codigo.').');

        return null;
    }

    private function resolveAprovador(): ?User
    {
        $email = $this->option('aprovador')
            ?: (string) config('erp.admin_email', 'admin@rlp.com.br');

        $user = User::query()->where('email', $email)->where('ativo', true)->first();

        if (! $user) {
            $user = User::query()
                ->where('ativo', true)
                ->orderBy('id')
                ->get()
                ->first(fn (User $u) => $u->can('estoque.aprovar'));
        }

        if (! $user) {
            $this->error("Aprovador não encontrado (config: {$email}). Informe --aprovador=email.");

            return null;
        }

        if (! $user->can('estoque.aprovar')) {
            $this->error("{$user->email} sem permissão estoque.aprovar.");

            return null;
        }

        return $user;
    }

    private function resolveSolicitante(User $aprovador): ?User
    {
        $emailOpt = $this->option('solicitante');
        if ($emailOpt) {
            $user = User::query()->where('email', $emailOpt)->where('ativo', true)->first();
            if (! $user) {
                $this->error("Solicitante não encontrado: {$emailOpt}");

                return null;
            }
            if ((int) $user->id === (int) $aprovador->id) {
                $this->error('Solicitante não pode ser o mesmo aprovador (SoD).');

                return null;
            }
            if (! $user->can('estoque.escrever')) {
                $this->error("{$emailOpt} sem permissão estoque.escrever.");

                return null;
            }

            return $user;
        }

        $candidato = User::query()
            ->where('ativo', true)
            ->where('id', '!=', $aprovador->id)
            ->orderBy('id')
            ->get()
            ->first(fn (User $u) => $u->can('estoque.escrever'));

        if (! $candidato) {
            $this->error('Nenhum solicitante com estoque.escrever distinto do aprovador.');
            $this->line('Informe --solicitante=email ou garanta um usuário operacional (ex.: compras).');

            return null;
        }

        return $candidato;
    }
}
