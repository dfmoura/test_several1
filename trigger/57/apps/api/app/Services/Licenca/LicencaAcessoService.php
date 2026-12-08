<?php

namespace App\Services\Licenca;

use App\Models\LicencaEstado;
use App\Models\LicencaFatura;
use App\Models\User;
use Illuminate\Support\Carbon;

final class LicencaAcessoService
{
    public function __construct(
        private readonly LicencaCatalogoService $catalogo,
    ) {}

    public function enforceAtivo(): bool
    {
        return (bool) config('literp.licenca.enforce', false);
    }

    public function alertaDias(): int
    {
        return max(1, (int) config('literp.licenca.alerta_dias', 7));
    }

    public function estado(): LicencaEstado
    {
        $row = LicencaEstado::query()->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        return LicencaEstado::query()->create([]);
    }

    public function marcarPrimeiroLoginSePreciso(): LicencaEstado
    {
        $estado = $this->estado();
        if ($estado->primeiro_login_em === null) {
            $estado->primeiro_login_em = now();
            if ($estado->ciclo_inicio === null) {
                $estado->ciclo_inicio = now()->toDateString();
                $estado->ciclo_fim = now()->addMonth()->toDateString();
            }
            $estado->save();
        }

        return $estado->fresh() ?? $estado;
    }

    /**
     * Snapshot para login /me / banner.
     *
     * @return array{
     *   enforce: bool,
     *   status: 'ok'|'aviso'|'bloqueado'|'desligado',
     *   dias_restantes: ?int,
     *   mensagem: ?string,
     *   cobranca_driver: string,
     *   fatura: ?array<string, mixed>
     * }
     */
    public function snapshot(?User $user = null): array
    {
        $driver = strtolower(trim((string) config('literp.licenca.cobranca_driver', 'fake')));

        if (! $this->enforceAtivo()) {
            return [
                'enforce' => false,
                'status' => 'desligado',
                'dias_restantes' => null,
                'mensagem' => null,
                'cobranca_driver' => $driver,
                'fatura' => null,
            ];
        }

        if ($user?->isPlataforma()) {
            return [
                'enforce' => true,
                'status' => 'ok',
                'dias_restantes' => null,
                'mensagem' => 'Operador da plataforma — bypass de bloqueio.',
                'cobranca_driver' => $driver,
                'fatura' => null,
            ];
        }

        $aberta = LicencaFatura::query()
            ->with('itens')
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->orderBy('vencimento')
            ->first();

        $hoje = now()->startOfDay();
        $estado = $this->estado();
        $cicloFim = $estado->ciclo_fim?->copy()->startOfDay();

        // Fail-closed: ciclo acabou e ainda não há fatura aberta (job/login devem emitir).
        if (! $aberta && $cicloFim && $hoje->gt($cicloFim)) {
            return [
                'enforce' => true,
                'status' => 'bloqueado',
                'dias_restantes' => (int) $hoje->diffInDays($cicloFim, false),
                'mensagem' => 'Ciclo de uso vencido. Quite a mensalidade para liberar o sistema.',
                'cobranca_driver' => $driver,
                'fatura' => null,
            ];
        }

        if (! $aberta) {
            return [
                'enforce' => true,
                'status' => 'ok',
                'dias_restantes' => $cicloFim
                    ? (int) $hoje->diffInDays($cicloFim, false)
                    : null,
                'mensagem' => null,
                'cobranca_driver' => $driver,
                'fatura' => null,
            ];
        }

        $venc = $aberta->vencimento->copy()->startOfDay();
        $dias = (int) $hoje->diffInDays($venc, false);

        if ($dias < 0) {
            return [
                'enforce' => true,
                'status' => 'bloqueado',
                'dias_restantes' => $dias,
                'mensagem' => 'Mensalidade vencida. Quite para liberar o sistema.',
                'cobranca_driver' => $driver,
                'fatura' => $this->faturaDto($aberta),
            ];
        }

        if ($dias <= $this->alertaDias()) {
            return [
                'enforce' => true,
                'status' => 'aviso',
                'dias_restantes' => $dias,
                'mensagem' => $dias === 0
                    ? 'A mensalidade vence hoje. Após o vencimento o sistema fica bloqueado até o pagamento.'
                    : "A mensalidade vence em {$dias} dia(s). Após essa data o sistema fica bloqueado até o pagamento.",
                'cobranca_driver' => $driver,
                'fatura' => $this->faturaDto($aberta),
            ];
        }

        return [
            'enforce' => true,
            'status' => 'ok',
            'dias_restantes' => $dias,
            'mensagem' => null,
            'cobranca_driver' => $driver,
            'fatura' => $this->faturaDto($aberta),
        ];
    }

    public function bloqueado(?User $user = null): bool
    {
        return $this->snapshot($user)['status'] === 'bloqueado';
    }

    /**
     * @return array<string, mixed>
     */
    public function faturaDto(LicencaFatura $f): array
    {
        $f->loadMissing('itens');

        return [
            'id' => $f->id,
            'codigo' => $f->codigo,
            'competencia' => $f->competencia,
            'vencimento' => $f->vencimento?->toDateString(),
            'status' => $f->status,
            'total' => number_format((float) $f->total, 2, '.', ''),
            'inclui_implantacao' => (bool) $f->inclui_implantacao,
            'vencida' => $f->vencida(),
            'pix_copia_cola' => $f->pix_copia_cola,
            'linha_digitavel' => $f->linha_digitavel,
            'qr_url' => $f->qr_url,
            'pix_qr_base64' => $f->pix_qr_base64,
            'tem_boleto_pdf' => filled($f->inter_codigo_solicitacao)
                && ! str_starts_with(strtoupper((string) $f->inter_codigo_solicitacao), 'FAKE-'),
            'inter_oficial' => filled($f->inter_codigo_solicitacao)
                && ! str_starts_with(strtoupper((string) $f->inter_codigo_solicitacao), 'FAKE-'),
            'itens' => $f->itens->map(fn ($i) => [
                'tipo' => $i->tipo,
                'descricao' => $i->descricao,
                'valor' => number_format((float) $i->valor, 2, '.', ''),
            ])->values()->all(),
        ];
    }

    public function catalogoDto(): array
    {
        $c = $this->catalogo->singleton();

        return [
            'valor_mensalidade' => number_format((float) $c->valor_mensalidade, 2, '.', ''),
            'valor_implantacao' => number_format((float) $c->valor_implantacao, 2, '.', ''),
            'descricao_mensalidade' => $c->descricao_mensalidade,
            'descricao_implantacao' => $c->descricao_implantacao,
            'implantacao_cobrada' => (bool) $c->implantacao_cobrada,
            'ciclo' => $c->ciclo,
        ];
    }
}
