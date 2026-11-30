<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estruturas de auditoria usadas pelo saneamento do schema (DTC-004/ETP-014).
 *
 * - `schema_quarantine` registra toda violação detectada (órfão, duplicata,
 *   conflito de unicidade), mesmo quando é possível reconciliá-la.
 * - `schema_rejects` guarda o payload integral de cada linha removida do
 *   banco. Nenhuma linha-filha pode ser excluída sem um rejeitado
 *   correspondente.
 *
 * A coluna `fingerprint` garante idempotência: reexecutar o saneamento não
 * duplica o mesmo registro de auditoria.
 */
class CreateSchemaQuarantineTables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('schema_quarantine')) {
            Schema::create('schema_quarantine', function (Blueprint $table) {
                $table->id();
                $table->string('migration', 191)->index();
                $table->string('table_name', 191)->index();
                $table->unsignedBigInteger('record_id')->nullable()->index();
                $table->string('reason', 191)->index();
                $table->json('details')->nullable();
                $table->char('fingerprint', 64)->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('schema_rejects')) {
            Schema::create('schema_rejects', function (Blueprint $table) {
                $table->id();
                $table->string('migration', 191)->index();
                $table->string('table_name', 191)->index();
                $table->unsignedBigInteger('record_id')->nullable()->index();
                $table->string('reason', 191)->index();
                $table->json('payload')->nullable();
                $table->char('fingerprint', 64)->unique();
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('schema_rejects');
        Schema::dropIfExists('schema_quarantine');
    }
}
