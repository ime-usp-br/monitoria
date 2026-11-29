<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ComposeSchedulerTest extends TestCase
{
    public function test_compose_tem_servico_scheduler_com_role_e_stop_grace_period()
    {
        if (! is_file(base_path('docker-compose.yml'))) {
            $this->markTestSkipped('docker-compose.yml não é copiado para a imagem de teste; validado por make prod-check/CI no host.');
        }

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

    public function test_check_deploy_contract_passa_e_falha_sem_scheduler()
    {
        if (! is_file(base_path('docker-compose.yml'))) {
            $this->markTestSkipped('docker-compose.yml não é copiado para a imagem de teste; validado por make prod-check/CI no host.');
        }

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
}
