<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox transacional (DOS-016 / INV-006 / DTC-005):
 *
 * - `idempotency_key` impede que o mesmo despacho lógico seja gravado duas
 *   vezes; a UNIQUE é a garantia física, o serviço trata a colisão.
 * - `payload_version` distingue o envelope versionado novo das linhas legadas
 *   que ainda guardam um mailable serializado diretamente.
 * - O índice `(status, created_at)` alimenta a varredura de linhas `queued`
 *   que perderam o job (processo morto entre commit e dispatch).
 */
class AddIdempotencyToMailOutbox extends Migration
{
    public function up()
    {
        Schema::table('mail_outbox', function (Blueprint $table) {
            if (! Schema::hasColumn('mail_outbox', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable()->after('subject');
                $table->unique('idempotency_key', 'mail_outbox_idempotency_key_unique');
            }

            if (! Schema::hasColumn('mail_outbox', 'payload_version')) {
                $table->unsignedTinyInteger('payload_version')->default(0)->after('payload');
            }

            if (! $this->hasIndex('mail_outbox', 'mail_outbox_status_created_at_index')) {
                $table->index(['status', 'created_at'], 'mail_outbox_status_created_at_index');
            }
        });
    }

    public function down()
    {
        Schema::table('mail_outbox', function (Blueprint $table) {
            if ($this->hasIndex('mail_outbox', 'mail_outbox_status_created_at_index')) {
                $table->dropIndex('mail_outbox_status_created_at_index');
            }

            if (Schema::hasColumn('mail_outbox', 'payload_version')) {
                $table->dropColumn('payload_version');
            }

            if (Schema::hasColumn('mail_outbox', 'idempotency_key')) {
                $table->dropUnique('mail_outbox_idempotency_key_unique');
                $table->dropColumn('idempotency_key');
            }
        });
    }

    private function hasIndex(string $table, string $index): bool
    {
        $connection = Schema::getConnection();
        $database = $connection->getDatabaseName();

        return collect($connection->select(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$database, $table, $index]
        ))->isNotEmpty();
    }
}
