<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddMotivoSemInscricaoToSelections extends Migration
{
    public function up()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->string('motivo_sem_inscricao', 64)->nullable()->after('selecionado_sem_inscricao');
        });
    }

    public function down()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->dropColumn('motivo_sem_inscricao');
        });
    }
}
