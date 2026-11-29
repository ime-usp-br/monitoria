<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Services\Replicado\ReplicadoUnavailableException;
use Tests\TestHelpers\ReplicadoStubs;

/**
 * CTN-034 no fluxo real de escrita de aluno via `Student`.
 *
 * Indisponibilidade do Replicado não pode virar aluno em branco nem derrubar a
 * home com 500; ausência de dados também não pode produzir registro vazio.
 */
class StudentScenarioTest extends ScenarioTestCase
{
    public function test_ctn_034_indisponibilidade_nao_cria_aluno_em_branco_na_home(): void
    {
        $aluno = $this->createUser('Aluno', ['codpes' => '5500001', 'name' => 'Aluno Sem Replicado']);
        Student::where('codpes', '5500001')->delete();

        ReplicadoStubs::mode('unavailable');

        // Falha externa não pode derrubar o login/home nem criar aluno em branco.
        $this->actingAs($aluno)->get('/')->assertOk();

        $this->assertDatabaseMissing('students', ['codpes' => '5500001']);
    }

    public function test_ctn_034_escrita_de_aluno_falha_fechada_sem_registro_em_branco(): void
    {
        ReplicadoStubs::mode('unavailable');

        try {
            $data = Student::getFromReplicadoByCodpes('5500002');
            Student::updateOrCreate(['codpes' => '5500002'], (array) $data);
            $this->fail('A indisponibilidade do Replicado deveria impedir a escrita do aluno.');
        } catch (ReplicadoUnavailableException $exception) {
            $this->assertStringContainsString('indispon', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseMissing('students', ['codpes' => '5500002']);
    }

    public function test_ctn_034_ausencia_de_dados_nao_cria_aluno_em_branco_na_home(): void
    {
        $aluno = $this->createUser('Aluno', ['codpes' => '5500003', 'name' => 'Aluno Inexistente']);
        Student::where('codpes', '5500003')->delete();

        ReplicadoStubs::mode('not_found');

        $this->actingAs($aluno)->get('/')->assertOk();

        $this->assertDatabaseMissing('students', ['codpes' => '5500003']);
    }

    public function test_home_sincroniza_aluno_apenas_com_dados_reais_do_replicado(): void
    {
        $aluno = $this->createUser('Aluno', ['codpes' => '5500004', 'name' => 'Aluno Real']);
        Student::where('codpes', '5500004')->delete();

        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', [[
            'codpes' => '5500004',
            'nompes' => 'Aluno Real',
            'nome_social' => null,
            'codema' => 'aluno.real@ime.usp.br',
        ]]);

        $this->actingAs($aluno)->get('/')->assertOk();

        $this->assertDatabaseHas('students', [
            'codpes' => '5500004',
            'nompes' => 'Aluno Real',
            'codema' => 'aluno.real@ime.usp.br',
        ]);
    }

    public function test_ctn_034_indisponibilidade_nao_cria_docente_em_branco_na_home(): void
    {
        $docente = $this->createUser('Docente', ['codpes' => '5500005', 'name' => 'Docente Sem Replicado']);
        Instructor::where('codpes', '5500005')->delete();

        ReplicadoStubs::mode('unavailable');

        $this->actingAs($docente)->get('/')->assertOk();

        $this->assertDatabaseMissing('instructors', ['codpes' => '5500005']);
    }
}
