<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class UniqueCodpesTest extends ScenarioTestCase
{
    public function test_mesmo_codpes_atualiza_nome_em_vez_de_duplicar(): void
    {
        Student::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Nome Antigo', 'codema' => 'antigo@ime.usp.br']);
        Student::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Nome Novo', 'nome_social' => 'Social Novo', 'codema' => 'novo@ime.usp.br']);

        $this->assertSame(1, Student::where('codpes', '8800001')->count());
        $this->assertSame('Nome Novo', Student::where('codpes', '8800001')->first()->nompes);

        Instructor::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Docente Antigo', 'codema' => 'docente@ime.usp.br', 'department_id' => $this->department('MAC')->id]);
        Instructor::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Docente Novo', 'codema' => 'docente@ime.usp.br', 'department_id' => $this->department('MAC')->id]);

        $this->assertSame(1, Instructor::where('codpes', '8800001')->count());
        $this->assertSame('Docente Novo', Instructor::where('codpes', '8800001')->first()->nompes);
    }

    public function test_banco_rejeita_codpes_duplicado(): void
    {
        Student::create(['codpes' => '8800002', 'nompes' => 'Primeiro', 'codema' => 'primeiro@ime.usp.br']);

        $this->expectException(QueryException::class);

        Student::create(['codpes' => '8800002', 'nompes' => 'Segundo', 'codema' => 'segundo@ime.usp.br']);
    }

    public function test_users_tambem_tem_codpes_unico(): void
    {
        User::factory()->create(['name' => 'Usuario A', 'email' => 'a@ime.usp.br', 'codpes' => '8800003']);

        $this->expectException(QueryException::class);

        User::factory()->create(['name' => 'Usuario B', 'email' => 'b@ime.usp.br', 'codpes' => '8800003']);
    }

    public function test_dedupe_codpes_registra_rejeitado_antes_de_excluir_linha_filha(): void
    {
        $term = $this->createOpenTerm();
        $class = $this->createSchoolClass(['school_term_id' => $term->id]);
        $keep = $this->createStudent(['codpes' => '8810001']);
        $duplicate = $this->createStudent(['codpes' => '8810002']);

        $keptEnrollment = $this->createEnrollment([
            'student_id' => $keep->id,
            'school_class_id' => $class->id,
        ]);

        $discardedEnrollment = $this->createEnrollment([
            'student_id' => $duplicate->id,
            'school_class_id' => $class->id,
        ]);

        if (! class_exists('UniqueCodpesAndDedupe')) {
            require_once database_path('migrations/2026_11_29_000011_unique_codpes_and_dedupe.php');
        }

        (new \UniqueCodpesAndDedupe())->reassignChild(
            'enrollments',
            'student_id',
            $duplicate->id,
            $keep->id,
            ['school_class_id'],
            '8810002'
        );

        $this->assertDatabaseHas('enrollments', ['id' => $keptEnrollment->id]);
        $this->assertDatabaseMissing('enrollments', ['id' => $discardedEnrollment->id]);

        $reject = DB::table('schema_rejects')
            ->where('table_name', 'enrollments')
            ->where('record_id', $discardedEnrollment->id)
            ->where('reason', 'duplicate_codpes_child')
            ->first();

        $this->assertNotNull($reject, 'Linha-filha excluída sem rejeitado correspondente.');
        $this->assertNotNull($reject->payload);
    }
}
