<?php

namespace Tests\Feature\Scenario;

use App\Support\DeploymentProfile;
use Illuminate\Support\Facades\File;

class DockerConfigTest extends ScenarioTestCase
{
    public function test_pool_php_fpm_versionado_e_referenciado_no_dockerfile(): void
    {
        $pool = base_path('docker/php/www.conf');

        $this->assertFileExists($pool);
        $content = File::get($pool);

        foreach (['pm = dynamic', 'pm.max_children', 'pm.start_servers', 'pm.max_requests', 'request_terminate_timeout'] as $setting) {
            $this->assertStringContainsString($setting, $content);
        }
    }

    public function test_perfil_de_duas_replicas_usa_estado_compartilhado(): void
    {
        $this->assertSame('file', DeploymentProfile::sessionDriver(1));
        $this->assertSame('file', DeploymentProfile::cacheDriver(1));
        $this->assertSame('local', DeploymentProfile::filesystemDriver(1));

        $this->assertSame('redis', DeploymentProfile::sessionDriver(2));
        $this->assertSame('redis', DeploymentProfile::cacheDriver(2));
        $this->assertSame('s3', DeploymentProfile::filesystemDriver(2));

        $this->assertSame('redis', DeploymentProfile::resolve('', 'redis'));
        $this->assertSame('array', DeploymentProfile::resolve('array', 'redis'));

        foreach (['session.php', 'cache.php', 'filesystems.php'] as $config) {
            $content = File::get(config_path($config));
            $this->assertStringContainsString('REPLICA_COUNT', $content, $config);
            $this->assertStringContainsString('DeploymentProfile', $content, $config);
        }

        $cache = File::get(config_path('cache.php'));
        $this->assertStringContainsString("'lock_connection' => 'default'", $cache);
    }

    public function test_perfil_escalado_resolve_config_real_com_duas_replicas(): void
    {
        // Reescreve o ambiente e reavalia os arquivos de config reais para
        // provar que REPLICA_COUNT chega ao config resolvido (não só ao texto).
        $this->withEnvironment([
            'REPLICA_COUNT' => '2',
            'SESSION_DRIVER' => '',
            'CACHE_DRIVER' => '',
            'FILESYSTEM_DRIVER' => '',
        ], function (): void {
            $session = require config_path('session.php');
            $cache = require config_path('cache.php');
            $filesystems = require config_path('filesystems.php');

            $this->assertSame('redis', $session['driver']);
            $this->assertSame('redis', $cache['default']);
            $this->assertSame('s3', $filesystems['default']);
            $this->assertSame('default', $cache['stores']['redis']['lock_connection']);
        });
    }

    public function test_perfil_single_server_resolve_config_real_com_uma_replica(): void
    {
        $this->withEnvironment([
            'REPLICA_COUNT' => '1',
            'SESSION_DRIVER' => '',
            'CACHE_DRIVER' => '',
            'FILESYSTEM_DRIVER' => '',
        ], function (): void {
            $session = require config_path('session.php');
            $cache = require config_path('cache.php');
            $filesystems = require config_path('filesystems.php');

            $this->assertSame('file', $session['driver']);
            $this->assertSame('file', $cache['default']);
            $this->assertSame('local', $filesystems['default']);
        });
    }

    public function test_override_explicito_tem_precedencia_sobre_o_perfil(): void
    {
        $this->withEnvironment([
            'REPLICA_COUNT' => '2',
            'SESSION_DRIVER' => 'array',
            'CACHE_DRIVER' => 'array',
            'FILESYSTEM_DRIVER' => 'local',
        ], function (): void {
            $session = require config_path('session.php');
            $cache = require config_path('cache.php');
            $filesystems = require config_path('filesystems.php');

            $this->assertSame('array', $session['driver']);
            $this->assertSame('array', $cache['default']);
            $this->assertSame('local', $filesystems['default']);
        });
    }

