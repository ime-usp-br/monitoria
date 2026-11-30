<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro durável do disparo agendado por template/período
 * (DOS-018 / DTC-007).
 *
 * O cache de "pendente" não sobrevive a um restart do container. Esta tabela
 * garante que um disparo truncado seja retomado e que um período já concluído
 * nunca seja reenviado, inclusive após uma janela em que o scheduler ficou
 * parado (catch-up idempotente).
 */
class CreateScheduledEmailDispatchesTable extends Migration
{
    public function up()
    {
        Schema::create('scheduled_email_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_template_id')->constrained('mail_templates')->cascadeOnDelete();
            $table->string('period_key', 64);
            $table->string('status', 16)->default('pending');
            $table->timestamp('scheduled_for')->nullable();
            $table->unsignedInteger('queued_count')->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['mail_template_id', 'period_key'], 'scheduled_email_dispatch_unique');
            $table->index(['status', 'scheduled_for'], 'scheduled_email_dispatch_status_index');
        });
    }

    public function down()
    {
        Schema::dropIfExists('scheduled_email_dispatches');
    }
}
