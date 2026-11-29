<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ScopeSchoolClassesByTerm extends Migration
{
    public function up()
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropUnique(['codtur', 'coddis']);
            $table->unique(['codtur', 'coddis', 'school_term_id']);
        });
    }

    public function down()
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->dropUnique(['codtur', 'coddis', 'school_term_id']);
            $table->unique(['codtur', 'coddis']);
        });
    }
}
