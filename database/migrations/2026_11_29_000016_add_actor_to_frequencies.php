<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autoria do registro de frequência (DOS-002 / RGN-005 / CTN-007).
 *
 * Cada alteração de presença passa a gravar quem a executou:
 *
 * - `actor_user_id`  => conta autenticada responsável (nullable quando o
 *   registro veio de link assinado, sem sessão);
 * - `actor_codpes`   => `codpes` do docente da turma ou da Secretaria;
 * - `actor_name`     => fotografia do nome no momento do registro;
 * - `actor_role`     => papel exercido no ato (`Docente`, `Secretaria`,
 *   `Administrador`);
 * - `registered_at`  => instante da última alteração de presença.
 *
 * As colunas são anuláveis porque frequências legadas (anteriores a esta
 * etapa) não possuem autoria conhecida; o histórico completo de cada
 * retificação continua em `audit_logs` (`frequency.changed`).
 */
class AddActorToFrequencies extends Migration
{
    /**
     * @var array<int, string>
     */
    private const COLUMNS = [
        'actor_user_id',
        'actor_codpes',
        'actor_name',
        'actor_role',
        'registered_at',
    ];

    public function up()
    {
        if (! Schema::hasColumn('frequencies', 'actor_user_id')) {
            Schema::table('frequencies', function (Blueprint $table) {
                $table->unsignedBigInteger('actor_user_id')->nullable()->after('registered');
                $table->string('actor_codpes', 20)->nullable()->after('actor_user_id');
                $table->string('actor_name')->nullable()->after('actor_codpes');
                $table->string('actor_role', 30)->nullable()->after('actor_name');
                $table->timestamp('registered_at')->nullable()->after('actor_role');

                $table->index('actor_user_id');
                $table->index('actor_codpes');
            });
        }

        $this->addActorForeignKey();
    }

    public function down()
    {
        if ($this->hasActorForeignKey()) {
            Schema::table('frequencies', function (Blueprint $table) {
                $table->dropForeign(['actor_user_id']);
            });
        }

        foreach (['actor_user_id', 'actor_codpes'] as $index) {
            if ($this->hasIndex($index)) {
                Schema::table('frequencies', function (Blueprint $table) use ($index) {
                    $table->dropIndex([$index]);
                });
            }
        }

        $existing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('frequencies', $column)
        ));

        if ($existing !== []) {
            Schema::table('frequencies', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }

    private function addActorForeignKey(): void
    {
        if ($this->hasActorForeignKey()) {
            return;
        }

        Schema::table('frequencies', function (Blueprint $table) {
            $table->foreign('actor_user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    private function hasActorForeignKey(): bool
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'frequencies')
            ->where('COLUMN_NAME', 'actor_user_id')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
    }

    private function hasIndex(string $column): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'frequencies')
            ->where('COLUMN_NAME', $column)
            ->exists();
    }
}
