<?php

namespace Tests\Feature\Scenario;

use App\Models\Student;
use App\Models\User;
use App\Services\Replicado\ReplicadoService;
use App\Services\Replicado\ReplicadoUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestHelpers\ReplicadoStubs;

class ReplicadoResilienceTest extends ScenarioTestCase
{
    public function test_ctn_034_indisponibilidade_retorna_unavailable_e_nao_vazio(): void
    {
        ReplicadoStubs::mode('unavailable');

        $result = app(ReplicadoService::class)->fetchAll('SELECT 1 AS total');

        $this->assertSame(\App\Services\Replicado\ReplicadoResult::UNAVAILABLE, $result->status);
        $this->assertTrue($result->isUnavailable());
        $this->assertFalse($result->isOk());
        $this->assertFalse($result->isNotFound());
        // indisponibilidade não é "lista vazia": não é um resultado vazio válido
        $this->assertFalse($result->isEmpty());
    }

    public function test_ctn_034_ausencia_de_dados_retorna_vazio_tipado(): void
    {
        ReplicadoStubs::mode('ok');

        $service = app(ReplicadoService::class);

        $lista = $service->fetchAll('SELECT 1 AS total');
        $this->assertTrue($lista->isOk());
        $this->assertTrue($lista->isEmpty());
        $this->assertFalse($lista->isUnavailable());

        $linha = $service->fetch('SELECT 1 AS total');
        $this->assertTrue($linha->isNotFound());
        $this->assertTrue($linha->isEmpty());
        $this->assertFalse($linha->isUnavailable());
    }

    public function test_ctn_034_rows_nao_converte_indisponibilidade_em_lista_vazia(): void
    {
        ReplicadoStubs::mode('unavailable');

        $this->expectException(ReplicadoUnavailableException::class);

        app(ReplicadoService::class)->rows('SELECT 1 AS total');
    }

    public function test_ctn_034_escrita_dependente_falha_fechada_sem_registro_em_branco(): void
    {
        ReplicadoStubs::mode('unavailable');

        try {
            $data = Student::getFromReplicadoByCodpes('9900001');
            Student::updateOrCreate(['codpes' => '9900001'], (array) $data);
            $this->fail('A indisponibilidade do Replicado deveria impedir a escrita dependente.');
        } catch (ReplicadoUnavailableException $exception) {
            $this->assertStringContainsString('indispon', strtolower($exception->getMessage()));
        }

        $this->assertDatabaseMissing('students', ['codpes' => '9900001']);
    }

    public function test_ctn_034_cache_negativo_curto_evita_nova_conexao_e_recupera(): void
    {
        ReplicadoStubs::mode('unavailable');
        $service = app(ReplicadoService::class);

        $primeiro = $service->fetchAll('SELECT 1 AS total', [], 'ctn-034-cache');
        $this->assertTrue($primeiro->isUnavailable());

        // Fonte já voltou, mas a janela de cache negativo/circuit breaker responde
        // indisponível sem tocar novamente no Replicado.
        ReplicadoStubs::mode('ok');
        $segundo = $service->fetchAll('SELECT 1 AS total', [], 'ctn-034-cache');
        $this->assertTrue($segundo->isUnavailable());

        // Encerrada a janela, o adaptador volta a consultar e a semântica de vazio
        // tipado reaparece (não é indisponibilidade).
        Cache::flush();
        $terceiro = $service->fetchAll('SELECT 1 AS total', [], 'ctn-034-cache');
        $this->assertFalse($terceiro->isUnavailable());
        $this->assertTrue($terceiro->isOk());
    }

    public function test_ctn_036_falha_do_replicado_em_escrita_nao_deixa_transacao_aberta(): void
    {
        $env = $this->seedEnvironment();

        $alvo = $this->createStudent(['codpes' => '55667799', 'nompes' => 'Aluno Falha Replicado']);
        $this->createSchoolRecord($alvo, $env['term']);

        $baseline = DB::transactionLevel();

        ReplicadoStubs::mode('unavailable');
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($env['secretaria'])->from('/selections')
                ->post('/selections/selectunenrolled', [
                    'school_class_id' => $env['class_mat']->id,
                    'codpes' => '55667799',
                ]);

            $this->fail('A indisponibilidade do Replicado deveria interromper a escrita.');
        } catch (ReplicadoUnavailableException $exception) {
            $this->assertStringContainsString('indispon', strtolower($exception->getMessage()));
        }

        $this->assertSame(
            $baseline,
            DB::transactionLevel(),
            'A transação de escrita não pode permanecer aberta após a falha do Replicado.'
        );
        $this->assertDatabaseMissing('enrollments', [
            'student_id' => $alvo->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
        $this->assertDatabaseMissing('selections', [
            'student_id' => $alvo->id,
            'school_class_id' => $env['class_mat']->id,
        ]);
    }

    public function test_queda_do_replicado_nao_revoga_papeis_existentes(): void
    {
        $user = User::factory()->create([
            'name' => 'Docente Estavel',
            'email' => 'docente.estavel@ime.usp.br',
            'codpes' => '7700001',
        ]);
        $user->assignRole('Docente');

        ReplicadoStubs::mode('unavailable');

        $user->name = 'Docente Estavel Atualizado';
        $user->save();

        $this->assertTrue($user->fresh()->hasRole('Docente'));
        $this->assertFalse($user->fresh()->hasRole('Aluno'));
    }

    public function test_vinculo_ativo_mais_recente_vence_o_encerrado(): void
    {
        ReplicadoStubs::rule('VINCULOPESSOAUSP', [
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => '01/01/2020', 'tipfnc' => null, 'dtainivin' => '01/01/2010'],
            ['tipvin' => 'SERVIDOR', 'dtafimvin' => null, 'tipfnc' => 'Docente', 'dtainivin' => '01/01/2024'],
        ]);

        $user = User::factory()->create([
            'name' => 'Ex Aluno Docente',
            'email' => 'ex.aluno.docente@ime.usp.br',
            'codpes' => '7700002',
        ]);

        $this->assertTrue($user->fresh()->hasRole('Docente'));
        $this->assertFalse($user->fresh()->hasRole('Aluno'));
    }

    public function test_matricula_restabelecida_ativa_vence_vinculo_encerrado_mais_novo(): void
    {
        ReplicadoStubs::rule('VINCULOPESSOAUSP', [
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => '01/01/2025', 'tipfnc' => null, 'dtainivin' => '01/01/2024'],
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => null, 'tipfnc' => null, 'dtainivin' => '01/01/2021'],
        ]);

        $user = User::factory()->create([
            'name' => 'Aluno Restabelecido',
            'email' => 'aluno.restabelecido@ime.usp.br',
            'codpes' => '7700003',
        ]);

        $this->assertTrue($user->fresh()->hasRole('Aluno'));
        $this->assertFalse($user->fresh()->hasRole('Docente'));
    }

    public function test_nome_social_tem_prioridade_na_exibicao_e_no_registro(): void
    {
        ReplicadoStubs::rule('FROM PESSOA AS P, EMAILPESSOA', [[
            'codpes' => '7700004',
            'nompes' => 'Nome Civil',
            'nome_social' => 'Nome Social',
            'codema' => 'social@ime.usp.br',
        ]]);

        $student = Student::updateOrCreate(
            ['codpes' => '7700004'],
            Student::getFromReplicadoByCodpes('7700004')
        );

        $this->assertSame('Nome Social', $student->nome_social);
        $this->assertSame('Nome Social', $student->nome_exibicao);
        $this->assertDatabaseHas('students', ['codpes' => '7700004', 'nome_social' => 'Nome Social']);
    }
}
