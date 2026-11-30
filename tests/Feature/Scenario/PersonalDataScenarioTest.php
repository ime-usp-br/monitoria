<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\AuditLog;
use App\Models\Recommendation;
use App\Models\Scholarship;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;

class PersonalDataScenarioTest extends ScenarioTestCase
{
    public function test_ctn_018_titular_acessa_area_exporta_e_solicitacao_fica_registrada(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->get('/meus-dados')
            ->assertOk()
            ->assertSee('Meus Dados')
            ->assertSee('Exportar meus dados');

        $response = $this->actingAs($env['aluno'])->post('/meus-dados/exportacao');

        $response->assertOk();
        $this->assertStringContainsString(
            'attachment',
            (string) $response->headers->get('Content-Disposition')
        );
        $this->assertStringContainsString(
            'application/json',
            (string) $response->headers->get('Content-Type')
        );

        $content = (string) $response->getContent();

        // O teste abre o arquivo entregue ao titular.
        Storage::disk('local')->put('exports/meus-dados.json', $content);
        $decoded = json_decode((string) Storage::disk('local')->get('exports/meus-dados.json'), true);

        $this->assertIsArray($decoded);
        $this->assertSame((string) $env['student']->codpes, $decoded['titular']['usuario']['codpes']);
        $this->assertSame($env['student']->nompes, $decoded['titular']['aluno']['nome']);
        $this->assertSame($env['student']->codema, $decoded['titular']['aluno']['email']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditLogger::PERSONAL_DATA_EXPORTED,
            'actor_id' => $env['aluno']->id,
        ]);
    }

    public function test_exportacao_contem_apenas_dados_do_titular_e_mascara_terceiros(): void
    {
        $env = $this->seedEnvironment();

        $other = $this->createStudent([
            'codpes' => '98765432',
            'nompes' => 'Outro Aluno Sigiloso',
            'codema' => 'outro.sigiloso@ime.usp.br',
        ]);

        $otherEnrollment = $this->createEnrollment([
            'student_id' => $other->id,
            'school_class_id' => $env['class']->id,
        ]);

        $otherSelection = $this->createSelection([
            'enrollment_id' => $otherEnrollment->id,
            'sitatl' => SelectionStatus::Desligado->value,
            'motdes' => 'Motivo sigiloso do outro aluno',
        ]);

        $scholarship = Scholarship::first();
        $ownScholarship = Scholarship::where('name', 'PAE')->firstOrFail();

        $env['enrollment']->others_scholarships()->attach($ownScholarship);

        $env['requisition']->update([
            'comments' => 'Comentario sigiloso do docente sobre outro aluno',
        ]);
        $env['requisition']->others_scholarships()->attach($scholarship);

        Recommendation::create([
            'student_id' => $other->id,
            'requisition_id' => $env['requisition']->id,
        ]);

        $ownSelection = $this->createSelection([
            'enrollment_id' => $env['enrollment']->id,
        ]);

        AuditLog::record(AuditLogger::SELECTION_CREATED, [
            'actor_id' => $env['aluno']->id,
            'actor_codpes' => (string) $env['aluno']->codpes,
            'entity_type' => \App\Models\Selection::class,
            'entity_id' => $ownSelection->id,
            'before' => null,
            'after' => [
                'codpes' => (string) $env['student']->codpes,
                'student' => [
                    'nompes' => $env['student']->nompes,
                    'email' => $env['student']->codema,
                ],
                'recommendations' => [
                    (string) $other->codpes,
                    (string) $env['student']->codpes,
                ],
                'comments' => 'Texto pessoal do titular',
                'motdes' => 'Motivo pessoal do titular',
                'sitatl' => 'Ativo',
            ],
        ]);

        $response = $this->actingAs($env['aluno'])->post('/meus-dados/exportacao');
        $response->assertOk();

        Storage::disk('local')->put('exports/compartilhado.json', (string) $response->getContent());
        $raw = (string) Storage::disk('local')->get('exports/compartilhado.json');

        $forbidden = [
            (string) $other->codpes,
            (string) $other->nompes,
            (string) $other->codema,
            (string) $env['instructor']->codpes,
            (string) $env['instructor']->nompes,
            'Motivo sigiloso do outro aluno',
            'Comentario sigiloso do docente sobre outro aluno',
            (string) $scholarship->name,
        ];

        foreach ($forbidden as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $raw,
                "A exportação não pode conter dado de terceiro: {$secret}"
            );
        }

        $this->assertStringContainsString((string) $env['student']->codpes, $raw);
        $this->assertStringContainsString($env['student']->nompes, $raw);
        $this->assertStringContainsString($env['student']->codema, $raw);
        $this->assertStringContainsString('***', $raw);

        $decoded = json_decode($raw, true);
        $this->assertIsArray($decoded);
        $this->assertSame(
            [$ownSelection->id],
            array_map(static fn (array $selection): int => (int) $selection['id'], $decoded['selecoes'])
        );
        $this->assertNotContains(
            $otherSelection->id,
            array_map(static fn (array $selection): int => (int) $selection['id'], $decoded['selecoes'])
        );

        // O dado de bolsa do próprio titular permanece acessível.
        $this->assertContains($ownScholarship->name, $decoded['inscricoes'][0]['bolsas']);

        // Os dados da solicitação compartilhada existem, mas mascarados.
        $shared = $decoded['selecoes'][0]['solicitacao_vinculada'];
        $this->assertSame(['***'], $shared['bolsas']);
        $this->assertSame(
            [['aluno' => '***', 'codpes' => '***']],
            $shared['indicacoes']
        );
        $this->assertSame(
            ['codpes' => '***', 'nome' => '***'],
            $shared['docente_responsavel']
        );
        $this->assertSame('***', $shared['comentarios']);

        $auditSection = collect($decoded['trilha_auditoria'])
            ->firstWhere('acao', AuditLogger::SELECTION_CREATED);

        $this->assertNotNull($auditSection);
        $this->assertSame(['***', (string) $env['student']->codpes], $auditSection['depois']['recommendations']);
        $this->assertSame('***', $auditSection['depois']['comments']);
        $this->assertSame('***', $auditSection['depois']['motdes']);
        $this->assertSame('Ativo', $auditSection['depois']['sitatl']);
    }

    public function test_area_e_exportacao_exigem_autenticacao(): void
    {
        $this->get('/meus-dados')->assertRedirect();
        $this->post('/meus-dados/exportacao')->assertRedirect();
    }
}
