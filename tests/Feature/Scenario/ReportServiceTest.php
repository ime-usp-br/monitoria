<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Course;
use App\Services\Reports\ReportService;
use Illuminate\Support\Facades\DB;

class ReportServiceTest extends ScenarioTestCase
{
    public function test_report_service_extrai_os_dados_sem_consultas_na_view()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        Course::create([
            'student_id' => $selection->student_id,
            'schoolterm_id' => $env['term']->id,
            'nomcur' => 'Bacharelado em Ciência da Computação',
            'nomund' => 'Instituto de Matemática e Estatística',
            'sglund' => 'IME',
        ]);

        $data = app(ReportService::class)->forTerm($env['term']);

        $this->assertSame((int) $env['term']->id, $data->termId);
        $this->assertSame(2, $data->totals['classes']);
        $this->assertSame(1, $data->totals['elected']);
        $this->assertSame(0, $data->totals['pending']);
        $this->assertSame(0, $data->totals['refused']);
        $this->assertSame(1, $data->totals['enrollments']);
        $this->assertSame(1, $data->totals['students']);
        $this->assertArrayHasKey('MAC', $data->departments);
        $this->assertSame('Ciência da Computação', $data->department('MAC', 'name'));
        $this->assertCount(1, $data->internalTables['MAC']);
        $this->assertCount(1, $data->externalTables['MAC']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        view('reports.latex', ['data' => $data])->render();

        $this->assertSame([], DB::getQueryLog(), 'O template LaTeX não pode executar consultas.');
    }

    public function test_relatorio_com_turma_sem_solicitacao_conta_cota_zero(): void
    {
        $env = $this->seedEnvironment();

        // Estado normal: a solicitação docente é criada pelo docente, não na
        // importação da turma. Uma turma do período sem solicitação não pode
        // abortar o relatório (FIS-001).
        $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $env['department_mat']->id,
            'coddis' => 'MAT0999',
            'codtur' => '2026199',
        ]);

        $data = app(ReportService::class)->forTerm($env['term']);

        $this->assertSame(3, $data->totals['classes']);
        $this->assertSame(1, $data->department('MAC', 'requested'));
        $this->assertSame(1, $data->department('MAT', 'requested'));
        $this->assertSame(2, $data->totals['requested']);
    }

    public function test_ctn_013_relatorio_agrega_por_turma_com_a_solicitacao_de_referencia(): void
    {
        $env = $this->seedEnvironment();

        $outroInstructor = $this->createInstructor(['department_id' => $env['department_mac']->id]);

        // Turma MAC com duas solicitações: a de maior prioridade é a referência.
        $env['requisition']->update(['priority' => 1, 'requested_number' => 5]);

        $reference = $this->createRequisition([
            'instructor_id' => $outroInstructor->id,
            'school_class_id' => $env['class']->id,
            'priority' => 3,
            'requested_number' => 2,
        ]);

        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        // A turma MAT também possui seleção, para que a agregação por turma
        // possa ser reconciliada com o total do relatório.
        $studentMat = $this->createStudent(['nompes' => 'Aluno Do Mat Agregado']);
        $enrollmentMat = $this->createEnrollment([
            'student_id' => $studentMat->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
        $this->createSelection(['enrollment_id' => $enrollmentMat->id]);

        $data = app(ReportService::class)->forTerm($env['term']);

        $macExternal = collect($data->externalTables['MAC'])
            ->firstWhere('codtur', $env['class']->codtur);
        $this->assertNotNull($macExternal);
        $this->assertSame($reference->id, $macExternal['requisition_id']);
        $this->assertSame(2, $macExternal['requested']);

        $macInternal = collect($data->internalTables['MAC'])
            ->firstWhere('codtur', $env['class']->codtur);
        $this->assertNotNull($macInternal);
        $this->assertSame($reference->id, $macInternal['requisition_id']);
        $this->assertSame(2, $macInternal['requested']);
        $this->assertSame($outroInstructor->getNomAbrev(), $macInternal['instructor']);

        // A agregação por turma em todos os departamentos confere com o total
        // oficial de vagas solicitadas do relatório.
        $somaPorTurma = collect($data->externalTables)
            ->flatten(1)
            ->sum('requested');

        $this->assertSame($data->totals['requested'], $somaPorTurma);
        $this->assertSame(2, $data->department('MAC', 'requested'));
        $this->assertSame(1, $data->department('MAT', 'requested'));
    }

    public function test_ctn_012_eleitos_somam_apenas_ativo_e_concluido(): void
    {
        $env = $this->seedEnvironment();

        $statuses = [
            SelectionStatus::Ativo->value,
            SelectionStatus::Concluido->value,
            SelectionStatus::AguardandoConfirmacao->value,
            SelectionStatus::Recusado->value,
            SelectionStatus::Desligado->value,
        ];

        foreach ($statuses as $index => $status) {
            $enrollment = $index === 0
                ? $env['enrollment']
                : $this->createEnrollment(['school_class_id' => $env['class']->id]);

            $this->createSelection([
                'enrollment_id' => $enrollment->id,
                'sitatl' => $status,
            ]);
        }

        $data = app(ReportService::class)->forTerm($env['term']);

        $this->assertSame(2, $data->totals['elected'], 'Eleitos devem somar apenas Ativo + Concluído.');
        $this->assertSame(1, $data->totals['pending']);
        $this->assertSame(1, $data->totals['refused']);

        $this->assertSame(2, $data->department('MAC', 'elected'));
        $this->assertSame(1, $data->department('MAC', 'pending'));
        $this->assertSame(1, $data->department('MAC', 'refused'));

        $external = $data->externalTables['MAC'][0];
        $this->assertSame(2, $external['elected']);
        $this->assertSame(1, $external['pending']);
        $this->assertSame(1, $external['refused']);

        $internal = $data->internalTables['MAC'][0];
        $this->assertCount(2, $internal['elected']);
        $this->assertCount(1, $internal['pending']);
        $this->assertCount(1, $internal['refused']);

        $latex = view('reports.latex', ['data' => $data])->render();
        $this->assertStringContainsString('Série oficial', $latex);
        $this->assertStringContainsString('Aguardando Confirmação', $latex);
        $this->assertStringContainsString('Recusados', $latex);
    }
}