    public function test_perfil_escalado_tem_dependencias_reais_instaladas(): void
    {
        // O perfil de duas réplicas só é executável se o cliente Redis e o
        // adaptador S3 estiverem de fato disponíveis na imagem.
        $this->assertTrue(
            extension_loaded('redis') || class_exists(\Predis\Client::class),
            'REPLICA_COUNT>=2 exige cliente Redis (extensão redis ou predis/predis).'
        );

        $this->assertTrue(
            class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class),
            'REPLICA_COUNT>=2 exige league/flysystem-aws-s3-v3 para o disco s3.'
        );
    }

    public function test_stack_declara_timeouts_readiness_e_host_permitido(): void
    {
        $compose = File::get(base_path('docker-compose.yml'));

        foreach ([
            'REPLICA_COUNT',
            'DB_CONNECT_TIMEOUT',
            'BULKHEAD_AUTHENTICATED_PER_MINUTE',
            'monitoria:health --readiness',
            'condition: service_healthy',
        ] as $setting) {
            $this->assertStringContainsString($setting, $compose, $setting);
        }

        // O healthcheck roda no `web`, mas o TrustHosts é avaliado no `app`
        // (php-fpm). A variável precisa estar no anchor compartilhado por
        // app/worker/scheduler/watchdog, não apenas no serviço `web`.
        $anchorStart = strpos($compose, 'x-app-environment: &app-environment');
        $this->assertNotFalse($anchorStart, 'anchor x-app-environment ausente');

        $anchorEnd = strpos($compose, "\nservices:", $anchorStart);
        $this->assertNotFalse($anchorEnd, 'delimitador services ausente');

        $appEnvironment = substr($compose, $anchorStart, $anchorEnd - $anchorStart);
        $this->assertStringContainsString(
            'HEALTHCHECK_HOST: ${HEALTHCHECK_HOST:-}',
            $appEnvironment,
            'HEALTHCHECK_HOST deve integrar o anchor x-app-environment usado pelo serviço app.'
        );

        $database = File::get(config_path('database.php'));
        $this->assertStringContainsString("env('DB_CONNECT_TIMEOUT', 5)", $database);
        $this->assertStringContainsString('PDO::ATTR_TIMEOUT', $database);
        $this->assertStringContainsString("'connect_timeout'", $database);

        $script = File::get(base_path('scripts/healthcheck.sh'));
        $this->assertStringContainsString('Host: ${HEALTHCHECK_HOST}', $script);
        $this->assertStringContainsString('/ready', $script);
        $this->assertStringContainsString('--readiness', $script);
    }

    public function test_release_usa_artefato_imutavel_e_contrato_unico(): void
    {
        $compose = File::get(base_path('docker-compose.yml'));

        $this->assertStringNotContainsString('IMAGE_TAG:-local', $compose);
        $this->assertStringContainsString('${IMAGE_TAG:?', $compose);
        $this->assertStringContainsString('${IMAGE_REGISTRY:?', $compose);

        $env = File::get(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^IMAGE_TAG=sha-[0-9a-f]{40}$/m', $env);
        $this->assertMatchesRegularExpression('/^IMAGE_REGISTRY=[^\s]+$/m', $env);

        $contract = File::get(base_path('deploy/contract.vars'));
        $documented = [
            'REPLICADO_TIMEOUT',
            'REPLICADO_RETRY',
            'REPLICADO_CACHE_TTL',
            'REPLICADO_NEGATIVE_TTL',
            'HEALTH_QUEUE_MAX_AGE',
            'HEALTH_FAILED_JOBS_WINDOW',
        ];

        foreach ($documented as $var) {
            $this->assertMatchesRegularExpression('/^app\s+'.preg_quote($var, '/').'$/m', $contract, $var);
            $this->assertStringContainsString($var.':', $compose, $var);
            $this->assertStringContainsString($var.'=', $env, $var);
        }

        $dockerfile = File::get(base_path('Dockerfile'));
        foreach ([
            'org.opencontainers.image.revision',
            'org.opencontainers.image.version',
            'org.opencontainers.image.source',
            'ARG VCS_REF',
        ] as $marker) {
            $this->assertStringContainsString($marker, $dockerfile, $marker);
        }

        foreach ([
            'deploy/iac/release.sh',
            'deploy/iac/deploy.sh',
            'deploy/iac/rollback.sh',
            'deploy/iac/network.sh',
            'deploy/iac/host-preflight.sh',
        ] as $script) {
            $this->assertFileExists(base_path($script));
        }
    }

    public function test_todos_os_servicos_declaram_limites_e_reservas_de_recursos(): void
    {
        $compose = File::get(base_path('docker-compose.yml'));

        foreach (['app', 'worker', 'scheduler', 'watchdog', 'web'] as $service) {
            $block = $this->serviceBlock($compose, $service);

            $this->assertStringContainsString('deploy:', $block, "{$service}: deploy ausente");
            $this->assertStringContainsString('limits:', $block, "{$service}: limits ausente");
            $this->assertStringContainsString('reservations:', $block, "{$service}: reservations ausente");
            $this->assertMatchesRegularExpression('/limits:\s*\n\s+cpus:/', $block, "{$service}: limite de CPU ausente");
            $this->assertMatchesRegularExpression('/limits:\s*\n\s+cpus:[^\n]*\n\s+memory:/', $block, "{$service}: limite de RAM ausente");
            $this->assertMatchesRegularExpression('/reservations:\s*\n\s+cpus:/', $block, "{$service}: reserva de CPU ausente");
            $this->assertStringContainsString('memory:', $block, "{$service}: memória ausente");
        }
    }

    public function test_servicos_tem_labels_de_custo_e_escala_configuravel(): void
    {
        $compose = File::get(base_path('docker-compose.yml'));

        foreach (['app', 'worker', 'scheduler', 'watchdog', 'web'] as $service) {
            $block = $this->serviceBlock($compose, $service);

            $this->assertStringContainsString('monitoria.cost-center', $block, "{$service}: label de custo ausente");
            $this->assertStringContainsString('monitoria.environment', $block, "{$service}: label de ambiente ausente");
            $this->assertStringContainsString('monitoria.service:', $block, "{$service}: label de serviço ausente");
        }

        // Scale-to-zero de processos assíncronos em ambiente não produtivo.
        foreach (['WORKER_REPLICAS', 'SCHEDULER_REPLICAS', 'WATCHDOG_REPLICAS'] as $variable) {
            $this->assertStringContainsString($variable, $compose, $variable);
        }

        $docs = File::get(base_path('docs/deploy/README.md'));
        $this->assertStringContainsString('Scale-to-zero', $docs);
        $this->assertStringContainsString('WORKER_REPLICAS=0', $docs);
        $this->assertStringContainsString('monitoria:prune-operational-data', $docs);
    }

    public function test_pool_fpm_recalibrado_para_o_limite_do_container(): void
    {
        $pool = File::get(base_path('docker/php/www.conf'));

        $this->assertMatchesRegularExpression('/^pm\.max_children = 12$/m', $pool);
        $this->assertStringNotContainsString('pm.max_children = 20', $pool);
        $this->assertStringContainsString('(1024-128)/60', $pool);
    }

    private function serviceBlock(string $compose, string $service): string
    {
        $pattern = '/^  '.preg_quote($service, '/').':\s*\n(.*?)(?=^  [a-zA-Z0-9_-]+:\s*$|^networks:\s*$)/ms';

        $this->assertSame(1, preg_match($pattern, $compose, $matches), "Serviço {$service} não encontrado no compose.");

        return $matches[1];
    }

    /**
     * Executa o callback com variáveis de ambiente temporárias visíveis ao
     * helper `env()` e restaura o estado anterior ao final.
     *
     * @param  array<string, string>  $values
     */
    private function withEnvironment(array $values, callable $callback): void
    {
        $saved = [];

        foreach ($values as $key => $value) {
            $saved[$key] = [
                'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
                'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            ];

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        try {
            $callback();
        } finally {
            foreach ($saved as $key => $original) {
                if ($original['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $original['env'];
                }

                if ($original['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $original['server'];
                }
            }
        }
    }
}
