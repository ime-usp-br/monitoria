<?php

namespace Tests\Support\E2e;

use Illuminate\Support\ServiceProvider;

class E2eServiceProvider extends ServiceProvider
{
    /**
     * Em ambientes em que o ASE do asedocker não roda (por exemplo kernels
     * muito novos), o Replicado pode ser substituído por fixtures em JSON.
     * O alias precisa acontecer antes de qualquer uso de Uspdev\Replicado\DB.
     *
     * Este provider vive em `tests/Support/E2e` e só é registrado pelo
     * AppServiceProvider quando APP_ENV=testing e E2E_MODE=true. Em produção
     * (instalação --no-dev) o namespace `Tests\` nem é autoloadável.
     */
    public function register()
    {
        if (! filter_var(config('monitoria.e2e.mode'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! $this->app->environment('testing')) {
            throw new \RuntimeException('E2E_MODE só é permitido com APP_ENV=testing.');
        }

        if (! filter_var(config('monitoria.e2e.replicado_fake'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! class_exists('Uspdev\\Replicado\\DB', false)) {
            class_alias(FakeReplicadoDb::class, 'Uspdev\\Replicado\\DB');
        }
    }

    public function boot()
    {
        if (! $this->app->environment('testing')
            || ! filter_var(config('monitoria.e2e.mode'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $this->commands([E2eSeed::class]);
    }
}
