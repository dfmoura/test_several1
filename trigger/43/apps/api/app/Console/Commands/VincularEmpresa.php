<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\User;
use App\Support\PlatformRbac;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ops: anexa EMP existente ao usuário (empresa_user) sem reabrir CNPJ.
 * Uso típico: EMP seed/oficial órfã (ex. UDI EMP-00002) → conta FLEXOERP real.
 */
class VincularEmpresa extends Command
{
    protected $signature = 'plataforma:vincular-empresa
                            {email : E-mail do usuário FLEXOERP}
                            {--cnpj= : CNPJ da EMP (14 dígitos ou mascarado)}
                            {--codigo= : Código da EMP (ex. EMP-00002)}
                            {--ativar-venda : Liga venda_ativa na EMP}
                            {--dry-run : Inventaria; não altera nada}
                            {--force : Executa sem confirmação}';

    protected $description = 'Vincula EMP existente ao usuário (pivot) sem recriar CNPJ';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('E-mail inválido.');

            return self::FAILURE;
        }

        $cnpjOpt = preg_replace('/\D/', '', (string) $this->option('cnpj')) ?? '';
        $codigoOpt = strtoupper(trim((string) $this->option('codigo')));

        if ($cnpjOpt === '' && $codigoOpt === '') {
            $this->error('Informe --cnpj=… ou --codigo=EMP-…');

            return self::FAILURE;
        }
        if ($cnpjOpt !== '' && strlen($cnpjOpt) !== 14) {
            $this->error('CNPJ deve conter 14 dígitos.');

            return self::FAILURE;
        }

        $user = User::withTrashed()->where('email', $email)->first();
        if ($user === null) {
            $this->error("Usuário não encontrado: {$email}");

            return self::FAILURE;
        }
        if ($user->trashed()) {
            $this->error('Usuário está excluído. Restaure antes de vincular.');

            return self::FAILURE;
        }
        if ($user->hasRole(PlatformRbac::ROLE)) {
            $this->error('Operador TRIGGER não recebe vínculo de EMP operacional.');

            return self::FAILURE;
        }
        if (! $user->ativo) {
            $this->warn('Atenção: usuário está inativo.');
        }

        $query = Empresa::withTrashed()->newQuery();
        if ($cnpjOpt !== '') {
            $query->where('cnpj', $cnpjOpt);
        }
        if ($codigoOpt !== '') {
            $query->where('codigo', $codigoOpt);
        }

        $empresa = $query->first();
        if ($empresa === null) {
            $this->error('Empresa não encontrada com os filtros informados.');

            return self::FAILURE;
        }
        if ($empresa->trashed()) {
            $this->error("Empresa {$empresa->codigo} está excluída. Restaure antes de vincular.");

            return self::FAILURE;
        }
        if ($cnpjOpt !== '' && $codigoOpt !== '' && (
            (string) $empresa->cnpj !== $cnpjOpt || (string) $empresa->codigo !== $codigoOpt
        )) {
            $this->error('CNPJ e código não correspondem à mesma empresa.');

            return self::FAILURE;
        }

        $jaVinculado = $user->empresas()->where('empresas.id', $empresa->id)->exists();
        $vinculosAtuais = $user->empresas()
            ->orderBy('empresas.codigo')
            ->get(['empresas.id', 'empresas.codigo', 'empresas.cnpj', 'empresas.nome_fantasia']);

        $this->info("Usuário: {$user->codigo}  {$user->email}  ativo=".($user->ativo ? 'sim' : 'não'));
        $this->info("Empresa: {$empresa->codigo}  CNPJ={$empresa->cnpj}  {$empresa->razao_social}");
        $this->line('  situacao='.$empresa->situacao
            .'  venda_ativa='.($empresa->venda_ativa ? 'sim' : 'não')
            .'  estoque_ativo='.($empresa->estoque_ativo ? 'sim' : 'não'));
        $this->line('  vínculo atual: '.($jaVinculado ? 'SIM' : 'NÃO'));
        $this->line('  EMPs do usuário ('. $vinculosAtuais->count().'):');
        foreach ($vinculosAtuais as $row) {
            $this->line("    - {$row->codigo}  {$row->cnpj}  ".($row->nome_fantasia ?: ''));
        }

        $this->comment('Movimento (informativo):');
        foreach ($this->contagensMovimento((int) $empresa->id) as $tabela => $n) {
            $this->line("  {$tabela}: {$n}");
        }

        $ativarVenda = (bool) $this->option('ativar-venda');
        if ($ativarVenda && $empresa->venda_ativa) {
            $this->line('  --ativar-venda: venda_ativa já está ligada.');
        } elseif ($ativarVenda) {
            $this->line('  --ativar-venda: ligará venda_ativa.');
        }

        if ((bool) $this->option('dry-run')) {
            $this->warn('Dry-run: nenhuma alteração.');

            return self::SUCCESS;
        }

        if ($jaVinculado && ! $ativarVenda) {
            $this->info('Nada a fazer: vínculo já existe e --ativar-venda não foi pedido.');

            return self::SUCCESS;
        }

        if (! (bool) $this->option('force') && ! $this->confirm('Vincular esta EMP ao usuário?', false)) {
            $this->warn('Cancelado.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($user, $empresa, $jaVinculado, $ativarVenda) {
            if (! $jaVinculado) {
                $temPadrao = $user->empresas()->wherePivot('padrao', true)->exists()
                    || $user->empresa_default_id !== null;
                $user->empresas()->syncWithoutDetaching([
                    $empresa->id => ['padrao' => ! $temPadrao],
                ]);
                if (! $temPadrao && $user->empresa_default_id === null) {
                    $user->forceFill(['empresa_default_id' => $empresa->id])->save();
                }
            }

            if ($ativarVenda && ! $empresa->venda_ativa) {
                $empresa->forceFill(['venda_ativa' => true])->save();
            }
        });

        $fresh = $user->fresh(['empresas']);
        $empFresh = $empresa->fresh();
        $this->info('OK: vínculo aplicado.');
        $this->line('  EMPs agora: '.$fresh->empresas->pluck('codigo')->sort()->implode(', '));
        $this->line('  venda_ativa='.($empFresh?->venda_ativa ? 'sim' : 'não'));

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>
     */
    private function contagensMovimento(int $empresaId): array
    {
        $tabelas = [
            'orcamentos',
            'pedidos',
            'ordens_compra',
            'parceiros',
            'titulos',
        ];
        $out = [];
        foreach ($tabelas as $tabela) {
            if (! Schema::hasTable($tabela)) {
                continue;
            }
            $out[$tabela] = (int) DB::table($tabela)->where('empresa_id', $empresaId)->count();
        }

        return $out;
    }
}
