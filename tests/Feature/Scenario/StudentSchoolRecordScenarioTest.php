<?php

namespace Tests\Feature\Scenario;

use App\Models\SchoolRecord;
use App\Models\SchoolTerm;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestHelpers\ReplicadoStubs;

class StudentSchoolRecordScenarioTest extends ScenarioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock();
    }

    // ------------------------------------------------------------------
    // Student
    // ------------------------------------------------------------------

    public function test_cen_student_000_busca_json_exige_autenticacao()
    {
        $this->getJson('/students?codpes=1234567')->assertStatus(401);
    }

    public function test_cen_student_000b_busca_json_bloqueia_aluno()
    {
        $this->actingAs($this->aluno())->getJson('/students?codpes=1234567')->assertForbidden();
    }

    public function test_cen_student_001_busca_json_por_codpes_retorna_dados_do_aluno()
    {
        $response = $this->actingAs($this->docente())->getJson('/students?codpes=1234567');

        $response->assertOk()->assertExactJson([
            'codpes' => '1234567',
            'nompes' => 'Aluno Do Ime',
        ]);
    }

    public function test_cen_student_002_busca_json_por_codpes_inexistente_retorna_vazio()
    {
        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', []);

        $response = $this->actingAs($this->docente())->getJson('/students?codpes=999999');

        $response->assertOk()->assertExactJson(['']);
    }

    public function test_cen_student_003_busca_json_por_nompes_retorna_somente_pessoas_com_vinculo_aluno()
    {
        ReplicadoStubs::rule('VP.TIPVIN', [['tipvin' => 'ALUNOGR', 'dtafimvin' => null, 'tipfnc' => null]]);

        $response = $this->actingAs($this->docente())->getJson('/students?nompes=Aluno');

        $response->assertOk();
        $json = $response->json();

        $this->assertIsArray($json);
        $this->assertNotEmpty($json);
        foreach ($json as $aluno) {
            $this->assertArrayHasKey('codpes', $aluno);
            $this->assertArrayHasKey('nompes', $aluno);
        }
    }

    public function test_cen_student_003b_busca_json_por_nompes_sem_resultado_retorna_vazio()
    {
        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', []);

        $response = $this->actingAs($this->docente())->getJson('/students?nompes=Ninguem');

        $response->assertOk()->assertExactJson(['']);
    }

    public function test_cen_student_004_metodos_crud_sem_uso_foram_removidos_e_destroy_e_protegido()
    {
        foreach (['students.create', 'students.store', 'students.show', 'students.edit', 'students.update'] as $route) {
            $this->assertFalse(\Illuminate\Support\Facades\Route::has($route), "Rota {$route} deveria ter sido removida.");
        }

        $aluno = $this->aluno();
        $student = $this->createStudent();

        // exclusão física exige permissão administrativa e depende do DeletionGuard
        $this->actingAs($aluno)->delete('/students/'.$student->id)->assertForbidden();
        $this->assertDatabaseHas('students', ['id' => $student->id]);
    }

    // ------------------------------------------------------------------
    // SchoolRecord
    // ------------------------------------------------------------------

    public function test_cen_schoolrecord_001_create_exige_aluno_no_periodo_de_inscricoes()
    {
        // aluno fora do período de inscrições (janela de inscrição encerrada)
        $closedTerm = $this->createOpenTerm([
            'start_date_enrollments' => now()->subDays(30)->format('d/m/Y'),
            'end_date_enrollments' => now()->subDays(20)->format('d/m/Y'),
            'start_date_requisitions' => now()->subDays(30)->format('d/m/Y'),
            'end_date_requisitions' => now()->subDays(20)->format('d/m/Y'),
            'start_date_evaluations' => now()->subDays(30)->format('d/m/Y'),
            'end_date_evaluations' => now()->subDays(20)->format('d/m/Y'),
        ]);

        $docente = $this->docente();
        $this->actingAs($docente)->get('/schoolRecords/create')->assertForbidden();

        $aluno = $this->aluno();
        $this->from('/')->actingAs($aluno)->get('/schoolRecords/create')->assertRedirect('/');
        $this->assertSessionHasWarningContaining('inscrições encerrado');
    }

    public function test_cen_schoolrecord_002_store_persiste_historico_e_redireciona_para_inscricoes()
    {
        $this->createOpenTerm();
        $aluno = $this->aluno();
        $file = UploadedFile::fake()->create('historico.pdf', 100, 'application/pdf');

        $this->actingAs($aluno)->from('/schoolRecords/create')
            ->post('/schoolRecords', ['file' => $file])
            ->assertRedirect(route('enrollments.index'));

        $this->assertDatabaseHas('school_records', [
            'student_id' => Student::where('codpes', $aluno->codpes)->first()->id,
            'schoolterm_id' => SchoolTerm::getSchoolTermInEnrollmentPeriod()->id,
        ]);

        $record = SchoolRecord::first();
        $this->assertNotNull($record);
        $this->assertStringContainsStringIgnoringCase($file->hashName(), $record->file_path);
    }

    public function test_cen_schoolrecord_003_validacao_arquivo_obrigatorio_pdf_1000kb()
    {
        $this->createOpenTerm();
        $aluno = $this->aluno();

        $this->actingAs($aluno)->post('/schoolRecords', [])->assertSessionHasErrors('file');
        $this->actingAs($aluno)->post('/schoolRecords', ['file' => UploadedFile::fake()->create('x.txt', 100, 'text/plain')])->assertSessionHasErrors('file');
        $this->actingAs($aluno)->post('/schoolRecords', ['file' => UploadedFile::fake()->create('x.pdf', 1100, 'application/pdf')])->assertSessionHasErrors('file');
    }

    public function test_cen_schoolrecord_004_update_versiona_e_preserva_versao_anterior()
    {
        $term = $this->createOpenTerm();
        $student = $this->createStudent(['codpes' => '7654321']);
        $original = $this->createSchoolRecord($student, $term, '20261/antigo.pdf');
        $alunoUser = $this->aluno(['codpes' => $student->codpes], $student);

        $this->actingAs($alunoUser)->from('/enrollments')
            ->patch('/schoolRecords/'.$original->id, ['file' => UploadedFile::fake()->create('novo.pdf', 100, 'application/pdf')])
            ->assertRedirect(route('enrollments.index'));

        $records = SchoolRecord::where('student_id', $student->id)->orderBy('version')->get();

        $this->assertCount(2, $records);
        $this->assertSame([1, 2], $records->pluck('version')->all());
        $this->assertSame(1, $records->where('is_current', true)->count());

        $original->refresh();
        $this->assertSame('20261/antigo.pdf', $original->file_path);
        $this->assertFalse((bool) $original->is_current);

        $current = $records->firstWhere('is_current', true);
        $this->assertSame(2, (int) $current->version);
        $this->assertNotSame('20261/antigo.pdf', $current->file_path);
        $this->assertStringNotContainsString('antigo', $current->file_path);
    }

    public function test_cen_schoolrecord_005_download_valida_existencia_no_storage()
    {
        $term = $this->createOpenTerm();
        $student = $this->createStudent();
        $record = $this->createSchoolRecord($student, $term);

        Storage::put($record->file_path, 'conteudo');

        $secretaria = $this->secretaria();
        $resp = $this->actingAs($secretaria)->post('/schoolrecords/download', ['schoolrecord_id' => $record->id]);
        $resp->assertOk();
        $this->assertStringContainsString('20261.pdf', (string) $resp->headers->get('content-disposition'));

        Storage::delete($record->file_path);

        $this->actingAs($secretaria)
            ->post('/schoolrecords/download', ['schoolrecord_id' => $record->id])
            ->assertNotFound();
    }

    public function test_cen_schoolrecord_005b_download_nome_primeiro_segmento_do_caminho()
    {
        $term = $this->createOpenTerm();
        $student = $this->createStudent();
        $record = $this->createSchoolRecord($student, $term);

        Storage::put($record->file_path, 'conteudo');
        $secretaria = $this->secretaria();

        $resp = $this->actingAs($secretaria)->post('/schoolrecords/download', ['schoolrecord_id' => $record->id]);
        $this->assertStringContainsString('20261.pdf', (string) $resp->headers->get('content-disposition'));
    }

    public function test_cen_schoolrecord_006_metodos_crud_sem_uso_foram_removidos()
    {
        $term = $this->createOpenTerm();
        $student = $this->createStudent();
        $aluno = $this->aluno(['codpes' => $student->codpes], $student);
        $record = $this->createSchoolRecord($student, $term);

        foreach (['schoolRecords.index', 'schoolRecords.show', 'schoolRecords.edit', 'schoolRecords.destroy'] as $route) {
            $this->assertFalse(Route::has($route), "Rota {$route} deveria ter sido removida.");
        }

        // CRUD sem uso não pode mais responder 200 sem efeito: os verbos que
        // não existem na rota de update são rejeitados com 405 e o histórico é
        // preservado por versionamento.
        $this->actingAs($aluno)->get('/schoolRecords')->assertStatus(405);
        $this->actingAs($aluno)->get('/schoolRecords/'.$record->id)->assertStatus(405);
        $this->actingAs($aluno)->get('/schoolRecords/'.$record->id.'/edit')->assertNotFound();
        $this->actingAs($aluno)->delete('/schoolRecords/'.$record->id)->assertStatus(405);
        $this->assertDatabaseHas('school_records', ['id' => $record->id]);
    }

    public function test_ctn_029_dois_envios_mantem_uma_unica_versao_vigente_e_preservam_as_anteriores()
    {
        $this->createOpenTerm();
        $aluno = $this->aluno();
        $student = Student::where('codpes', $aluno->codpes)->firstOrFail();

        $firstFile = UploadedFile::fake()->create('historico-v1.pdf', 100, 'application/pdf');
        $this->actingAs($aluno)->from('/schoolRecords/create')
            ->post('/schoolRecords', ['file' => $firstFile])
            ->assertRedirect(route('enrollments.index'));

        $first = SchoolRecord::where('student_id', $student->id)->firstOrFail();
        $this->assertSame(1, (int) $first->version);
        $this->assertTrue((bool) $first->is_current);

        $secondFile = UploadedFile::fake()->create('historico-v2.pdf', 100, 'application/pdf');
        $this->actingAs($aluno)->from('/schoolRecords/create')
            ->post('/schoolRecords', ['file' => $secondFile])
            ->assertRedirect(route('enrollments.index'));

        $records = SchoolRecord::where('student_id', $student->id)->orderBy('version')->get();

        $this->assertCount(2, $records);
        $this->assertSame([1, 2], $records->pluck('version')->all());
        $this->assertSame(1, $records->where('is_current', true)->count());

        $current = $records->firstWhere('is_current', true);
        $this->assertSame(2, (int) $current->version);
        $this->assertSame($first->file_path, $records->firstWhere('version', 1)->file_path);
        $this->assertNotSame($first->file_path, $current->file_path);

        // A elegibilidade usa exclusivamente a versão vigente.
        $this->assertSame(
            $current->id,
            Student::whereKey($student->getKey())->firstOrFail()->getSchoolRecordFromOpenSchoolTerm()->id
        );
    }

    public function test_ctn_029b_reenvio_pela_ui_cria_nova_versao_vigente_e_preserva_anterior()
    {
        $this->createOpenTerm();
        $aluno = $this->aluno();
        $student = Student::where('codpes', $aluno->codpes)->firstOrFail();

        $this->actingAs($aluno)->from('/schoolRecords/create')
            ->post('/schoolRecords', ['file' => UploadedFile::fake()->create('historico-v1.pdf', 100, 'application/pdf')])
            ->assertRedirect(route('enrollments.index'));

        $v1 = SchoolRecord::where('student_id', $student->id)
            ->where('is_current', true)
            ->firstOrFail();
        $v1Path = $v1->file_path;

        // Reenvio pelo caminho real da UI: PATCH no registro vigente.
        $this->actingAs($aluno)->from('/enrollments')
            ->patch('/schoolRecords/'.$v1->id, ['file' => UploadedFile::fake()->create('historico-v2.pdf', 100, 'application/pdf')])
            ->assertRedirect(route('enrollments.index'));

        $records = SchoolRecord::where('student_id', $student->id)->orderBy('version')->get();

        $this->assertCount(2, $records);
        $this->assertSame([1, 2], $records->pluck('version')->all());
        $this->assertSame(1, $records->where('is_current', true)->count());

        $v1->refresh();
        $this->assertSame($v1Path, $v1->file_path);
        $this->assertFalse((bool) $v1->is_current);

        $v2 = $records->firstWhere('is_current', true);
        $this->assertSame(2, (int) $v2->version);
        $this->assertNotSame($v1Path, $v2->file_path);
        $this->assertSame($v2->id, $student->fresh()->getSchoolRecordFromOpenSchoolTerm()->id);

        // Versões históricas preservadas não podem ser reescritas por id.
        $this->actingAs($aluno)
            ->patch('/schoolRecords/'.$v1->id, ['file' => UploadedFile::fake()->create('historico-v3.pdf', 100, 'application/pdf')])
            ->assertForbidden();
        $this->assertCount(2, SchoolRecord::where('student_id', $student->id)->get());
    }
}