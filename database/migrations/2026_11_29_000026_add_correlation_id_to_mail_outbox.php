<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correlação HTTP -> job -> outbox (DOS-018 / DTC-007 / CTN-039).
 *
 * O identificador nasce na requisição (`X-Request-Id`), é injetado no payload
 * do job e persistido aqui para que o envio assíncrono permaneça rastreável
 * ao mesmo trace. A coluna é opcional para preservar linhas legadas.
 */
class AddCorrelationIdToMailOutbox extends Migration
{
    public function up()
    {
        Schema::table('mail_outbox', function (Blueprint $table) {
            if (! Schema::hasColumn('mail_outbox', 'correlation_id')) {
                $table->string('correlation_id', 64)->nullable()->after('idempotency_key');
                $table->index('correlation_id', 'mail_outbox_correlation_id_index');
            }
        });
    }

    public function down()
    {
        Schema::table('mail_outbox', function (Blueprint $table) {
            if (Schema::hasColumn('mail_outbox', 'correlation_id')) {
                $table->dropIndex('mail_outbox_correlation_id_index');
                $table->dropColumn('correlation_id');
            }
        });
    }
}
