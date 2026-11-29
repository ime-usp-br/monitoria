<?php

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

        $missing = DB::table('frequencies')->whereNull('school_term_id')->count();

        if ($missing > 0) {
            throw new RuntimeException(
                "Existem {$missing} frequências sem school_term_id; vincule-as a uma turma antes de aplicar NOT NULL."
            );
        }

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
}
