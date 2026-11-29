<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupScriptTest extends TestCase
{
    public function test_backup_e_restore_completos_em_diretorio_temporario()
    {
        $process = new Process(['bash', 'scripts/tests/test_backup_full.sh'], base_path());
        $process->setTimeout(120);
        $process->run();

        $this->assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput().$process->getOutput()
        );
        $this->assertStringContainsString('OK: backup-full/restore-full', $process->getOutput());
    }
}
