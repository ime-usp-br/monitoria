<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inscrição lógica por disciplina (DOS-026 / RGN-017 / INV-005).
 *
 * `enrollments` continua sendo a linha física que ancora a turma escolhida,
 * mas a vigência da inscrição passa a ser controlada por disciplina:
 *
 * - `vigente = 1` identifica a única inscrição lógica vigente do aluno na
 *   disciplina/período;
 * - `vigente = NULL` preserva a linha como histórica (por exemplo, preterida
 *   na reconciliação ou liberada após `Recusado`), sem apagar a inscrição nem
 *   a seleção associada.
 *
 * A unicidade física e a regra de vigência única são aplicadas pela migration
 * de reconciliação `2026_11_29_000032_reconcile_enrollment_disciplines.php`,
 * depois que os dados legados duplicados forem saneados.
 */
class CreateEnrollmentDisciplines extends Migration
{
    public function up()
    {
        if (Schema::hasTable('enrollment_disciplines')) {
            return;
        }

        Schema::create('enrollment_disciplines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->string('discipline_id', 32);
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('school_term_id');
            $table->boolean('vigente')->nullable()->default(null);
            $table->timestamps();

            $table->index(
                ['student_id', 'school_term_id', 'discipline_id'],
                'enrollment_disciplines_student_term_discipline_index'
            );

            $table->foreign('enrollment_id')
                ->references('id')
                ->on('enrollments')
                ->cascadeOnDelete();
            $table->foreign('student_id')
                ->references('id')
                ->on('students')
                ->cascadeOnDelete();
            $table->foreign('school_term_id')
                ->references('id')
                ->on('school_terms')
                ->restrictOnDelete();
        });
    }

    public function down()
    {
        Schema::dropIfExists('enrollment_disciplines');
    }
}
