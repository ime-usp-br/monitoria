<?php

namespace Tests\Feature\Scenario;

use Illuminate\Support\Facades\DB;
use Tests\TestHelpers\ReplicadoStubs;

class QueryBudgetTest extends ScenarioTestCase
{
    public function test_ctn_036_eleicao_sem_inscricao_deixa_replicado_fora_da_transacao(): void
    {
        $env = $this->seedEnvironment();

        $alvo = $this->createStudent(['codpes' => '55667788', 'nompes' => 'Aluno Sem Inscricao']);
        $this->createSchoolRecord($alvo, $env['term']);

        $baseline = DB::transactionLevel();
        $nivelNoReplicado = null;

        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', function ($query, $param) use (&$nivelNoReplicado, $baseline) {
            $nivelNoReplicado = DB::transactionLevel() - $baseline;

            return [[
                'codpes' => (string) $param['codpes'],
                'nompes' => 'Aluno Sem Inscricao',
                'codema' => 'sem.inscricao@ime.usp.br',
            ]];
        });

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class_mat']->id,
                'codpes' => '55667788',
            ])
            ->assertRedirect('/selections');

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(
            0,
            $nivelNoReplicado,
            'A consulta ao Replicado deve acontecer antes da transação de escrita.'
        );
        $this->assertLessThan(60, $queries);
        $this->assertDatabaseHas('enrollments', [
            'student_id' => $alvo->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
    }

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
