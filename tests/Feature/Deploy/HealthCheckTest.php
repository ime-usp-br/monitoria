<?php

namespace Tests\Feature\Deploy;

use App\Console\ScheduledTasks;
use App\Services\HealthCheckService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoria_health_completo_retorna_sucesso_com_ambiente_saudavel(): void
    {
        app(ScheduledTasks::class)->touchHeartbeat();

        $this->artisan('monitoria:health')
            ->expectsOutputToContain('banco de dados')
            ->expectsOutputToContain('fila')
            ->expectsOutputToContain('storage')
            ->expectsOutputToContain('scheduler')
            ->expectsOutputToContain('failed_jobs')
            ->assertExitCode(0);
    }

    public function test_scheduler_only_falha_sem_heartbeat_e_passa_depois(): void
    {
        @unlink(HealthCheckService::heartbeatPath());

        $this->artisan('monitoria:health --scheduler-only')
            ->expectsOutputToContain('heartbeat ausente')
            ->assertExitCode(1);

        app(ScheduledTasks::class)->touchHeartbeat();

        $this->artisan('monitoria:health --scheduler-only')
            ->expectsOutputToContain('scheduler')
            ->assertExitCode(0);
    }

    public function test_failed_jobs_recentes_fazem_o_healthcheck_falhar(): void
    {
        app(ScheduledTasks::class)->touchHeartbeat();

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: falha simulada',
            'failed_at' => now(),
        ]);

        $checks = app(HealthCheckService::class)->run();
        $failed = collect($checks)->firstWhere('name', 'failed_jobs');

        $this->assertFalse($failed['ok']);
        $this->assertStringContainsString('1 falha', $failed['message']);

        $this->artisan('monitoria:health')->assertExitCode(1);
    }

    public function test_fila_com_job_antigo_faz_o_healthcheck_falhar(): void
    {
        $original = config('queue.default');
        config(['queue.default' => 'database']);

        try {
            DB::table('jobs')->insert([
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => now()->subHours(3)->timestamp,
                'created_at' => now()->subHours(3)->timestamp,
            ]);

            $check = app(HealthCheckService::class)->checkQueue();

            $this->assertFalse($check['ok']);
            $this->assertStringContainsString('pendente', $check['message']);
        } finally {
            config(['queue.default' => $original]);
        }
    }

    public function test_storage_nao_gravavel_faz_o_healthcheck_falhar(): void
    {
        config(['monitoria.health.probe_path' => '/proc/monitoria-health-probe.txt']);

        $check = app(HealthCheckService::class)->checkStorage();

        $this->assertFalse($check['ok']);
    }

    public function test_alerta_de_scheduler_sem_heartbeat_e_de_failed_jobs(): void
    {
        @unlink(HealthCheckService::heartbeatPath());

        $this->artisan('monitoria:alerts --dry-run')
            ->expectsOutputToContain('heartbeat ausente')
            ->assertExitCode(1);
    }

    public function test_readiness_verifica_apenas_banco_e_fila(): void
    {
        $checks = app(HealthCheckService::class)->readiness();

        $this->assertSame(['banco de dados', 'fila'], array_column($checks, 'name'));
        $this->assertTrue(app(HealthCheckService::class)->isReady());

        $this->artisan('monitoria:health --readiness')
            ->expectsOutputToContain('banco de dados')
            ->expectsOutputToContain('fila')
            ->doesntExpectOutputToContain('scheduler')
            ->assertExitCode(0);
    }

    public function test_up_nao_e_prova_de_prontidao_quando_fila_indisponivel(): void
    {
        $this->get('/up')->assertOk();

        $original = config('queue.default');
        config(['queue.default' => 'driver-inexistente']);

        try {
            $this->get('/ready')
                ->assertStatus(503)
                ->assertJson([
                    'ready' => false,
                    'checks' => [
                        ['name' => 'banco de dados', 'ok' => true],
                        ['name' => 'fila', 'ok' => false],
                    ],
                ]);

            $this->artisan('monitoria:health --readiness')->assertExitCode(1);
        } finally {
            config(['queue.default' => $original]);
        }
    }

    public function test_readiness_falha_quando_banco_indisponivel(): void
    {
        $original = config('database.default');

        config([
            'database.connections.readiness_broken' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => '1',
                'database' => 'inexistente',
                'username' => 'inexistente',
                'password' => 'inexistente',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'options' => [\PDO::ATTR_TIMEOUT => 1],
            ],
            'database.default' => 'readiness_broken',
        ]);
        DB::purge('readiness_broken');

        try {
            $check = app(HealthCheckService::class)->checkDatabase();

            $this->assertFalse($check['ok']);
            $this->artisan('monitoria:health --readiness')->assertExitCode(1);
        } finally {
            config(['database.default' => $original]);
            DB::purge('readiness_broken');
        }
    }
}
