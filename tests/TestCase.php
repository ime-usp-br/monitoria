<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * Semeia a sequência global de `mt_rand()` usada pelos helpers de
     * cenário, de modo que cada teste comece sempre com a mesma sequência.
     * Sem isso, `codpes`, `codset`, `codtur` e `coddis` variam entre
     * execuções e podem produzir colisões não reproduzíveis (QLD-013).
     */
    protected function setUp(): void
    {
        parent::setUp();

        mt_srand(20261130);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Congela o relógio de Carbon para que janelas de inscrição, avaliação e
     * assinaturas de URL não dependam do dia em que a suíte é executada.
     */
    protected function freezeClock(string $at = '2026-11-30 12:00:00'): void
    {
        Carbon::setTestNow(Carbon::parse($at, config('app.timezone')));
    }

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
