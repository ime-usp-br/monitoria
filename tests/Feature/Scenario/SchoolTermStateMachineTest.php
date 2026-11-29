<?php

namespace Tests\Feature\Scenario;

use App\Models\SchoolTerm;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class SchoolTermStateMachineTest extends ScenarioTestCase
{
    public function test_um_em_preparacao_e_um_em_andamento_simultaneos(): void
    {
        $admin = $this->admin();
        $andamento = $this->createOpenTerm();

        $this->actingAs($admin)->post('/schoolterms', $this->payload([
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => 'Em Preparação',
        ]))->assertRedirect('/schoolterms');

        $this->assertDatabaseHas('school_terms', ['id' => $andamento->id, 'status' => 'Em Andamento']);
        $this->assertDatabaseHas('school_terms', [
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => 'Em Preparação',
        ]);
        $this->assertSame(1, SchoolTerm::where('status', 'Em Preparação')->count());
        $this->assertSame(1, SchoolTerm::where('status', 'Em Andamento')->count());
    }

    public function test_segundo_em_preparacao_e_bloqueado(): void
    {
        $admin = $this->admin();
        SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2030,
            'period' => '1° Semestre',
            'status' => 'Em Preparação',
        ]));

        $this->from('/schoolterms')->actingAs($admin)->post('/schoolterms', $this->payload([
            'year' => 2031,
            'period' => '1° Semestre',
            'status' => 'Em Preparação',
        ]))->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('apenas um período letivo');
        $this->assertDatabaseMissing('school_terms', ['year' => 2031]);
    }

    public function test_segundo_em_andamento_e_bloqueado(): void
    {
        $admin = $this->admin();
        $this->createOpenTerm();

        $this->from('/schoolterms')->actingAs($admin)->post('/schoolterms', $this->payload([
            'year' => 2031,
            'period' => '1° Semestre',
            'status' => 'Em Andamento',
        ]))->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('apenas um período letivo');
        $this->assertDatabaseMissing('school_terms', ['year' => 2031]);
    }

    public function test_encerrado_e_livre_sem_limite(): void
    {
        $admin = $this->admin();
        $this->createOpenTerm();

        foreach ([2029, 2030] as $year) {
            $this->actingAs($admin)->post('/schoolterms', $this->payload([
                'year' => $year,
                'period' => '1° Semestre',
                'status' => 'Encerrado',
            ]))->assertRedirect('/schoolterms');
        }

        $this->assertSame(2, SchoolTerm::where('status', 'Encerrado')->count());
    }

    public function test_banco_impede_dois_status_no_mesmo_slot(): void
    {
        $this->createOpenTerm();

        $this->expectException(QueryException::class);
        SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2032,
            'period' => '2° Semestre',
            'status' => 'Em Andamento',
        ]));
    }

    public function test_reabertura_por_admin_e_auditada_com_justificativa(): void
    {
        Carbon::setTestNow('2026-06-30 12:00:00');
        $admin = $this->admin();
        $term = $this->createOpenTerm([
            'year' => 2026,
            'status' => 'Encerrado',
        ]);

        $this->from('/schoolterms')->actingAs($admin)->put('/schoolterms/'.$term->id, $this->payload([
            'year' => 2026,
            'period' => $term->period,
            'status' => 'Em Andamento',
            'justificativa' => 'Reabertura autorizada pela Comissão.',
        ]))->assertRedirect('/schoolterms');

        $this->assertDatabaseHas('school_terms', ['id' => $term->id, 'status' => 'Em Andamento']);

        $log = DB::table('audit_logs')
            ->where('action', 'school_term.updated')
            ->where('entity_id', $term->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('Encerrado', json_decode($log->before, true)['status']);
        $this->assertSame('Em Andamento', json_decode($log->after, true)['status']);

        Carbon::setTestNow();
    }

    public function test_reabertura_sem_justificativa_e_bloqueada(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm([
            'year' => 2026,
            'status' => 'Encerrado',
        ]);

        $this->from('/schoolterms')->actingAs($admin)->put('/schoolterms/'.$term->id, $this->payload([
            'year' => 2026,
            'period' => $term->period,
            'status' => 'Em Andamento',
        ]))->assertSessionHasErrors('status');

        $this->assertDatabaseHas('school_terms', ['id' => $term->id, 'status' => 'Encerrado']);
    }

    public function test_vigencia_reconcilia_status_canonico_com_datas(): void
    {
        $term = $this->createClosedTerm([
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
        ]);

        Carbon::setTestNow('2026-03-15 12:00:00');
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow('2026-04-15 12:00:00');
        $term->status = 'Em Andamento';
        $term->save();

        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'year' => 2026,
            'period' => '1° Semestre',
            'status' => 'Em Andamento',
            'max_enrollments' => 5,
            'public_notice' => UploadedFile::fake()->create('edital.pdf', 100, 'application/pdf'),
            'started_at' => '01/01/2026',
            'finished_at' => '31/12/2026',
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ], $overrides);
    }
}
