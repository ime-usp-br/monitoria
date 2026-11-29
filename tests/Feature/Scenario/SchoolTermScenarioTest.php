<?php

namespace Tests\Feature\Scenario;

use App\Enums\SchoolTermStatus;
use App\Models\SchoolTerm;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SchoolTermScenarioTest extends ScenarioTestCase
{
    public function test_cen_schoolterm_001_criar_periodo_em_andamento_quando_outro_existe_bloqueado()
    {
        $this->secretaria();
        $admin = $this->admin();

        $open = $this->createOpenTerm();
        $countBefore = SchoolTerm::count();

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->post('/schoolterms', $this->payload(['year' => 2027, 'period' => '1° Semestre', 'status' => 'Em Andamento']))
            ->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('apenas um período letivo');
        $this->assertSame($countBefore, SchoolTerm::count());
        $this->assertDatabaseHas('school_terms', ['id' => $open->id, 'status' => 'Em Andamento']);
    }

    public function test_cen_schoolterm_002_criar_periodo_encerrado_com_outro_em_andamento_eh_permitido()
    {
        $admin = $this->admin();
        $this->createOpenTerm();

        $this->actingAs($admin)
            ->post('/schoolterms', $this->payload(['year' => 2027, 'period' => '1° Semestre', 'status' => 'Encerrado']))
            ->assertRedirect('/schoolterms');

        $this->assertDatabaseHas('school_terms', ['year' => 2027, 'period' => '1° Semestre', 'status' => 'Encerrado']);
        $this->assertSame(1, SchoolTerm::where('status', SchoolTermStatus::EmAndamento->value)->count());
    }

    public function test_cen_schoolterm_003_criar_periodo_com_inicio_depois_do_fim_rejeitado()
    {
        $admin = $this->admin();
        $this->createOpenTerm();

        $this->actingAs($admin)
            ->from('/schoolterms')
            ->post('/schoolterms', $this->payload([
                'year' => 2027,
                'start_date_requisitions' => '28/02/2026',
                'end_date_requisitions' => '01/02/2026',
            ]))
            ->assertSessionHasErrors('start_date_requisitions');

        $this->assertDatabaseMissing('school_terms', ['year' => 2027]);
    }

    public function test_cen_schoolterm_004_ano_periodo_duplicado_eh_rejeitado_sem_sobrescrever()
    {
        $admin = $this->admin();
        $open = $this->createOpenTerm();
        $this->assertSame(1, SchoolTerm::count());

        $this->from('/schoolterms')->actingAs($admin)
            ->post('/schoolterms', $this->payload([
                'year' => $open->year,
                'period' => $open->period,
                'status' => 'Encerrado',
            ]))
            ->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('Já existe um período letivo');
        $this->assertSame(1, SchoolTerm::count());
        $this->assertDatabaseHas('school_terms', ['id' => $open->id, 'status' => 'Em Andamento', 'year' => $open->year]);
        $this->assertDatabaseMissing('school_terms', ['id' => $open->id, 'status' => 'Encerrado']);
    }

    public function test_cen_schoolterm_005_validacoes_do_formulario()
    {
        $admin = $this->admin();

        $cases = [
            'year_nao_numerico' => ['year' => 'abc'],
            'period_invalido' => ['period' => '3° Semestre'],
            'status_invalido' => ['status' => 'Semi-aberto'],
            'max_enrollments_zero' => ['max_enrollments' => 0],
            'max_enrollments_nao_numerico' => ['max_enrollments' => 'x'],
            'data_formato_invalido' => ['start_date_requisitions' => '2026-02-01'],
        ];

        foreach ($cases as $key => $overrides) {
            $this->actingAs($admin)->post('/schoolterms', $this->payload($overrides))->assertSessionHasErrors();
        }
    }

    public function test_cen_schoolterm_006_edital_pdf_armazenado_sob_pasta_do_periodo()
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/schoolterms', $this->payload([
            'year' => 2026,
            'period' => '1° Semestre',
        ]))->assertRedirect('/schoolterms');

        $term = SchoolTerm::where('year', 2026)->where('period', '1° Semestre')->first();
        $this->assertNotNull($term);
        $this->assertStringStartsWith('20261/', $term->public_notice_file_path);
    }

    public function test_cen_schoolterm_007_edital_nao_pdf_rejeitado()
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/schoolterms', $this->payload(['public_notice' => UploadedFile::fake()->create('edital.txt', 100, 'text/plain')]))
            ->assertSessionHasErrors('public_notice');
    }

    public function test_cen_schoolterm_008_edital_acima_de_1000kb_rejeitado()
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post('/schoolterms', $this->payload(['public_notice' => UploadedFile::fake()->create('edital.pdf', 1024, 'application/pdf')]))
            ->assertSessionHasErrors('public_notice');
    }

    public function test_cen_schoolterm_009_atualizar_para_em_andamento_com_outro_existente_bloqueado()
    {
        $admin = $this->admin();
        $a = $this->createOpenTerm();
        $b = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2027,
            'period' => '1° Semestre',
            'status' => 'Encerrado',
        ]));

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->put('/schoolterms/'.$b->id, $this->payload(['year' => 2027, 'status' => 'Em Andamento']))
            ->assertRedirect('/schoolterms');

        $this->assertSessionHasWarningContaining('apenas um período letivo');
        $this->assertDatabaseHas('school_terms', ['id' => $b->id, 'status' => 'Encerrado']);
        $this->assertDatabaseHas('school_terms', ['id' => $a->id, 'status' => 'Em Andamento']);
    }

    public function test_cen_schoolterm_010_atualizar_proprio_periodo_em_andamento_permitido()
    {
        $admin = $this->admin();
        $a = $this->createOpenTerm();

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->put('/schoolterms/'.$a->id, $this->payload(['year' => $a->year, 'period' => $a->period, 'status' => 'Em Andamento', 'max_enrollments' => 9]))
            ->assertRedirect('/schoolterms');

        $this->assertDatabaseHas('school_terms', ['id' => $a->id, 'status' => 'Em Andamento', 'max_enrollments' => 9]);
        $this->assertSame(1, SchoolTerm::where('status', SchoolTermStatus::EmAndamento->value)->count());
    }

    public function test_cen_schoolterm_011_atualizar_de_em_preparacao_para_em_andamento_permitido()
    {
        $admin = $this->admin();
        $b = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => 2027,
            'period' => '1° Semestre',
            'status' => 'Em Preparação',
        ]));

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->put('/schoolterms/'.$b->id, $this->payload(['year' => 2027, 'status' => 'Em Andamento']))
            ->assertRedirect('/schoolterms');

        $this->assertDatabaseHas('school_terms', ['id' => $b->id, 'status' => 'Em Andamento']);
        $this->assertSame(1, SchoolTerm::where('status', SchoolTermStatus::EmAndamento->value)->count());
    }

    public function test_cen_schoolterm_012_substituir_edital_na_atualizacao()
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $oldPath = $term->public_notice_file_path;

        $newFile = UploadedFile::fake()->create('novo-edital.pdf', 100, 'application/pdf');

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->put('/schoolterms/'.$term->id, $this->payload(['public_notice' => $newFile]))
            ->assertRedirect('/schoolterms');

        $term->refresh();
        $this->assertNotSame($oldPath, $term->public_notice_file_path);
        $this->assertStringStartsWith($term->year.$term->period[0].'/', $term->public_notice_file_path);
    }

    public function test_cen_schoolterm_013_atualizacao_sem_edital_mantem_caminho()
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $oldPath = $term->public_notice_file_path;

        $payload = $this->payload();
        unset($payload['public_notice']);

        $this->from('/schoolterms')
            ->actingAs($admin)
            ->put('/schoolterms/'.$term->id, $payload)
            ->assertRedirect('/schoolterms');

        $term->refresh();
        $this->assertSame($oldPath, $term->public_notice_file_path);
    }

    public function test_cen_schoolterm_014_baixar_edital_por_link_get_do_semestre()
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => '20261/edital.pdf']);
        Storage::put('20261/edital.pdf', 'conteudo do edital');

        $this->get('/schoolterms/'.$term->id.'/edital')
            ->assertDownload('edital_monitoria_'.$term->year.'_1.pdf');
    }

    public function test_cen_schoolterm_015_baixar_edital_com_arquivo_inexistente_falha()
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => '20261/nao-existe.pdf']);

        $this->get('/schoolterms/'.$term->id.'/edital')->assertNotFound();
    }

    public function test_cen_schoolterm_017_download_ignora_path_adulterado_e_exige_edital_do_semestre()
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => '20261/edital.pdf']);
        Storage::put('20261/edital.pdf', 'conteudo do edital');
        Storage::put('20261/segredo.pdf', 'conteudo privado');

        $this->get('/schoolterms/'.$term->id.'/edital?path=20261/segredo.pdf')
            ->assertDownload('edital_monitoria_'.$term->year.'_1.pdf');

        $withoutNotice = $this->createClosedTerm(['public_notice_file_path' => null]);
        $this->get('/schoolterms/'.$withoutNotice->id.'/edital')->assertNotFound();
    }

    public function test_cen_schoolterm_016_deletar_periodo_com_historico_bloqueia_e_vazio_exclui()
    {
        $admin = $this->admin();
        $term = $this->createOpenTerm();
        $this->createSchoolClass(['school_term_id' => $term->id]);

        $this->from('/schoolterms')->actingAs($admin)->delete('/schoolterms/'.$term->id);

        $this->assertSessionHasWarningContaining('Exclusão bloqueada');
        $this->assertDatabaseHas('school_terms', ['id' => $term->id]);

        $empty = $this->createOpenTerm([
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => SchoolTermStatus::Encerrado->value,
        ]);

        $this->from('/schoolterms')->actingAs($admin)->delete('/schoolterms/'.$empty->id);

        $this->assertDatabaseMissing('school_terms', ['id' => $empty->id]);
    }

    public function test_cen_schoolterm_017_index_lista_periodos_em_ordem_decrescente()
    {
        $this->createClosedTerm(); // 2025, 2° Semestre
        $this->createOpenTerm();   // 2026, 1° Semestre
        SchoolTerm::create(array_merge($this->openTermAttributes(), ['year' => 2027, 'period' => '2° Semestre', 'status' => 'Encerrado']));

        $secretaria = $this->secretaria();
        $response = $this->actingAs($secretaria)->get('/schoolterms');

        $response->assertOk();
        $periodos = $response->viewData('periodos');
        $keys = $periodos->map(fn ($p) => $p->year.'-'.$p->period)->values()->all();

        $expected = $periodos->map(fn ($p) => $p->year.'-'.$p->period)->sortDesc()->values()->all();
        $this->assertSame($expected, $keys);
    }

    public function test_cen_schoolterm_018_acessos_sem_permissao_negados()
    {
        $semPermissao = $this->createUser('');
        $term = $this->createOpenTerm();

        $this->actingAs($semPermissao)->get('/schoolterms')->assertForbidden();
        $this->actingAs($semPermissao)->get('/schoolterms/create')->assertForbidden();
        $this->actingAs($semPermissao)->post('/schoolterms', $this->payload())->assertForbidden();
        $this->actingAs($semPermissao)->get('/schoolterms/'.$term->id.'/edit')->assertForbidden();
        $this->actingAs($semPermissao)->put('/schoolterms/'.$term->id, $this->payload())->assertForbidden();
        $this->actingAs($semPermissao)->delete('/schoolterms/'.$term->id)->assertForbidden();
    }

    public function test_cen_schoolterm_019_persistencia_de_datas_normalizada_mutators()
    {
        $term = new SchoolTerm(array_merge($this->openTermAttributes(), [
            'year' => 2026,
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
        ]));
        $term->save();

        $this->assertSame('2026-02-01 00:00:00', DB::table('school_terms')->where('id', $term->id)->value('start_date_requisitions'));
        $this->assertSame('2026-02-28 23:59:59', DB::table('school_terms')->where('id', $term->id)->value('end_date_requisitions'));

        $fresh = SchoolTerm::find($term->id);
        $this->assertSame('01/02/2026', $fresh->start_date_requisitions);
        $this->assertSame('28/02/2026', $fresh->end_date_requisitions);
    }

    public function test_cen_schoolterm_020_auxiliar_de_periodo_de_solicitacao()
    {
        $term = new SchoolTerm(array_merge($this->openTermAttributes(), [
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
        ]));
        $term->save();

        Carbon::setTestNow('2026-02-15 12:00:00');
        $this->assertSame(1, SchoolTerm::isRequisitionPeriod());

        Carbon::setTestNow('2026-02-28 23:59:59');
        $this->assertSame(1, SchoolTerm::isRequisitionPeriod());
        $this->assertNotNull(SchoolTerm::getSchoolTermInRequisitionPeriod());

        Carbon::setTestNow('2026-03-01 00:00:00');
        $this->assertSame(0, SchoolTerm::isRequisitionPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInRequisitionPeriod());

        Carbon::setTestNow();
    }

    public function test_cen_schoolterm_021_auxiliar_de_periodo_de_inscricao()
    {
        $term = new SchoolTerm(array_merge($this->openTermAttributes(), [
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
        ]));
        $term->save();

        Carbon::setTestNow('2026-03-10 12:00:00');
        $this->assertSame(1, SchoolTerm::isEnrollmentPeriod());

        Carbon::setTestNow('2026-03-31 23:59:59');
        $this->assertSame(1, SchoolTerm::isEnrollmentPeriod());
        $this->assertNotNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow('2026-04-01 00:00:00');
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow();
    }

    public function test_cen_schoolterm_022_auxiliar_de_periodo_de_avaliacao()
    {
        $term = new SchoolTerm(array_merge($this->openTermAttributes(), [
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ]));
        $term->save();

        Carbon::setTestNow('2026-07-15 12:00:00');
        $this->assertSame(1, $term->isInEvaluationPeriod());
        $this->assertSame(1, $term->fresh()->isInEvaluationPeriod());

        Carbon::setTestNow('2026-07-31 23:59:59');
        $this->assertSame(1, $term->fresh()->isInEvaluationPeriod());
        $this->assertSame(1, SchoolTerm::isEvaluationPeriod());
        $this->assertNotNull(SchoolTerm::getSchoolTermInEvaluationPeriod());

        Carbon::setTestNow('2026-08-01 00:00:00');
        $this->assertSame(0, $term->fresh()->isInEvaluationPeriod());
        $this->assertSame(0, SchoolTerm::isEvaluationPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEvaluationPeriod());

        Carbon::setTestNow();
    }

    public function test_cen_schoolterm_023_status_encerrado_com_janela_aberta_nao_abre_periodo()
    {
        $this->createClosedTerm([
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
        ]);

        Carbon::setTestNow('2026-03-15 12:00:00');
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow();
    }

    public function test_cen_schoolterm_024_status_em_andamento_com_janela_expirada_nao_abre_periodo()
    {
        $this->createOpenTerm([
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ]);

        Carbon::setTestNow('2026-08-01 00:00:00');
        $this->assertSame(0, SchoolTerm::isEvaluationPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEvaluationPeriod());

        Carbon::setTestNow();
    }

    // ------------------------------------------------------------------

    protected function payload(array $overrides = []): array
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