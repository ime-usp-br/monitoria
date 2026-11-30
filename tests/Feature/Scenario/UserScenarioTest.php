<?php

namespace Tests\Feature\Scenario;

use App\Models\Instructor;
use App\Models\Student;
use App\Models\User;
use Tests\TestHelpers\ReplicadoStubs;

class UserScenarioTest extends ScenarioTestCase
{
    public function test_cen_user_001_index_exige_permissao_editar_usuario()
    {
        $semPermissao = $this->createUser('');

        $this->actingAs($semPermissao)->get('/users')->assertForbidden();
    }

    public function test_cen_user_002_index_ordena_papeis_especiais_primeiro()
    {
        $admin = $this->admin();
        $this->secretaria();
        $this->membroComissao();
        $this->presidente();
        $this->vicePresidente();
        $this->createUser('Docente');
        $this->createUser('Aluno');
        $this->createUser('');

        $resp = $this->actingAs($admin)->get('/users');
        $resp->assertOk();

        $usuarios = $resp->viewData('usuarios');
        $names = $usuarios->pluck('name')->all();

        // usuários com papéis especiais devem aparecer antes dos demais
        $specials = ['Administrador', 'Secretaria', 'Membro Comissão', 'Presidente de Comissão', 'Vice Presidente de Comissão'];

        $specialNames = [];
        $otherNames = [];
        foreach ($usuarios as $u) {
            $hasSpecial = $u->roles->pluck('name')->intersect($specials)->isNotEmpty();
            if ($hasSpecial) {
                $specialNames[] = $u->name;
            } else {
                $otherNames[] = $u->name;
            }
        }

        foreach ($specialNames as $sn) {
            $this->assertContains($sn, $names);
        }
        foreach ($otherNames as $on) {
            $this->assertContains($on, $names);
        }
        // índice do primeiro não-especial é maior que o índice do último especial
        $lastSpecialIndex = 0;
        foreach ($specialNames as $sn) {
            $lastSpecialIndex = max($lastSpecialIndex, array_search($sn, $names));
        }
        $firstOtherIndex = PHP_INT_MAX;
        foreach ($otherNames as $on) {
            $firstOtherIndex = min($firstOtherIndex, array_search($on, $names));
        }
        $this->assertLessThan($firstOtherIndex, $lastSpecialIndex);
    }

