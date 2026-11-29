<?php

namespace Tests\Feature\Security;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Frequency;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\Selection;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scenario\ScenarioTestCase;
use Tests\TestHelpers\ReplicadoStubs;

/**
 * P0-C09 — Ordem canônica autorizar → validar → transação → escrever.
 *
 * Prova que 403 e falhas de pré-condição não produzem efeito colateral algum.
 */
class WriteOrderTest extends ScenarioTestCase
{
    public function test_store_nao_apaga_selecao_existente_quando_membro_de_outro_departamento(): void
    {
        $env = $this->seedEnvironment();

        $studentMat = $this->createStudent(['nompes' => 'Aluno Do Mat']);
        $this->createSchoolRecord($studentMat, $env['term']);
        $enrollmentMat = $this->createEnrollment([
            'student_id' => $studentMat->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
        $previous = $this->createSelection(['enrollment_id' => $enrollmentMat->id]);
        Frequency::createFromSelection($previous);

        $frequenciesBefore = Frequency::where('student_id', $previous->student_id)
            ->where('school_class_id', $previous->school_class_id)->count();

        // Membro MAC não atua no departamento MAT: nada pode ser apagado.
        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $enrollmentMat->id])
            ->assertForbidden();

        $this->assertDatabaseHas('selections', ['id' => $previous->id]);
        $this->assertSame(
            $frequenciesBefore,
            Frequency::where('student_id', $previous->student_id)
                ->where('school_class_id', $previous->school_class_id)->count()
        );
    }

    public function test_precondicao_de_outra_turma_nao_grava_curso_nem_selecao(): void
    {
        $env = $this->seedEnvironment();

        $t2 = $this->createSchoolClass(['school_term_id' => $env['term']->id, 'coddis' => 'MAC0202']);
        $this->createRequisition(['instructor_id' => $env['instructor']->id, 'school_class_id' => $t2->id]);
        $enrollment2 = $this->createEnrollment([
            'student_id' => $env['student']->id,
            'school_class_id' => $t2->id,
        ]);
        $this->createSelection(['enrollment_id' => $enrollment2->id]);

        $selectionsBefore = Selection::count();
        $coursesBefore = Course::count();

        $this->actingAs($env['secretaria'])->from('/selections')
            ->post('/selections', ['enrollment_id' => $env['enrollment']->id])
            ->assertRedirect();

        $this->assertSessionHasWarningContaining('outra turma');
        $this->assertSame($selectionsBefore, Selection::count());
        $this->assertSame($coursesBefore, Course::count());
    }

    public function test_select_unenrolled_de_outro_departamento_nao_cria_aluno_nem_inscricao(): void
    {
        $env = $this->seedEnvironment();

        $codpes = 99999911;
        $studentsBefore = Student::count();
        $enrollmentsBefore = Enrollment::count();

        $this->actingAs($env['membro'])->from('/selections')
            ->post('/selections/selectunenrolled', [
                'school_class_id' => $env['class_mat']->id,
                'codpes' => $codpes,
            ])
            ->assertForbidden();

        $this->assertSame($studentsBefore, Student::count());
        $this->assertSame($enrollmentsBefore, Enrollment::count());
        $this->assertDatabaseMissing('students', ['codpes' => (string) $codpes]);
    }

