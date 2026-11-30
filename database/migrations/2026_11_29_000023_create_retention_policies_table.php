<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Política de retenção por entidade (DOS-012 / INV-009 / RGN-013).
 *
 * Cada linha declara a base legal, o prazo, a coluna de referência, os campos
 * com PII, a ação (`delete`/`anonymize`) e a ordem de execução. A fonte única
 * dos valores é `config/privacy.php`; o job de expurgo sincroniza a tabela
 * antes de executar a matriz.
 */
class CreateRetentionPoliciesTable extends Migration
{
    public function up(): void
    {
        Schema::create('retention_policies', function (Blueprint $table) {
            $table->id();
            $table->string('table_name')->unique();
            $table->string('action', 16);
            $table->string('timestamp_column', 64)->default('created_at');
            $table->unsignedInteger('retention_days');
            $table->json('pii_fields')->nullable();
            $table->text('legal_basis');
            $table->unsignedSmallInteger('execution_order')->index();
            $table->text('notes')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        $this->seedPolicies();
    }

    /**
     * Deixa a base legal declarada desde a migração; o job apenas re-sincroniza
     * os valores de `config/privacy.php` antes de executar a matriz.
     */
    private function seedPolicies(): void
    {
        $now = now();

        foreach ((array) config('privacy.retention', []) as $table => $policy) {
            DB::table('retention_policies')->updateOrInsert(
                ['table_name' => $table],
                [
                    'action' => $policy['action'] ?? 'anonymize',
                    'timestamp_column' => $policy['timestamp'] ?? 'created_at',
                    'retention_days' => (int) ($policy['days'] ?? 0),
                    'pii_fields' => json_encode(array_values((array) ($policy['pii'] ?? []))),
                    'legal_basis' => (string) ($policy['legal_basis'] ?? ''),
                    'execution_order' => (int) ($policy['order'] ?? 0),
                    'notes' => $policy['notes'] ?? null,
                    'enabled' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_policies');
    }
}
