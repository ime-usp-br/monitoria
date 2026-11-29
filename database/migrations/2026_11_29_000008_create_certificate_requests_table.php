<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateCertificateRequestsTable extends Migration
{
    public function up()
    {
        Schema::create('certificate_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('selection_id')->constrained('selections')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('requested_codpes', 20)->nullable();
            $table->foreignId('school_term_id')->constrained('school_terms')->restrictOnDelete();
            $table->timestamp('requested_at');
            $table->string('email_message_id')->nullable();
            $table->string('outbox_id')->nullable();
            $table->string('status', 16)->default('pendente');
            $table->string('protocol', 40)->unique();
            $table->timestamps();

            $table->index(['selection_id', 'status']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('certificate_requests');
    }
}
