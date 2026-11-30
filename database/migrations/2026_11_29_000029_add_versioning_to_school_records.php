<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versionamento do histórico escolar (INV-008/RGN-019/CTN-029).
 *
 * O histórico deixa de ser único por (aluno, período): cada envio passa a
 * gerar uma versão preservada, com exatamente uma versão vigente usada nas
 * regras de elegibilidade. A versão anterior permanece retida conforme a
 * política de retenção de ETP-021.
 */
class AddVersioningToSchoolRecords extends Migration
{
    public function up(): void
    {
        // O índice composto nasce antes da remoção do UNIQUE antigo porque a
        // FK de `student_id` usa o UNIQUE como índice de apoio; o composto
        // (que começa por `student_id`) assume esse papel sem violar a FK.
        Schema::table('school_records', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1)->after('file_path');
            $table->boolean('is_current')->default(true)->after('version');

            $table->index(
                ['student_id', 'schoolterm_id', 'is_current'],
                'school_records_current_lookup'
            );
        });

        Schema::table('school_records', function (Blueprint $table) {
            $table->dropUnique('school_records_student_id_schoolterm_id_unique');
        });

        // Toda linha existente nasce como versão 1 e vigente.
        DB::table('school_records')->update([
            'version' => 1,
            'is_current' => true,
        ]);
    }

    public function down(): void
    {
        // O rollback volta ao vínculo único por (aluno, período); preserva a
        // versão vigente e descarta as anteriores para permitir o índice.
        $duplicates = DB::table('school_records')
            ->select('student_id', 'schoolterm_id', DB::raw('MAX(id) as keep_id'))
            ->groupBy('student_id', 'schoolterm_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $group) {
            DB::table('school_records')
                ->where('student_id', $group->student_id)
                ->where('schoolterm_id', $group->schoolterm_id)
                ->where('id', '<>', $group->keep_id)
                ->delete();
        }

        // O UNIQUE antigo volta antes de remover o índice composto, para que
        // a FK de `student_id` nunca fique sem índice de apoio.
        Schema::table('school_records', function (Blueprint $table) {
            $table->unique(['student_id', 'schoolterm_id']);
        });

        Schema::table('school_records', function (Blueprint $table) {
            $table->dropIndex('school_records_current_lookup');
            $table->dropColumn(['version', 'is_current']);
        });
    }
}