    public function test_requisition_store_rejeita_nao_instrutor_sem_escrever(): void
    {
        $env = $this->seedEnvironment();

        $otherInstructor = $this->createInstructor(['department_id' => $env['department_mac']->id]);
        $class = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'instructors' => [$otherInstructor->id],
        ]);

        $before = Requisition::count();

        $this->actingAs($env['docente'])->from('/requisitions')
            ->post('/requisitions', [
                'school_class_id' => $class->id,
                'requested_number' => 1,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
            ])
            ->assertForbidden();

        $this->assertSame($before, Requisition::count());
    }

    public function test_schoolclass_store_de_docente_em_outro_departamento_nao_cria_turma(): void
    {
        $env = $this->seedEnvironment();

        $before = SchoolClass::count();

        $this->actingAs($env['docente'])->from('/schoolclasses')
            ->post('/schoolclasses', [
                'periodoId' => $env['term']->id,
                'department_id' => $env['department_mat']->id,
                'codtur' => '2026999',
                'coddis' => 'MAT0999',
                'nomdis' => 'Disciplina de Outro Departamento',
                'tiptur' => 'Teoria',
                'dtainitur' => now()->subDays(10)->format('d/m/Y'),
                'dtafimtur' => now()->addDays(10)->format('d/m/Y'),
                'instrutores' => [['codpes' => $env['instructor']->codpes]],
            ])
            ->assertForbidden();

        $this->assertSame($before, SchoolClass::count());
    }

    public function test_ctn_036_update_de_turma_resolve_docente_antes_da_transacao(): void
    {
        $env = $this->seedEnvironment();

        $baseline = DB::transactionLevel();
        $nivelNoReplicado = null;

        ReplicadoStubs::registerPessoa('obterNome', function (string $codpes) use (&$nivelNoReplicado, $baseline) {
            $nivelNoReplicado = DB::transactionLevel() - $baseline;

            return 'Professor Do Ime';
        });

        $this->actingAs($env['secretaria'])->from('/schoolclasses')
            ->put('/schoolclasses/'.$env['class']->id, [
                'dtainitur' => now()->subDays(5)->format('d/m/Y'),
                'dtafimtur' => now()->addDays(30)->format('d/m/Y'),
                'instrutores' => [['codpes' => $env['instructor']->codpes]],
            ])
            ->assertRedirect('/schoolclasses');

        $this->assertSame(
            0,
            $nivelNoReplicado,
            'A consulta ao Replicado deve acontecer antes da transação de escrita.'
        );
    }

    public function test_ctn_036_requisition_store_resolve_indicacoes_antes_da_transacao(): void
    {
        $env = $this->seedEnvironment();

        $class = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $env['department_mac']->id,
            'instructors' => [$env['instructor']->id],
        ]);

        $baseline = DB::transactionLevel();
        $nivelNoReplicado = null;

        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', function ($query, $param) use (&$nivelNoReplicado, $baseline) {
            $nivelNoReplicado = DB::transactionLevel() - $baseline;

            return [[
                'codpes' => (string) $param['codpes'],
                'nompes' => 'Aluno Indicado',
                'codema' => 'indicado@ime.usp.br',
            ]];
        });

        $this->actingAs($env['docente'])->from('/requisitions')
            ->post('/requisitions', [
                'school_class_id' => $class->id,
                'requested_number' => 1,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
                'recommendations' => [['codpes' => 12345678]],
            ])
            ->assertRedirect('/requisitions');

        $this->assertSame(0, $nivelNoReplicado);
        $this->assertDatabaseHas('students', ['codpes' => '12345678']);
        $this->assertDatabaseHas('recommendations', [
            'student_id' => Student::where('codpes', '12345678')->value('id'),
        ]);
    }

    public function test_ctn_036_requisition_update_resolve_indicacoes_antes_da_transacao(): void
    {
        $env = $this->seedEnvironment();

        $baseline = DB::transactionLevel();
        $nivelNoReplicado = null;

        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', function ($query, $param) use (&$nivelNoReplicado, $baseline) {
            $nivelNoReplicado = DB::transactionLevel() - $baseline;

            return [[
                'codpes' => (string) $param['codpes'],
                'nompes' => 'Aluno Indicado',
                'codema' => 'indicado@ime.usp.br',
            ]];
        });

        $this->actingAs($env['docente'])->from('/requisitions')
            ->put('/requisitions/'.$env['requisition']->id, [
                'requested_number' => 2,
                'priority' => 1,
                'activities' => ['Atendimento a alunos'],
                'recommendations' => [['codpes' => 87654321]],
            ])
            ->assertRedirect('/requisitions');

        $this->assertSame(0, $nivelNoReplicado);
        $this->assertDatabaseHas('recommendations', [
            'requisition_id' => $env['requisition']->id,
            'student_id' => Student::where('codpes', '87654321')->value('id'),
        ]);
    }

    public function test_user_update_nao_remove_papel_admin_quando_gerenciado_por_nao_admin(): void
    {
        $secretaria = $this->secretaria();
        $alvo = $this->admin();

        $this->actingAs($secretaria)->from('/users')
            ->put('/users/'.$alvo->id, [
                'name' => $alvo->name,
                'email' => $alvo->email,
                'codpes' => $alvo->codpes,
                'roles' => ['Aluno'],
            ])
            ->assertForbidden();

        $this->assertTrue(User::find($alvo->id)->hasRole('Administrador'));
    }
}
