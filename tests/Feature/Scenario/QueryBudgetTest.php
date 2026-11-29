<?php

namespace Tests\Feature\Scenario;

use Illuminate\Support\Facades\DB;

class QueryBudgetTest extends ScenarioTestCase
{
    public function test_listagem_de_inscritos_nao_cresce_com_o_numero_de_alunos(): void
    {
        $env = $this->seedEnvironment();

        for ($i = 0; $i < 5; $i++) {
            $student = $this->createStudent(['nompes' => 'Aluno Extra '.$i]);
            $this->createEnrollment([
                'student_id' => $student->id,
                'school_class_id' => $env['class']->id,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($env['secretaria'])
            ->get('/enrollments/showAll?periodoId='.$env['term']->id)
            ->assertOk();

        $this->assertLessThan(40, count(DB::getQueryLog()));
    }

    public function test_listagem_de_monitores_carrega_relacoes_em_lote(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($env['secretaria'])
            ->get('/tutors?periodoId='.$env['term']->id)
            ->assertOk();

        $this->assertLessThan(30, count(DB::getQueryLog()));
    }
}
