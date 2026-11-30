<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agregados institucionais preservados após o expurgo (DOS-012 / INV-009 /
 * RGN-013 / CTN-017).
 *
 * A matriz de retenção elimina o vínculo pessoal de linhas folha
 * (`frequencies`, `courses`), mas a contagem por seleção/turma e por período
 * letivo precisa sobreviver ao expurgo. Esta tabela guarda esses agregados de
 * forma idempotente e consultável, sem qualquer PII.
 */
class CreateRetentionAggregatesTable extends Migration
{
    public function up(): void
    {
        Schema::create('retention_aggregates', function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 64);
            $table->string('scope_type', 32);
            $table->unsignedBigInteger('scope_id');
            $table->string('metric', 64);
            $table->unsignedBigInteger('value')->default(0);
            $table->timestamps();

            $table->unique(
                ['table_name', 'scope_type', 'scope_id', 'metric'],
                'retention_aggregates_unique'
            );
            $table->index(['scope_type', 'scope_id'], 'retention_aggregates_scope_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_aggregates');
    }
}
