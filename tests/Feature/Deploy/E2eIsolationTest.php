<?php

namespace Tests\Feature\Deploy;

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\E2e\E2eSeed;
use Tests\Support\E2e\E2eServiceProvider;
use Tests\Support\E2e\FreezeE2eClock;
use Tests\TestCase;

class E2eIsolationTest extends TestCase
{
    public function test_suporte_e2e_vive_em_tests_e_fora_do_autoload_de_producao(): void
    {
        foreach ([
            'tests/Support/E2e/E2eSeed.php',
            'tests/Support/E2e/FakeReplicadoDb.php',
            'tests/Support/E2e/FreezeE2eClock.php',
            'tests/Support/E2e/E2eServiceProvider.php',
        ] as $file) {
            $this->assertFileExists(base_path($file));
        }

        foreach ([
            'app/Console/Commands/E2eSeed.php',
            'app/Support/E2e/FakeReplicadoDb.php',
            'app/Http/Middleware/FreezeE2eClock.php',
            'app/Providers/E2eServiceProvider.php',
        ] as $file) {
            $this->assertFileDoesNotExist(base_path($file));
        }

        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);

        $this->assertArrayHasKey('Tests\\', $composer['autoload-dev']['psr-4']);
        $this->assertArrayNotHasKey('Tests\\', $composer['autoload']['psr-4']);

        $this->assertStringContainsString('--no-dev', (string) file_get_contents(base_path('Dockerfile')));
        $this->assertStringNotContainsString('--no-dev', (string) file_get_contents(base_path('docker/e2e/Dockerfile.app')));
    }

    public function test_provider_e2e_nao_esta_no_bootstrap_geral(): void
    {
        $providers = require base_path('bootstrap/providers.php');

        $this->assertNotContains(E2eServiceProvider::class, $providers);
        $this->assertStringNotContainsString('E2eServiceProvider', (string) file_get_contents(base_path('config/app.php')));
    }

    public function test_sem_e2e_mode_nao_registra_comando_nem_middleware(): void
    {
        $commands = $this->app->make(Kernel::class)->all();

        $this->assertArrayNotHasKey('e2e:seed', $commands);
        $this->assertNotContains(FreezeE2eClock::class, $this->app->make('router')->getMiddlewareGroups()['web'] ?? []);
    }

    public function test_com_e2e_mode_true_o_comando_so_existe_em_testing(): void
    {
        config(['monitoria.e2e.mode' => true]);

        $this->app->register(E2eServiceProvider::class);

        $commands = $this->app->make(Kernel::class)->all();
        $this->assertArrayHasKey('e2e:seed', $commands);
        $this->assertSame(E2eSeed::class, $commands['e2e:seed']::class);
    }
}
