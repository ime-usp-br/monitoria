<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\QueryException;

class UniqueCodpesTest extends ScenarioTestCase
{
    public function test_mesmo_codpes_atualiza_nome_em_vez_de_duplicar(): void
    {
        Student::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Nome Antigo', 'codema' => 'antigo@ime.usp.br']);
        Student::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Nome Novo', 'nome_social' => 'Social Novo', 'codema' => 'novo@ime.usp.br']);

        $this->assertSame(1, Student::where('codpes', '8800001')->count());
        $this->assertSame('Nome Novo', Student::where('codpes', '8800001')->first()->nompes);

        Instructor::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Docente Antigo', 'codema' => 'docente@ime.usp.br', 'department_id' => $this->department('MAC')->id]);
        Instructor::updateOrCreate(['codpes' => '8800001'], ['nompes' => 'Docente Novo', 'codema' => 'docente@ime.usp.br', 'department_id' => $this->department('MAC')->id]);

        $this->assertSame(1, Instructor::where('codpes', '8800001')->count());
        $this->assertSame('Docente Novo', Instructor::where('codpes', '8800001')->first()->nompes);
    }

    public function test_banco_rejeita_codpes_duplicado(): void
    {
        Student::create(['codpes' => '8800002', 'nompes' => 'Primeiro', 'codema' => 'primeiro@ime.usp.br']);

        $this->expectException(QueryException::class);

        Student::create(['codpes' => '8800002', 'nompes' => 'Segundo', 'codema' => 'segundo@ime.usp.br']);
    }

    public function test_users_tambem_tem_codpes_unico(): void
    {
        User::factory()->create(['name' => 'Usuario A', 'email' => 'a@ime.usp.br', 'codpes' => '8800003']);

        $this->expectException(QueryException::class);

        User::factory()->create(['name' => 'Usuario B', 'email' => 'b@ime.usp.br', 'codpes' => '8800003']);
    }
}
