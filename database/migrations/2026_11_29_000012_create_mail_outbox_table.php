<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMailOutboxTable extends Migration
{
    public function up()
    {
        Schema::create('mail_outbox', function (Blueprint $table) {
            $table->id();
            $table->string('mailable');
            $table->string('recipient');
            $table->string('subject')->nullable();
            $table->longText('payload')->nullable();
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('certificate_request_id')->nullable()->constrained('certificate_requests')->restrictOnDelete();
            $table->timestamps();

            $table->index(['mailable', 'recipient']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('mail_outbox');
    }
}