    public function test_cen_user_003_update_desanexa_todos_os_papeis_e_atribui_os_selecionados()
    {
        $admin = $this->admin();
        $target = $this->createUser('Docente');
        $target->assignRole('Aluno');

        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => 'Novo Nome',
            'email' => $target->email,
            'roles' => ['Secretaria'],
        ])->assertRedirect('/users');

        $target->refresh();
        $this->assertTrue($target->hasRole('Secretaria'));
        $this->assertFalse($target->hasRole('Docente'));
        $this->assertFalse($target->hasRole('Aluno'));
        $this->assertSame('Novo Nome', $target->name);
    }

    public function test_cen_user_004_validacao_do_user_request()
    {
        $admin = $this->admin();
        $target = $this->createUser('Docente');
        $outro = $this->createUser('Aluno');

        // email duplicado de outro usuário sem respeitar o id atual
        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => 'Nome',
            'email' => $outro->email,
            'roles' => ['Docente'],
        ])->assertSessionHasErrors('email');

        // roles vazio
        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => 'Nome',
            'email' => $target->email,
            'roles' => [],
        ])->assertSessionHasErrors('roles');
    }

    public function test_cen_user_005_search_filtra_por_nome_codpes_e_papeis()
    {
        $admin = $this->admin();
        $docente = $this->docente(['name' => 'Fulano Docente']);
        $aluno = $this->aluno(['name' => 'Ciclano Aluno']);
        $this->createUser('', ['name' => 'Beltrano Monitor']);

        // por nome
        $resp = $this->actingAs($admin)->get('/users/search?name=Fulano&codpes=');
        $resp->assertOk();
        $ids = $resp->viewData('usuarios')->pluck('id')->all();
        $this->assertContains($docente->id, $ids);
        $this->assertNotContains($aluno->id, $ids);

        // por codpes (belongs to docente)
        $resp = $this->actingAs($admin)->get('/users/search?name=&codpes='.$docente->codpes);
        $resp->assertOk();
        $ids = $resp->viewData('usuarios')->pluck('id')->all();
        $this->assertContains($docente->id, $ids);
        $this->assertNotContains($aluno->id, $ids);

        // por papel
        $resp = $this->actingAs($admin)->get('/users/search?name=&codpes=&roles[]=Aluno');
        $resp->assertOk();
        $ids = $resp->viewData('usuarios')->pluck('id')->all();
        $this->assertContains($aluno->id, $ids);
        $this->assertNotContains($docente->id, $ids);
    }

    public function test_cen_user_006_loginas_renderiza_a_view_auxiliar()
    {
        $admin = $this->admin();

        $resp = $this->actingAs($admin)->get('/users/loginas');
        $resp->assertOk();
    }

    public function test_cen_user_007_metodos_remanescentes_foram_removidos()
    {
        foreach (['users.create', 'users.store', 'users.show', 'users.destroy'] as $route) {
            $this->assertFalse(\Illuminate\Support\Facades\Route::has($route), "Rota {$route} deveria ter sido removida.");
        }

        $admin = $this->admin();
        $target = $this->createUser('Aluno');

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    public function test_cen_user_008_save_sincroniza_papeis_aluno_docente_pelos_vinculos()
    {
        // vincular codpes de um novo usuário com vínculo de Aluno no Replicado
        ReplicadoStubs::rule('VINCULOPESSOAUSP', [['tipvin' => 'ALUNOGR', 'dtafimvin' => null, 'tipfnc' => null]]);

        $codpes = '12345678';
        $user = User::factory()->create(['name' => 'Novo Aluno', 'email' => 'novo@ime.usp.br', 'codpes' => $codpes]);

        $this->assertTrue($user->fresh()->hasRole('Aluno'));
    }

    public function test_cen_user_009_log_as_administrator_concede_administrador_automaticamente()
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '987654321');

        $codpes = '987654321';
        $user = User::factory()->create(['name' => 'Adm Automatico', 'email' => 'adm@ime.usp.br', 'codpes' => $codpes]);

        $this->assertTrue($user->fresh()->hasRole('Administrador'));
    }

    public function test_cen_user_009b_log_as_administrator_nao_aceita_substring_de_codpes()
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '1234567,7654321');

        $user = User::factory()->create([
            'name' => 'Substring Indevida',
            'email' => 'substring@ime.usp.br',
            'codpes' => '2345',
        ]);

        $this->assertFalse($user->fresh()->hasRole('Administrador'));
    }

    public function test_cen_user_009c_log_as_administrator_revoga_quando_codpes_sai_da_lista()
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '987654322');

        $user = User::factory()->create([
            'name' => 'Adm Revogavel',
            'email' => 'adm.revogavel@ime.usp.br',
            'codpes' => '987654322',
        ]);

        $this->assertTrue($user->fresh()->hasRole('Administrador'));

        $this->setEnv('LOG_AS_ADMINISTRATOR', '');

        $user->name = 'Adm Revogado';
        $user->save();

        $this->assertFalse($user->fresh()->hasRole('Administrador'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.roles_changed',
            'entity_type' => User::class,
            'entity_id' => $user->id,
        ]);
    }

    public function test_cen_user_011_secretaria_nao_pode_atribuir_administrador()
    {
        $secretaria = $this->secretaria();
        $target = $this->createUser('Docente');

        $this->actingAs($secretaria)->put('/users/'.$target->id, [
            'name' => $target->name,
            'email' => $target->email,
            'roles' => ['Administrador'],
        ])->assertForbidden();

        $target->refresh();
        $this->assertFalse($target->hasRole('Administrador'));
        $this->assertTrue($target->hasRole('Docente'));
    }

    public function test_cen_user_012_secretaria_nao_pode_alterar_administrador_existente()
    {
        $secretaria = $this->secretaria();
        $admin = $this->admin();

        $this->actingAs($secretaria)->put('/users/'.$admin->id, [
            'name' => $admin->name,
            'email' => $admin->email,
            'roles' => ['Docente'],
        ])->assertForbidden();

        $this->assertTrue($admin->fresh()->hasRole('Administrador'));
        $this->assertFalse($admin->fresh()->hasRole('Docente'));
    }

    public function test_cen_user_013_ui_nao_concede_administrador_fora_do_ambiente()
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '');

        $admin = $this->admin();
        $target = $this->createUser('Docente');

        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => $target->name,
            'email' => $target->email,
            'roles' => ['Administrador', 'Docente'],
        ])->assertRedirect('/users');

        $this->assertFalse($target->fresh()->hasRole('Administrador'));
        $this->assertTrue($target->fresh()->hasRole('Docente'));
    }

    public function test_cen_user_013b_administrador_derivado_do_ambiente_e_aplicado_pela_ui()
    {
        $admin = $this->admin();
        $target = $this->createUser('Docente');
        $this->setEnv('LOG_AS_ADMINISTRATOR', (string) $target->codpes);

        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => $target->name,
            'email' => $target->email,
            'roles' => ['Docente'],
        ])->assertRedirect('/users');

        $this->assertTrue($target->fresh()->hasRole('Administrador'));
        $this->assertTrue($target->fresh()->hasRole('Docente'));
    }

    public function test_ctn_023_uniao_de_vinculos_ativos_e_administrador_do_ambiente()
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '');

        ReplicadoStubs::rule('VINCULOPESSOAUSP', [
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => null, 'tipfnc' => null, 'dtainivin' => '01/01/2019'],
            ['tipvin' => 'SERVIDOR', 'dtafimvin' => null, 'tipfnc' => 'Docente', 'dtainivin' => '01/01/2024'],
        ]);

        $user = User::factory()->create([
            'name' => 'Dois Vinculos Ativos',
            'email' => 'dois.vinculos@ime.usp.br',
            'codpes' => '55550001',
        ]);

        // Papel Administrador presente, mas ausente do ambiente: deve ser revogado.
        $user->assignRole('Administrador');
        $this->assertTrue($user->fresh()->hasRole('Administrador'));

        $user->syncVinculoRoles();
        $user->syncAdministratorRole();
        $user->refresh();

        $this->assertTrue($user->hasRole('Aluno'));
        $this->assertTrue($user->hasRole('Docente'));
        $this->assertFalse($user->hasRole('Administrador'));
    }

    public function test_ctn_023_uniao_ignora_vinculo_encerrado_e_mantem_apenas_o_ativo(): void
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '');

        ReplicadoStubs::rule('VINCULOPESSOAUSP', [
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => '31/12/2020', 'tipfnc' => null, 'dtainivin' => '01/01/2015'],
            ['tipvin' => 'SERVIDOR', 'dtafimvin' => null, 'tipfnc' => 'Docente', 'dtainivin' => '01/01/2024'],
        ]);

        $user = User::withoutAutomaticRoleSync(fn () => User::factory()->create([
            'name' => 'Vinculo Ativo E Encerrado',
            'email' => 'ativo.encerrado@ime.usp.br',
            'codpes' => '55550002',
        ]));

        $user->syncVinculoRoles();
        $user->refresh();

        $this->assertTrue($user->hasRole('Docente'));
        $this->assertFalse($user->hasRole('Aluno'));
    }

    public function test_ctn_023_somente_vinculos_encerrados_revogam_papeis(): void
    {
        $this->setEnv('LOG_AS_ADMINISTRATOR', '');

        ReplicadoStubs::rule('VINCULOPESSOAUSP', [
            ['tipvin' => 'ALUNOGR', 'dtafimvin' => '31/12/2019', 'tipfnc' => null, 'dtainivin' => '01/01/2010'],
            ['tipvin' => 'SERVIDOR', 'dtafimvin' => '31/12/2020', 'tipfnc' => 'Docente', 'dtainivin' => '01/01/2011'],
        ]);

        $user = User::withoutAutomaticRoleSync(fn () => User::factory()->create([
            'name' => 'Somente Vinculos Encerrados',
            'email' => 'encerrados@ime.usp.br',
            'codpes' => '55550003',
        ]));

        $user->assignRole('Aluno');
        $user->assignRole('Docente');

        $user->syncVinculoRoles();
        $user->refresh();

        $this->assertFalse($user->hasRole('Aluno'));
        $this->assertFalse($user->hasRole('Docente'));
    }

    public function test_cen_user_014_user_request_rejeita_papel_inexistente()
    {
        $admin = $this->admin();
        $target = $this->createUser('Docente');

        $this->actingAs($admin)->put('/users/'.$target->id, [
            'name' => $target->name,
            'email' => $target->email,
            'roles' => ['PapelInexistente'],
        ])->assertSessionHasErrors('roles.0');
    }

    public function test_cen_user_010_login_cria_student_e_instructor_correspondente()
    {
        // Aluno sem registro Student
        $aluno = $this->createUser('Aluno', ['codpes' => '11111111', 'name' => 'Aluno Novo']);
        Student::where('codpes', '11111111')->delete();

        $this->actingAs($aluno)->get('/');
        $this->assertDatabaseHas('students', ['codpes' => '11111111']);

        // Docente sem registro Instructor
        $instructor = $this->createInstructor(['codpes' => '22222222']);
        Instructor::where('codpes', '22222222')->delete();
        $docente = $this->createUser('Docente', ['codpes' => '22222222']);

        $this->actingAs($docente)->get('/');
        $this->assertDatabaseHas('instructors', ['codpes' => '22222222']);
    }
}
