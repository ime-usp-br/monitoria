<?php

namespace Tests\Feature\UI;

use App\Http\Requests\StoreInstructorEvaluationRequest;
use App\Http\Requests\StoreSelfEvaluationRequest;
use App\Http\Requests\UpdateInstructorEvaluationRequest;
use App\Http\Requests\UpdateSelfEvaluationRequest;
use App\Models\User;
use App\Support\CalendarWindow;
use Tests\Feature\Scenario\ScenarioTestCase;

class FormFeedbackTest extends ScenarioTestCase
{
    public function test_erro_de_validacao_exibe_mensagem_real_do_campo(): void
    {
        $admin = $this->admin();
        $target = $this->createUser('Aluno');

        $this->actingAs($admin)
            ->from(route('users.edit', $target))
            ->patch(route('users.update', $target), [
                'name' => '',
                'email' => 'email-invalido',
                'roles' => [],
            ])
            ->assertSessionHasErrors(['name', 'email', 'roles']);

        $this->get(route('users.edit', $target))
            ->assertOk()
            ->assertSee('O campo nome é obrigatório.')
            ->assertSee('O campo e-mail deve conter um e-mail válido.')
            ->assertSee('aria-invalid="true" aria-describedby="name-error"', false)
            ->assertSee('aria-invalid="true" aria-describedby="email-error"', false)
            ->assertSee('aria-invalid="true" aria-describedby="roles-error"', false)
            ->assertSee('id="name-error"', false)
            ->assertSee('id="email-error"', false)
            ->assertSee('id="roles-error"', false)
            ->assertDontSee('* Campo obrigatório.');
    }

    public function test_dois_campos_invalidos_renderizam_dois_erros_associados(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->from(route('schoolterms.create'))
            ->post(route('schoolterms.store'), [
                'year' => '',
                'period' => '',
            ])
            ->assertSessionHasErrors(['year', 'period']);

        $this->get(route('schoolterms.create'))
            ->assertOk()
            ->assertSee('O campo ano é obrigatório.')
            ->assertSee('O campo período é obrigatório.')
            ->assertSee('aria-invalid="true" aria-describedby="year-error"', false)
            ->assertSee('aria-invalid="true" aria-describedby="period-error"', false)
            ->assertSee('id="year-error"', false)
            ->assertSee('id="period-error"', false);
    }

    /**
     * CTN-032 — a ação "Cadastrar" de período letivo só aparece para quem tem
     * `criar periodo letivo`; visualizar não basta.
     */
    public function test_ctn_032_acao_cadastrar_de_periodo_so_aparece_com_permissao(): void
    {
        $docente = $this->docente();

        $this->actingAs($docente)
            ->get(route('schoolterms.index'))
            ->assertOk()
            ->assertDontSee(route('schoolterms.create'), false);

        $secretaria = $this->secretaria();

        $this->actingAs($secretaria)
            ->get(route('schoolterms.index'))
            ->assertOk()
            ->assertSee(route('schoolterms.create'), false);
    }

    /**
     * CTN-032 — múltiplos erros são apresentados por campo, cada um associado
     * ao seu input por `aria-describedby`/`id` estável.
     */
    public function test_ctn_032_multiplos_erros_sao_associados_a_cada_campo(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->from(route('schoolterms.create'))
            ->post(route('schoolterms.store'), [
                'year' => '',
                'period' => '',
                'status' => '',
            ])
            ->assertSessionHasErrors(['year', 'period', 'status']);

        $this->get(route('schoolterms.create'))
            ->assertOk()
            ->assertSee('O campo ano é obrigatório.')
            ->assertSee('O campo período é obrigatório.')
            ->assertSee('O campo estado é obrigatório.')
            ->assertSee('aria-invalid="true" aria-describedby="year-error"', false)
            ->assertSee('aria-invalid="true" aria-describedby="period-error"', false)
            ->assertSee('aria-invalid="true" aria-describedby="status-error"', false)
            ->assertSee('id="year-error"', false)
            ->assertSee('id="period-error"', false)
            ->assertSee('id="status-error"', false);
    }

    public function test_acoes_irreversiveis_exigem_confirmacao(): void
    {
        $partial = (string) file_get_contents(resource_path('views/partials/deleteConfirm.blade.php'));
        $this->assertStringContainsString("@method('DELETE')", $partial);
        $this->assertStringContainsString('Cancelar', $partial);
        $this->assertStringContainsString('Serão verificados os seguintes vínculos', $partial);

        $enrollments = (string) file_get_contents(resource_path('views/enrollments/index.blade.php'));
        $selections = (string) file_get_contents(resource_path('views/selections/enrollments.blade.php'));
        $requisitions = (string) file_get_contents(resource_path('views/requisitions/index.blade.php'));

        foreach ([$enrollments, $selections, $requisitions] as $view) {
            $this->assertMatchesRegularExpression(
                '/data-confirm="[^"]+"/',
                $view,
                'Ação irreversível sem confirmação explícita.'
            );
            $this->assertStringNotContainsString(
                'onsubmit="return confirm(',
                $view,
                'Confirmação inline mantém a trava de envio ativa após recusa.'
            );
        }

        $script = (string) file_get_contents(resource_path('js/page-utils.js'));

        $this->assertStringContainsString("data('confirm')", $script);
        $this->assertStringContainsString('resetSubmitState', $script);

        $confirmPosition = strpos($script, "data('confirm')");
        $lockPosition = strpos($script, "data('submitting', true)");

        $this->assertNotFalse($confirmPosition);
        $this->assertNotFalse($lockPosition);
        $this->assertLessThan(
            $lockPosition,
            $confirmPosition,
            'A confirmação deve ser avaliada antes da trava de envio.'
        );
    }

