<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddConfirmationColumnsToSelections extends Migration
{
    public function up()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->timestamp('confirm_sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->unsignedBigInteger('school_term_id')->nullable()->after('school_class_id');
            $table->index('school_term_id');
        });

        // Backfill do semestre a partir da turma.
        DB::statement(
            'UPDATE selections s JOIN school_classes c ON c.id = s.school_class_id '
            .'SET s.school_term_id = c.school_term_id WHERE s.school_term_id IS NULL'
        );

        // Duas monitorias vigentes do mesmo aluno no mesmo semestre impedem o unique.
        $duplicates = DB::table('selections')
            ->select('student_id', 'school_term_id')
            ->whereIn('sitatl', ['Aguardando Confirmação', 'Selecionado', 'Ativo'])
            ->whereNotNull('school_term_id')
            ->groupBy('student_id', 'school_term_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                'Existem seleções vigentes duplicadas por aluno/semestre. '
                .'Resolva os registros antes de aplicar o índice único: '
                .$duplicates->map(fn ($row) => "student {$row->student_id}/term {$row->school_term_id}")->implode(', ')
            );
        }

        // MariaDB 10.5 não tem índice único parcial: coluna gerada com NULL para
        // estados não vigentes (vários NULL são permitidos em índice único).
        DB::statement(
            "ALTER TABLE selections ADD COLUMN vigente TINYINT(1) AS (
                CASE WHEN sitatl IN ('Aguardando Confirmação','Selecionado','Ativo') THEN 1 ELSE NULL END
            ) STORED"
        );

        Schema::table('selections', function (Blueprint $table) {
            $table->unique(['student_id', 'school_term_id', 'vigente'], 'selections_student_term_vigente_unique');
            $table->unique(['student_id', 'school_class_id', 'vigente'], 'selections_student_class_vigente_unique');
            $table->foreign('school_term_id')->references('id')->on('school_terms')->restrictOnDelete();
        });
    }

    public function down()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->dropUnique('selections_student_term_vigente_unique');
            $table->dropUnique('selections_student_class_vigente_unique');
            $table->dropForeign(['school_term_id']);
        });

        DB::statement('ALTER TABLE selections DROP COLUMN vigente');

        Schema::table('selections', function (Blueprint $table) {
            $table->dropColumn(['school_term_id', 'confirm_sent_at', 'confirmed_at', 'declined_at']);
        });
    }
}
