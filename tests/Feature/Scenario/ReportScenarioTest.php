<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\SchoolTerm;
use App\Services\Reports\ReportData;
use App\Services\Reports\ReportGraphService;
use App\Services\Reports\ReportPdfRenderer;
use App\Services\Reports\ReportService;

class ReportScenarioTest extends ScenarioTestCase
{
    public function test_cen_report_001_index_exige_permissao_gerar_relatorio()
    {
        $semPermissao = $this->createUser('');

        $this->actingAs($semPermissao)->get('/reports')->assertForbidden();
    }

    public function test_cen_report_002_index_lista_periodos()
    {
        $secretaria = $this->secretaria();
        $term = $this->createOpenTerm();

        $resp = $this->actingAs($secretaria)->get('/reports');
        $resp->assertOk();

        $this->assertTrue($resp->viewData('schoolterms')->contains('id', $term->id));
    }

    public function test_cen_report_004_make_sem_permissao_e_negado()
    {
        $semPermissao = $this->createUser('');
        $term = $this->createOpenTerm();

        $this->actingAs($semPermissao)
            ->post('/reports/make', ['periodoId' => $term->id])
            ->assertForbidden();
    }

    public function test_cen_report_005_external_exige_token_ano_e_periodo_corretos()
    {
        $this->setEnv('EXTERNAL_REPORT_TOKEN', 'segredo-token');
        $term = $this->createOpenTerm();

        // sem token
        $this->get('/reports/external')->assertJson(['status' => false]);

        // token incorreto
        $this->get('/reports/external?token=errado&ano='.$term->year.'&periodo=1')->assertJson(['status' => false]);

        // sem ano
        $this->get('/reports/external?token=segredo-token')->assertJson(['status' => false]);

        // sem periodo
        $this->get('/reports/external?token=segredo-token&ano='.$term->year)->assertJson(['status' => false]);
    }

    public function test_cen_report_007_external_com_periodo_inexistente_retorna_erro()
    {
        $this->setEnv('EXTERNAL_REPORT_TOKEN', 'segredo-token');
        $this->createOpenTerm();

        $resp = $this->get('/reports/external?token=segredo-token&ano=1999&periodo=1');
        $resp->assertJson(['status' => false, 'message' => 'Não foi encontrado um semestre que atenda sua busca.']);
    }

    public function test_cen_report_006_external_nao_usa_autenticacao_de_sessao()
    {
        $this->setEnv('EXTERNAL_REPORT_TOKEN', 'segredo-token');
        $term = $this->createOpenTerm();

        // sem usuário autenticado, apenas com token válido
        $resp = $this->get('/reports/external?token=segredo-token&ano='.$term->year.'&periodo=1');
        // retorna JSON (não redireciona para login)
        $this->assertFalse($resp->isRedirect());
    }

    public function test_cen_report_008_external_aceita_bearer_header()
    {
        $this->setEnv('EXTERNAL_REPORT_TOKEN', 'segredo-token');

        $resp = $this->withHeader('Authorization', 'Bearer segredo-token')
            ->get('/reports/external');

        $resp->assertJson([
            'status' => false,
            'message' => 'Não foi encontrado o ano.',
        ]);
    }

