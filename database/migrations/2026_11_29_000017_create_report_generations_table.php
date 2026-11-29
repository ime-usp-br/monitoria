<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateReportGenerationsTable extends Migration
{
    public function up()
    {
        Schema::create('report_generations', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('status', 16)->default('gerando');
            $table->foreignId('school_term_id')->nullable()->constrained('school_terms')->restrictOnDelete();
            $table->foreignId('selection_id')->nullable()->constrained('selections')->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('disk', 32)->default('local');
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'status']);
            $table->index(['requested_by_user_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('report_generations');
    }
}
