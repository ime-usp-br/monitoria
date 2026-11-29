<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class LegacyImportRemovedTest extends TestCase
{
    public function test_legacy_import_routes_are_gone(): void
    {
        $this->get('/olddb')->assertNotFound();
        $this->post('/olddb/import')->assertNotFound();
        $this->get('/monitor/getImportOldDBJob')->assertNotFound();
    }

    public function test_legacy_import_classes_do_not_exist(): void
    {
        $this->assertFalse(class_exists(\App\Http\Controllers\OldDBController::class));
        $this->assertFalse(class_exists(\App\Jobs\ProcessImportOldDB::class));
        $this->assertFalse(class_exists(\App\Http\Requests\ImportOldDBRequest::class));
    }

    public function test_legacy_import_view_was_removed(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/olddb/index.blade.php'));
    }
}
