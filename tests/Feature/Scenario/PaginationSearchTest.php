<?php

namespace Tests\Feature\Scenario;

use App\Models\Selection;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

class PaginationSearchTest extends ScenarioTestCase
{
    public function test_monitores_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/tutors?periodoId='.$env['term']->id.'&search=MAC0101');
        $response->assertOk();

        $selections = $response->viewData('selections');
        $this->assertInstanceOf(LengthAwarePaginator::class, $selections);
        $this->assertSame(1, $selections->total());

        $missing = $this->actingAs($env['secretaria'])->get('/tutors?periodoId='.$env['term']->id.'&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('selections')->total());
    }

    public function test_inscricoes_da_selecao_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/selections/'.$env['class']->id.'/enrollments?search=Aluno');
        $response->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $response->viewData('inscricoes'));
        $this->assertSame(1, $response->viewData('inscricoes')->total());

        $missing = $this->actingAs($env['secretaria'])->get('/selections/'.$env['class']->id.'/enrollments?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('inscricoes')->total());
    }

    public function test_ctn_015_busca_de_inscritos_da_selecao_respeita_departamento_do_membro(): void
    {
        $env = $this->seedEnvironment();

        $own = $this->actingAs($env['membro'])
            ->get('/selections/'.$env['class']->id.'/enrollments?search=Aluno');

        $own->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $own->viewData('inscricoes'));
        $this->assertSame(1, $own->viewData('inscricoes')->total());

        $this->actingAs($env['membro'])
            ->get('/selections/'.$env['class_mat']->id.'/enrollments?search=Aluno')
            ->assertForbidden();
    }

    public function test_atestados_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/certificates?periodoId='.$env['term']->id.'&search=MAC0101');
        $response->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $response->viewData('selections'));
        $this->assertSame(1, $response->viewData('selections')->total());
    }

    public function test_usuarios_pagina_e_busca_no_servidor(): void
    {
        $this->admin();
        User::factory()->create(['name' => 'Busca Exclusiva', 'codpes' => '123123']);
        User::factory()->create(['name' => 'Outro Usuario', 'codpes' => '456456']);

        $response = $this->actingAs($this->admin())->get('/users?search=Busca');
        $response->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $response->viewData('usuarios'));
        $this->assertSame(1, $response->viewData('usuarios')->total());
    }

    public function test_turmas_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/schoolclasses?periodoId='.$env['term']->id.'&search=MAC0101');
        $response->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $response->viewData('turmas'));
        $this->assertTrue($response->viewData('turmas')->getCollection()->contains('id', $env['class']->id));
        $this->assertFalse($response->viewData('turmas')->getCollection()->contains('id', $env['class_mat']->id));
    }

    public function test_inscritos_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/enrollments/showAll?periodoId='.$env['term']->id.'&search=Aluno%20Credo');
        $response->assertOk();
        $this->assertInstanceOf(LengthAwarePaginator::class, $response->viewData('alunos'));
        $this->assertSame(1, $response->viewData('alunos')->total());

        $missing = $this->actingAs($env['secretaria'])->get('/enrollments/showAll?periodoId='.$env['term']->id.'&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('alunos')->total());
    }
}
