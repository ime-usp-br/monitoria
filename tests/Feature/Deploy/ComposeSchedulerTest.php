<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ComposeSchedulerTest extends TestCase
{
    public function test_compose_tem_servico_scheduler_com_role_e_stop_grace_period()
    {
        $compose = Yaml::parseFile(base_path('docker-compose.yml'));

        $this->assertArrayHasKey('scheduler', $compose['services']);

        $scheduler = $compose['services']['scheduler'];
        $this->assertSame('scheduler', $scheduler['environment']['CONTAINER_ROLE']);
        $this->assertSame('90s', $scheduler['stop_grace_period']);
        $this->assertArrayHasKey('healthcheck', $scheduler);

        $worker = $compose['services']['worker'];
        $this->assertSame('90s', $worker['stop_grace_period']);
    }

    public function test_entrypoint_aceita_role_scheduler_e_env_example_nao_migra()
    {
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));

        $this->assertMatchesRegularExpression('/^\s*scheduler\)/m', $entrypoint);
        $this->assertStringContainsString('schedule:work', $entrypoint);
        $this->assertMatchesRegularExpression('/^RUN_MIGRATIONS=false$/m', file_get_contents(base_path('.env.example')));
    }

    public function test_watchdog_externo_verifica_heartbeat_fora_do_scheduler(): void
    {
        $compose = Yaml::parseFile(base_path('docker-compose.yml'));

        $this->assertArrayHasKey('watchdog', $compose['services']);

        $watchdog = $compose['services']['watchdog'];
        $this->assertSame('watchdog', $watchdog['environment']['CONTAINER_ROLE']);
        $this->assertSame(
            $compose['services']['scheduler']['image'],
            $watchdog['image'],
            'O watchdog deve usar a mesma imagem do scheduler.'
        );

        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));
        $this->assertMatchesRegularExpression('/^\s*watchdog\)/m', $entrypoint);
        $this->assertStringContainsString('monitoria:alerts', $entrypoint);
        $this->assertStringContainsString('SCHEDULER_WATCHDOG_INTERVAL', $entrypoint);

        // O scheduler em si não agenda o alerta que detectaria sua própria parada.
        $scheduler = $compose['services']['scheduler'];
        $this->assertArrayNotHasKey('command', $scheduler);
        $this->assertStringNotContainsString(
            "command('monitoria:alerts')",
            file_get_contents(base_path('app/Console/ScheduledTasks.php'))
        );
    }

    public function test_check_deploy_contract_passa_e_falha_sem_scheduler()
    {
        $script = base_path('scripts/check-deploy-contract.sh');

        $ok = new Process(['bash', $script, 'docker-compose.yml'], base_path());
        $ok->run();
        $this->assertSame(0, $ok->getExitCode(), $ok->getErrorOutput().$ok->getOutput());

        $temp = storage_path('framework/testing/docker-compose.no-scheduler.yml');
        if (! is_dir(dirname($temp))) {
            mkdir(dirname($temp), 0775, true);
        }

        file_put_contents(
            $temp,
            str_replace("\n  scheduler:\n", "\n  scheduler_removido:\n", file_get_contents(base_path('docker-compose.yml')))
        );

        $fail = new Process(['bash', $script, $temp], base_path());
        $fail->run();

        $this->assertNotSame(0, $fail->getExitCode());
        $this->assertStringContainsString('scheduler', $fail->getErrorOutput());
    }

    public function test_check_deploy_contract_rejeita_tag_movel()
    {
        $script = base_path('scripts/check-deploy-contract.sh');
        $temp = storage_path('framework/testing/docker-compose.mutable.yml');
        if (! is_dir(dirname($temp))) {
            mkdir(dirname($temp), 0775, true);
        }

        $compose = str_replace(
            '${IMAGE_TAG:?IMAGE_TAG imutável é obrigatório (sha-<commit>)}',
            '${IMAGE_TAG:-local}',
            file_get_contents(base_path('docker-compose.yml'))
        );
        file_put_contents($temp, $compose);

        $process = new Process(['bash', $script, $temp], base_path());
        $process->run();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('IMAGE_TAG:-', $process->getErrorOutput().$process->getOutput());
    }
}
