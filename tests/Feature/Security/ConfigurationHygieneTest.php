<?php

namespace Tests\Feature\Security;

use App\Providers\AppServiceProvider;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\TestCase;

class ConfigurationHygieneTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function runtimeFiles(): array
    {
        $files = [];

        foreach (['app', 'routes', 'resources', 'bootstrap'] as $directory) {
            $path = base_path($directory);

            if (! is_dir($path)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && in_array($file->getExtension(), ['php', 'blade.php'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }

    public function test_runtime_code_never_calls_env_outside_config(): void
    {
        $violations = [];

        foreach ($this->runtimeFiles() as $file) {
            if (preg_match('/\benv\s*\(/', (string) file_get_contents($file), $matches, PREG_OFFSET_CAPTURE)) {
                $violations[] = str_replace(base_path().'/', '', $file).':'.$matches[0][1];
            }
        }

        $this->assertSame([], $violations, 'Use config() em runtime; env() só é permitido em config/*.php.');
    }

    public function test_global_mail_redirect_was_removed(): void
    {
        foreach ($this->runtimeFiles() as $file) {
            $this->assertStringNotContainsString(
                'alwaysTo',
                (string) file_get_contents($file),
                'Mail::alwaysTo não pode existir no runtime: '.$file
            );
        }
    }

    public function test_env_example_does_not_expose_mail_dev_test(): void
    {
        $this->assertStringNotContainsString('MAIL_DEV_TEST', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_production_boot_rejects_debug_true(): void
    {
        $this->expectException(RuntimeException::class);

        $this->bootInProduction(['app.debug' => true]);
    }

    public function test_production_boot_rejects_missing_required_secrets(): void
    {
        $this->expectException(RuntimeException::class);

        $this->bootInProduction([
            'app.debug' => false,
            'app.key' => '',
            'certificate.secretaria_email' => '',
            'services.external_report.token' => '',
        ]);
    }

    public function test_production_boot_accepts_valid_configuration(): void
    {
        $this->bootInProduction([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
        ]);

        $this->addToAssertionCount(1);
    }

    public function test_production_boot_rejects_app_url_without_https(): void
    {
        $this->assertBootFailsWith('APP_URL', ['app.url' => 'http://monitoria.example.com']);
    }

    public function test_production_boot_rejects_force_https_disabled(): void
    {
        $this->assertBootFailsWith('FORCE_HTTPS', ['monitoria.force_https' => false]);
    }

    public function test_production_boot_rejects_senhaunica_dev(): void
    {
        $this->assertBootFailsWith('SENHAUNICA_DEV', [
            'senhaunica.dev' => 'http://senhaunica:3141/wsusuario/oauth',
        ]);
    }

    public function test_production_boot_rejects_senhaunica_debug(): void
    {
        $this->assertBootFailsWith('SENHAUNICA_DEBUG', ['senhaunica.debug' => true]);
    }

    public function test_production_boot_rejects_enabled_impersonation(): void
    {
        $this->assertBootFailsWith('SENHAUNICA_DISABLE_LOGINAS', [
            'senhaunica.disableLoginas' => false,
        ]);
    }

    public function test_production_boot_rejects_wildcard_trusted_proxies(): void
    {
        $this->assertBootFailsWith('TRUSTED_PROXIES', ['monitoria.trusted_proxies' => ['*']]);
    }

    public function test_production_boot_rejects_insecure_mail_encryption(): void
    {
        $this->assertBootFailsWith('MAIL_ENCRYPTION', [
            'mail.mailers.smtp.encryption' => null,
        ]);
    }

    public function test_production_boot_rejects_mysql_without_tls(): void
    {
        $this->assertBootFailsWith('MYSQL_ATTR_SSL_CA', [
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.options' => [\PDO::ATTR_TIMEOUT => 5],
        ]);
    }

    public function test_production_boot_rejects_postgres_without_tls(): void
    {
        $this->assertBootFailsWith('PostgreSQL', [
            'database.default' => 'pgsql',
            'database.connections.pgsql.driver' => 'pgsql',
            'database.connections.pgsql.sslmode' => 'prefer',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function assertBootFailsWith(string $needle, array $overrides): void
    {
        try {
            $this->bootInProduction($overrides);
            $this->fail('Boot deveria falhar em produção com configuração insegura.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($needle, $exception->getMessage());
        }
    }

    private function mysqlTlsCaKey(): int
    {
        return defined('PDO::MYSQL_ATTR_SSL_CA')
            ? (int) constant('PDO::MYSQL_ATTR_SSL_CA')
            : 1009;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function bootInProduction(array $overrides): void
    {
        $values = array_merge([
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'monitoria.app_env' => 'production',
            'certificate.secretaria_email' => 'secretaria@ime.usp.br',
            'services.external_report.token' => 'token-de-teste',
            'app.url' => 'https://monitoria.example.com',
            'monitoria.force_https' => true,
            'senhaunica.dev' => 'no',
            'senhaunica.debug' => false,
            'senhaunica.disableLoginas' => true,
            'monitoria.trusted_proxies' => ['127.0.0.1', '::1'],
            'mail.mailers.smtp.encryption' => 'tls',
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.options' => [
                $this->mysqlTlsCaKey() => '/etc/ssl/certs/ca-certificates.crt',
            ],
        ], $overrides);

        $originalEnv = $this->app['env'];
        $originalConfig = [];

        foreach (array_keys($values) as $key) {
            $originalConfig[$key] = config($key);
        }

        $this->app['env'] = 'production';
        config($values);

        try {
            (new AppServiceProvider($this->app))->boot();
        } finally {
            $this->app['env'] = $originalEnv;
            config($originalConfig);
        }
    }
}
