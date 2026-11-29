<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class NormalizeLegacyStatuses extends Migration
{
    public function up()
    {
        DB::table('school_terms')
            ->where('status', 'Aberto')
            ->update(['status' => 'Em Andamento']);

        DB::table('school_terms')
            ->where('status', 'Fechado')
            ->update(['status' => 'Encerrado']);

        DB::table('selections')
            ->where('sitatl', 'Concluido')
            ->update(['sitatl' => 'Concluído']);
    }

    /**
     * Reverte apenas os valores normalizados. Não altera registros já criados
     * com o vocabulário novo que não tenham correspondência legada.
     */
    public function down()
    {
        DB::table('selections')
            ->where('sitatl', 'Concluído')
            ->update(['sitatl' => 'Concluido']);

        DB::table('school_terms')
            ->where('status', 'Encerrado')
            ->update(['status' => 'Fechado']);

        DB::table('school_terms')
            ->where('status', 'Em Andamento')
            ->update(['status' => 'Aberto']);
    }
}
