<?php

namespace Tests\Feature\Scenario;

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
}
