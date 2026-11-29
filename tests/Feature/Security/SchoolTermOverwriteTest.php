<?php

namespace Tests\Feature\Security;

use App\Models\SchoolTerm;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Scenario\ScenarioTestCase;

class SchoolTermOverwriteTest extends ScenarioTestCase
{
    public function test_payload_duplicado_nao_altera_o_registro_original(): void
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm(['max_enrollments' => 5]);
        $originalPath = $term->public_notice_file_path;

        $this->from('/schoolterms')->actingAs($admin)->post('/schoolterms', [
            'year' => $term->year,
            'period' => $term->period,
            'status' => 'Encerrado',
            'max_enrollments' => 99,
            'public_notice' => UploadedFile::fake()->create('invasor.pdf', 100, 'application/pdf'),
            'started_at' => '01/01/2026',
            'finished_at' => '31/12/2026',
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ])->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('Já existe um período letivo');
        $this->assertSame(1, SchoolTerm::count());

        $term->refresh();
        $this->assertSame('Em Andamento', $term->status);
        $this->assertSame(5, (int) $term->max_enrollments);
        $this->assertSame($originalPath, $term->public_notice_file_path);
    }
}
