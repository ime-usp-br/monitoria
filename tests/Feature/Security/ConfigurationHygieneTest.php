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
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'certificate.secretaria_email' => 'secretaria@ime.usp.br',
            'services.external_report.token' => 'token-de-teste',
        ]);

        $this->addToAssertionCount(1);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function bootInProduction(array $overrides): void
    {
        $originalEnv = $this->app['env'];
        $originalConfig = [
            'app.debug' => config('app.debug'),
            'app.key' => config('app.key'),
            'monitoria.app_env' => config('monitoria.app_env'),
            'certificate.secretaria_email' => config('certificate.secretaria_email'),
            'services.external_report.token' => config('services.external_report.token'),
        ];

        $this->app['env'] = 'production';

        config(array_merge([
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'monitoria.app_env' => 'production',
            'certificate.secretaria_email' => 'secretaria@ime.usp.br',
            'services.external_report.token' => 'token-de-teste',
        ], $overrides));

        try {
            (new AppServiceProvider($this->app))->boot();
        } finally {
            $this->app['env'] = $originalEnv;
            config($originalConfig);
        }
    }
}
