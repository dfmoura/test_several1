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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
