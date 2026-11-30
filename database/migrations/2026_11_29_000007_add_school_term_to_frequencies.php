<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddSchoolTermToFrequencies extends Migration
{
    public function up()
    {
        Schema::table('frequencies', function (Blueprint $table) {
            $table->unsignedBigInteger('school_term_id')->nullable()->after('school_class_id');
            $table->index('school_term_id');
        });

        DB::statement(
            'UPDATE frequencies f JOIN school_classes c ON c.id = f.school_class_id '
            .'SET f.school_term_id = c.school_term_id WHERE f.school_term_id IS NULL'
        );

        $this->quarantineMissingSchoolTerm();

        Schema::table('frequencies', function (Blueprint $table) {
            $table->unsignedBigInteger('school_term_id')->nullable(false)->change();
            $table->foreign('school_term_id')->references('id')->on('school_terms')->restrictOnDelete();
        });
    }

    public function down()
    {
        Schema::table('frequencies', function (Blueprint $table) {
            $table->dropForeign(['school_term_id']);
            $table->dropIndex(['school_term_id']);
            $table->dropColumn('school_term_id');
        });
    }

    /**
     * Frequências que não puderam ser vinculadas a um período são copiadas
     * para schema_rejects antes de sair da tabela alvo. A migration não
     * aborta por causa disso; o resíduo fica auditável.
     */
    private function quarantineMissingSchoolTerm(): void
    {
        $missing = DB::table('frequencies')->whereNull('school_term_id')->orderBy('id')->get();

        foreach ($missing as $row) {
            SchemaQuarantine::record(self::class, 'frequencies', (int) $row->id, 'frequency_without_school_term', [
                'school_class_id' => $row->school_class_id,
                'student_id' => $row->student_id,
                'month' => $row->month,
            ]);

            SchemaQuarantine::reject(self::class, 'frequencies', (int) $row->id, 'frequency_without_school_term', (array) $row);

            DB::table('frequencies')->where('id', $row->id)->delete();
        }
    }
}