    public function test_datas_sao_exibidas_em_d_m_y_com_fuso(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['docente'])
            ->get(route('requisitions.index'))
            ->assertOk()
            ->assertSee(CalendarWindow::formatDateTime($env['requisition']->created_at))
            ->assertDontSee($env['requisition']->created_at->toDateTimeString());
    }

    public function test_atualizacao_de_usuario_exibe_salvo_com_sucesso(): void
    {
        $admin = $this->admin();
        $target = $this->createUser('Aluno');

        $response = $this->actingAs($admin)
            ->patch(route('users.update', $target), [
                'name' => 'Nome Atualizado',
                'email' => 'atualizado@example.com',
                'roles' => ['Aluno'],
            ]);

        $response->assertRedirect('/users');
        $response->assertSessionHas('alert-success', 'Usuário atualizado com sucesso.');

        $this->get('/users')
            ->assertOk()
            ->assertSee('Usuário atualizado com sucesso.');
    }

    public function test_comentarios_de_avaliacao_usam_o_mesmo_teto_no_servidor(): void
    {
        $max = (int) config('monitoria.forms.comments_max');

        $this->assertSame(1000, $max);

        $rules = [
            (new StoreInstructorEvaluationRequest)->rules()['comments'],
            (new UpdateInstructorEvaluationRequest)->rules()['comments'],
            (new StoreSelfEvaluationRequest)->rules()['comments'],
            (new UpdateSelfEvaluationRequest)->rules()['comments'],
        ];

        foreach ($rules as $rule) {
            $this->assertSame('sometimes|max:'.$max, $rule);
        }
    }

    public function test_limites_e_formatos_estao_visiveis_nas_views(): void
    {
        $instructorForm = file_get_contents(resource_path('views/instructorevaluations/partials/form.blade.php'));
        $selfForm = file_get_contents(resource_path('views/selfevaluations/partials/form.blade.php'));
        $schoolTermForm = file_get_contents(resource_path('views/schoolterms/partials/form.blade.php'));

        foreach ([$instructorForm, $selfForm] as $form) {
            $this->assertStringContainsString('maxlength="1000"', $form);
            $this->assertStringContainsString('1000 caracteres', $form);
        }

        $this->assertStringContainsString('PDF (até 1 MB)', $schoolTermForm);
        $this->assertStringContainsString('placeholder="dd/mm/aaaa"', $schoolTermForm);
        $this->assertStringContainsString('accept="application/pdf"', $schoolTermForm);
    }

    public function test_formulario_de_relatorio_tem_periodo_id(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/reports')
            ->assertOk()
            ->assertSee('id="periodoId"', false);
    }

    public function test_js_tem_trava_de_duplo_clique_aviso_de_saida_e_erro_ajax(): void
    {
        $script = file_get_contents(resource_path('js/page-utils.js'));

        $this->assertStringContainsString("data('submitting')", $script);
        $this->assertStringContainsString('beforeunload', $script);
        $this->assertStringContainsString('showPollingError', $script);
        $this->assertStringContainsString('timeout: 10000', $script);
        $this->assertStringContainsString("closest('form')", $script);
        $this->assertStringContainsString('global-loading', $script);
        $this->assertStringContainsString('2000', $script);

        $parent = (string) file_get_contents(resource_path('views/parent.blade.php'));
        $this->assertStringContainsString('id="global-loading"', $parent);
        $this->assertStringContainsString('role="status"', $parent);
        $this->assertStringContainsString('aria-live="polite"', $parent);
    }

    public function test_modal_acessivel_devolve_foco_ao_acionador(): void
    {
        $partial = (string) file_get_contents(resource_path('views/partials/modal.blade.php'));
        $script = (string) file_get_contents(resource_path('js/app-legacy.js'));

        $this->assertStringContainsString('tabindex="-1"', $partial);
        $this->assertStringContainsString('aria-labelledby', $partial);
        $this->assertStringContainsString('aria-modal="true"', $partial);

        $this->assertStringContainsString("'hidden.bs.modal'", $script);
        $this->assertStringContainsString("'show.bs.modal'", $script);
        $this->assertStringContainsString('returnFocus', $script);
        $this->assertStringContainsString('trigger.focus()', $script);
    }

    public function test_usuario_atualizado_preserva_papel(): void
    {
        $admin = $this->admin();
        $target = $this->createUser('Aluno');

        $this->actingAs($admin)->patch(route('users.update', $target), [
            'name' => 'Nome Preservado',
            'email' => 'preservado@example.com',
            'roles' => ['Aluno'],
        ])->assertRedirect('/users');

        $this->assertInstanceOf(User::class, $target->fresh());
        $this->assertTrue($target->fresh()->hasRole('Aluno'));
    }
}
