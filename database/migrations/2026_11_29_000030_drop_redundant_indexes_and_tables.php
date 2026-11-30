<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Higiene de schema (DOS-034 / DTC-015 / ETP-049).
 *
 * - `personal_access_tokens` não tem consumidor: o projeto não registra rotas
 *   de API (`routes/api.php` não existe) nem usa Sanctum para autenticação. A
 *   tabela e o pacote são removidos em vez de permanecerem como zumbis.
 * - `students_codpes_nompes_unique` e `instructors_codpes_nompes_unique` são
 *   redundantes com `*_codpes_unique` (migration `000011`): uma pessoa tem um
 *   único `codpes`, então o par composto nunca acrescenta unicidade nem serve
 *   de prefixo útil para consultas.
 *
 * `queue_monitor` não é removida: ela tem dono explícito
 * (`MonitorController`/`ProcessGetSchoolClassesFromReplicado`) e retenção em
 * `PruneOperationalDataCommand` (`config/queue-monitor.php`).
 */
class DropRedundantIndexesAndTables extends Migration
{
    /**
     * @var array<int, array{0: string, 1: string, 2: string}>
     */
    private const REDUNDANT_UNIQUES = [
        ['students', 'students_codpes_nompes_unique', 'students_codpes_unique'],
        ['instructors', 'instructors_codpes_nompes_unique', 'instructors_codpes_unique'],
    ];

    public function up(): void
    {
        foreach (self::REDUNDANT_UNIQUES as [$table, $index, $replacement]) {
            // Só remove o par redundante quando a unicidade de codpes que o
            // substitui já existe; assim nunca se perde a garantia de unicidade.
            if (Schema::hasIndex($table, $replacement) && Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index) {
                    $blueprint->dropUnique($index);
                });
            }
        }

        Schema::dropIfExists('personal_access_tokens');
    }

    public function down(): void
    {
        foreach (self::REDUNDANT_UNIQUES as [$table, $index, $replacement]) {
            if (! Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index) {
                    $blueprint->unique(['codpes', 'nompes'], $index);
                });
            }
        }

        if (! Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }
}
