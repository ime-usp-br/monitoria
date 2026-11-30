<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Restaura o schema migrado vazio depois de um teste que encerrou a
     * transação do `RefreshDatabase` para expor fixtures a processos
     * concorrentes. Devolve o nível transacional esperado pelo trait.
     */
    protected function resetDatabaseAfterConcurrentWrites(): void
    {
        $tables = collect(DB::select(
            "SELECT table_name FROM information_schema.tables "
            ."WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        ))
            ->map(fn ($row) => array_values((array) $row)[0])
            ->reject(fn ($table) => $table === 'migrations')
            ->values();

        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $table) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        DB::beginTransaction();
    }
}
