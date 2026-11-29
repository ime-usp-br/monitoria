<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddNomeSocialColumns extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'nome_social')) {
                $table->string('nome_social')->nullable()->after('name');
            }
        });

        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'nome_social')) {
                $table->string('nome_social')->nullable()->after('nompes');
            }
        });

        Schema::table('instructors', function (Blueprint $table) {
            if (! Schema::hasColumn('instructors', 'nome_social')) {
                $table->string('nome_social')->nullable()->after('nompes');
            }
        });
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('nome_social');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('nome_social');
        });

        Schema::table('instructors', function (Blueprint $table) {
            $table->dropColumn('nome_social');
        });
    }
}
