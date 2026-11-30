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
