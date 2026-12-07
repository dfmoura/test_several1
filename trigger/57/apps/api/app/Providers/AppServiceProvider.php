<?php

namespace App\Providers;

use App\Services\Cnpj\BrasilApiCnpjLookup;
use App\Services\Cnpj\CnpjLookupPort;
use App\Services\Dfe\DfeDistribuicaoClient;
use App\Services\Dfe\DfeDistribuicaoPort;
use App\Services\Dfe\FakeDfeDistribuicaoClient;
use App\Services\Dfe\LocalDfeDistribuicaoAdapter;
use App\Services\Dfe\SefazDfeDistribuicaoAdapter;
use App\Services\Dfe\SefazNfeDistribuicaoClient;
use App\Services\Fiscal\Sefaz\FakeNfeSefazClient;
use App\Services\Fiscal\Sefaz\NfeSefazClient;
use App\Services\Fiscal\Sefaz\SefazNfeClient;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Cobranca\HttpInterCobrancaClient;
use App\Services\Cobranca\InterCobrancaClient;
use App\Services\Frete\FakeSuperFreteClient;
use App\Services\Frete\HttpSuperFreteClient;
use App\Services\Frete\SuperFreteClient;
use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CnpjLookupPort::class, BrasilApiCnpjLookup::class);

        $this->app->bind(DfeDistribuicaoClient::class, function ($app) {
            $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));

            return $driver === 'fake'
                ? $app->make(FakeDfeDistribuicaoClient::class)
                : $app->make(SefazNfeDistribuicaoClient::class);
        });

        $this->app->bind(DfeDistribuicaoPort::class, function ($app) {
            $stage = strtolower((string) config('literp.stage', 'local'));
            $ok = config('literp.dfe.stages_permitidos', ['homolog', 'production']);

            if (is_array($ok) && in_array($stage, $ok, true)) {
                return $app->make(SefazDfeDistribuicaoAdapter::class);
            }

            return $app->make(LocalDfeDistribuicaoAdapter::class);
        });

        $this->app->bind(NfeSefazClient::class, function ($app) {
            $driver = strtolower((string) config('literp.nfe.driver', 'sefaz'));

            return $driver === 'fake'
                ? $app->make(FakeNfeSefazClient::class)
                : $app->make(SefazNfeClient::class);
        });

        $this->app->bind(SuperFreteClient::class, function ($app) {
            // BL-043: driver efetivo = cofre → .env (sem quebrar lab atual).
            $driver = $app->make(IntegracaoCredencialService::class)->driverSuperfrete();

            return in_array($driver, ['sandbox', 'production'], true)
                ? $app->make(HttpSuperFreteClient::class)
                : $app->make(FakeSuperFreteClient::class);
        });

        $this->app->bind(InterCobrancaClient::class, function ($app) {
            $driver = $app->make(IntegracaoCredencialService::class)->driverCobranca();

            return in_array($driver, ['sandbox', 'production'], true)
                ? $app->make(HttpInterCobrancaClient::class)
                : $app->make(FakeInterCobrancaClient::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePublicRateLimiters();
    }

    /**
     * Limiters nomeados: chave inclui o nome → show/polling/cobrança não compartilham balde.
     */
    private function configurePublicRateLimiters(): void
    {
        RateLimiter::for('publico-checkout-show', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        RateLimiter::for('publico-checkout-frete', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        RateLimiter::for('publico-checkout-cobranca', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('publico-checkout-sync', function (Request $request) {
            // Polling ~8s no front; margem para 1–2 abas.
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('publico-checkout-simular', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('webhook-inter', function (Request $request) {
            return Limit::perMinute(120)->by($request->ip());
        });

        RateLimiter::for('sefaz-acao', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(8)->by($user ? 'u:'.$user->id : $request->ip());
        });

        RateLimiter::for('consulta-externa', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(20)->by($user ? 'u:'.$user->id : $request->ip());
        });
    }
}
