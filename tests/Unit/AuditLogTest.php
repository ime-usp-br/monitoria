<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AuditLogTest extends TestCase
{
    public function test_model_has_no_updated_at_and_accepts_mass_assignment(): void
    {
        $log = new AuditLog();

        $this->assertFalse($log->timestamps);
        $this->assertSame([], $log->getGuarded());
    }

    public function test_existing_log_cannot_be_saved_again(): void
    {
        $log = new AuditLog();
        $log->exists = true;

        $this->expectException(RuntimeException::class);

        $log->action = 'adulterado';
        $log->save();
    }

    public function test_log_cannot_be_deleted(): void
    {
        $log = new AuditLog();
        $log->exists = true;

        $this->expectException(RuntimeException::class);

        $log->delete();
    }
}
