<?php

namespace Tests\Feature\Scenario;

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
        $this->assertSame(1, $data->totals['selections']);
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
}
