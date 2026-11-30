<?php

namespace Tests\Feature\Deploy;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupScriptTest extends TestCase
{
    public function test_backup_completo_cifrado_com_hmac_e_sem_env(): void
    {
        $process = new Process(['bash', 'scripts/tests/test_backup_full.sh'], base_path());
        $process->setTimeout(180);
        $process->run();

        $this->assertSame(
            0,
            $process->getExitCode(),
            $process->getErrorOutput().$process->getOutput()
        );
        $this->assertStringContainsString(
            'OK: backup-full/restore-full cifrados, com HMAC, offsite e sem .env',
            $process->getOutput()
        );
    }

    public function test_restore_drill_respeita_rto_e_rpo(): void
    {
        $evidenceDir = storage_path('framework/testing/rto-'.uniqid('', true));
        $process = new Process(
            ['bash', 'scripts/tests/test_restore_rto.sh'],
            base_path(),
            [
                'RTO_IN_CONTAINER' => '1',
                'RTO_EVIDENCE_DIR' => $evidenceDir,
            ]
        );
        $process->setTimeout(300);
        $process->run();

        $output = $process->getErrorOutput().$process->getOutput();

        $this->assertSame(0, $process->getExitCode(), $output);
        $this->assertStringContainsString('RTO=', $output);
        $this->assertStringContainsString('RPO=', $output);
        $this->assertFileExists($evidenceDir.'/restore-'.date('Y-m-d').'.md');
    }
}
