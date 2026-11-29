<?php

namespace Tests\Feature\Scenario;

use App\Models\Student;
use App\Models\User;
use Tests\TestHelpers\ReplicadoStubs;

class ReplicadoResilienceTest extends ScenarioTestCase
{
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