    public function test_ctn_035_nova_inscricao_regenera_o_pdf(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $graphService = new class extends ReportGraphService {
            public int $calls = 0;

            public function generate(SchoolTerm $term): void
            {
                $this->calls++;
            }
        };

        $this->app->instance(ReportGraphService::class, $graphService);
        $this->app->instance(ReportPdfRenderer::class, new class extends ReportPdfRenderer {
            public function render(string $view, ReportData $data): string
            {
                return '%PDF-1.4 fake '.$view;
            }
        });

        $first = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk()
            ->assertJson(['state' => 'gerando', 'estado' => 'gerando']);

        $this->actingAs($env['secretaria'])
            ->get('/reports/download/'.$first->json('generation'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertSame(1, $graphService->calls);

        $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $env['class']->id,
        ]);

        $second = $this->actingAs($env['secretaria'])
            ->post('/reports/make', ['periodoId' => $env['term']->id])
            ->assertOk()
            ->assertJson(['state' => 'gerando', 'estado' => 'gerando']);

        $this->actingAs($env['secretaria'])
            ->get('/reports/download/'.$second->json('generation'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertSame(2, $graphService->calls);
    }

    public function test_ctn_report_payload_python_deriva_exclusivamente_do_dto_php(): void
    {
        $data = new ReportData(
            termId: 7,
            year: 2026,
            period: '1° Semestre',
            status: 'Em Andamento',
            departments: [
                'MAC' => ['elected' => 3, 'pending' => 1, 'refused' => 2],
            ],
            totals: ['elected' => 3, 'pending' => 1, 'refused' => 2],
            tutorSummary: [],
            internalTables: [],
            externalTables: [],
            graphs: [],
            graphData: [
                'history' => [
                    ['year' => 2025, 'period' => '1° Semestre', 'department' => 'MAC', 'elected' => 1],
                ],
                'courses' => [
                    ['tipo' => 'Graduação', 'local' => 'IME', 'count' => 2],
                ],
            ],
        );

        $payload = app(ReportGraphService::class)->payloadFor($data);

        $this->assertSame(7, $payload['school_term']['id']);
        $this->assertSame(3, $payload['current']['totals']['elected']);
        $this->assertSame(3, $payload['current']['by_department']['MAC']['elected']);
        $this->assertSame(1, $payload['current']['by_department']['MAC']['pending']);
        $this->assertSame(2, $payload['current']['by_department']['MAC']['refused']);
        $this->assertSame(
            [['year' => 2025, 'period' => '1° Semestre', 'department' => 'MAC', 'elected' => 1]],
            $payload['history']
        );
        $this->assertSame(
            [['tipo' => 'Graduação', 'local' => 'IME', 'count' => 2]],
            $payload['courses']
        );
    }

    public function test_ctn_027_turma_fora_dos_quatro_departamentos_aparece_em_outros(): void
    {
        $env = $this->seedEnvironment();

        $otherDepartment = $this->department('FMA', '7777');
        $otherClass = $this->createSchoolClass([
            'school_term_id' => $env['term']->id,
            'department_id' => $otherDepartment->id,
            'coddis' => 'FMA0101',
            'codtur' => '2026199',
        ]);

        $enrollment = $this->createEnrollment([
            'student_id' => $this->createStudent(['nompes' => 'Aluno Fora Dos Departamentos'])->id,
            'school_class_id' => $otherClass->id,
        ]);
        $this->createSelection(['enrollment_id' => $enrollment->id]);

        $data = app(ReportService::class)->forTerm($env['term']);

        $this->assertSame(1, $data->department(ReportService::OTHER_DEPARTMENT_KEY, 'classes'));
        $this->assertSame(1, $data->department(ReportService::OTHER_DEPARTMENT_KEY, 'elected'));
        $this->assertCount(1, $data->internalTables[ReportService::OTHER_DEPARTMENT_KEY]);
        $this->assertCount(1, $data->externalTables[ReportService::OTHER_DEPARTMENT_KEY]);

        $latex = view('reports.latex', ['data' => $data])->render();
        $this->assertStringContainsString('Outros/Interdepartamental', $latex);
        $this->assertStringContainsString('fora dos quatro departamentos oficiais', $latex);
    }

    public function test_ctn_012_relatorio_externo_declara_serie_oficial_de_eleitos(): void
    {
        $this->setEnv('EXTERNAL_REPORT_TOKEN', 'segredo-token');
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

        $this->app->instance(ReportGraphService::class, new class extends ReportGraphService {
            public function generate(SchoolTerm $term): void
            {
            }
        });

        $holder = new \stdClass();
        $holder->view = null;
        $holder->data = null;

        $this->app->instance(ReportPdfRenderer::class, new class($holder) extends ReportPdfRenderer {
            public function __construct(private \stdClass $holder)
            {
            }

            public function render(string $view, ReportData $data): string
            {
                $this->holder->view = $view;
                $this->holder->data = $data;

                return '%PDF-1.4 fake';
            }
        });

        $this->get('/reports/external?token=segredo-token&ano='.$env['term']->year.'&periodo=1')
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertSame('reports.latex-external', $holder->view);
        $this->assertSame(2, $holder->data->totals['elected']);
        $this->assertSame(1, $holder->data->totals['pending']);
        $this->assertSame(1, $holder->data->totals['refused']);

        $latex = view('reports.latex-external', ['data' => $holder->data])->render();
        $this->assertStringContainsString('Série oficial', $latex);
        $this->assertStringContainsString('Ativo', $latex);
        $this->assertStringContainsString('Concluído', $latex);
    }
}
