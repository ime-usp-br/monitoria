<?php

namespace Tests\Feature\Scenario;

use App\Enums\SelectionStatus;
use App\Models\Instructor;
use App\Models\InstructorEvaluation;
use App\Models\MailOutbox;
use App\Models\Selection;
use App\Models\SelfEvaluation;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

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

    // ------------------------------------------------------------------
    // Listas operacionais alteradas pela ETP-028 (CTN-039 / FIS-001)
    // ------------------------------------------------------------------

    public function test_frequencies_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/frequencies?search=Aluno%20Credo');
        $response->assertOk();

        $selections = $response->viewData('selections');
        $this->assertInstanceOf(LengthAwarePaginator::class, $selections);
        $this->assertSame(20, $selections->perPage());
        $this->assertSame(1, $selections->total());

        $missing = $this->actingAs($env['secretaria'])->get('/frequencies?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('selections')->total());
    }

    public function test_emails_selections_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/emails/selections?search=MAC0101');
        $response->assertOk();

        $turmas = $response->viewData('turmas');
        $this->assertInstanceOf(LengthAwarePaginator::class, $turmas);
        $this->assertSame(20, $turmas->perPage());
        $this->assertSame(1, $turmas->total());

        $missing = $this->actingAs($env['secretaria'])->get('/emails/selections?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('turmas')->total());
    }

    public function test_emails_selection_confirmations_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $enrollment = $this->createEnrollment(['school_class_id' => $env['class']->id]);
        $this->createSelection([
            'enrollment_id' => $enrollment->id,
            'sitatl' => SelectionStatus::AguardandoConfirmacao->value,
        ]);

        $response = $this->actingAs($env['secretaria'])->get('/emails/selectionConfirmations?search=Aluno');
        $response->assertOk();

        $selections = $response->viewData('selections');
        $this->assertInstanceOf(LengthAwarePaginator::class, $selections);
        $this->assertSame(20, $selections->perPage());
        $this->assertSame(1, $selections->total());

        $missing = $this->actingAs($env['secretaria'])->get('/emails/selectionConfirmations?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('selections')->total());
    }

    public function test_emails_attendance_records_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $this->createFrequency(['selection_id' => $selection->id, 'month' => 6]);

        $response = $this->actingAs($env['secretaria'])->get('/emails/attendanceRecords?month=6&search=Aluno%20Credo');
        $response->assertOk();

        $frequencies = $response->viewData('frequencies');
        $this->assertInstanceOf(LengthAwarePaginator::class, $frequencies);
        $this->assertSame(20, $frequencies->perPage());
        $this->assertSame(1, $frequencies->total());

        $missing = $this->actingAs($env['secretaria'])->get('/emails/attendanceRecords?month=6&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('frequencies')->total());
    }

    public function test_emails_self_evaluations_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/emails/selfEvaluations?search=Aluno%20Credo');
        $response->assertOk();

        $selections = $response->viewData('selections');
        $this->assertInstanceOf(LengthAwarePaginator::class, $selections);
        $this->assertSame(20, $selections->perPage());
        $this->assertSame(1, $selections->total());

        $missing = $this->actingAs($env['secretaria'])->get('/emails/selfEvaluations?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('selections')->total());
    }

    public function test_emails_instructor_evaluations_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $response = $this->actingAs($env['secretaria'])->get('/emails/instructorEvaluations?search=Aluno%20Credo');
        $response->assertOk();

        $selections = $response->viewData('selections');
        $this->assertInstanceOf(LengthAwarePaginator::class, $selections);
        $this->assertSame(20, $selections->perPage());
        $this->assertSame(1, $selections->total());

        $missing = $this->actingAs($env['secretaria'])->get('/emails/instructorEvaluations?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('selections')->total());
    }

    public function test_selections_index_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/selections?search=MAC0101');
        $response->assertOk();

        $solicitacoes = $response->viewData('solicitacoes');
        $this->assertInstanceOf(LengthAwarePaginator::class, $solicitacoes);
        $this->assertSame(20, $solicitacoes->perPage());
        $this->assertSame(1, $solicitacoes->total());

        $missing = $this->actingAs($env['secretaria'])->get('/selections?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('solicitacoes')->total());
    }

    public function test_instructors_index_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $alvo = $this->createInstructor(['nompes' => 'Docente Buscavel Unico']);

        $response = $this->actingAs($env['secretaria'])->get('/instructors?search=Buscavel');
        $response->assertOk();

        $docentes = $response->viewData('docentes');
        $this->assertInstanceOf(LengthAwarePaginator::class, $docentes);
        $this->assertSame(20, $docentes->perPage());
        $this->assertSame(1, $docentes->total());
        $this->assertTrue($docentes->getCollection()->contains('id', $alvo->id));

        $missing = $this->actingAs($env['secretaria'])->get('/instructors?search=ZZZINEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('docentes')->total());
    }

    public function test_requisitions_index_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();

        $response = $this->actingAs($env['secretaria'])->get('/requisitions?periodoId='.$env['term']->id.'&search=MAC0101');
        $response->assertOk();

        $turmas = $response->viewData('turmas');
        $this->assertInstanceOf(LengthAwarePaginator::class, $turmas);
        $this->assertSame(20, $turmas->perPage());
        $this->assertSame(1, $turmas->total());

        $missing = $this->actingAs($env['secretaria'])->get('/requisitions?periodoId='.$env['term']->id.'&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('turmas')->total());
    }

    public function test_self_evaluations_index_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $this->createSelfEvaluation(['selection_id' => $selection->id]);

        $response = $this->actingAs($env['secretaria'])->get('/selfevaluations?periodoId='.$env['term']->id.'&search=Aluno%20Credo');
        $response->assertOk();

        $ses = $response->viewData('ses');
        $this->assertInstanceOf(LengthAwarePaginator::class, $ses);
        $this->assertSame(20, $ses->perPage());
        $this->assertSame(1, $ses->total());

        $missing = $this->actingAs($env['secretaria'])->get('/selfevaluations?periodoId='.$env['term']->id.'&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('ses')->total());
    }

    public function test_instructor_evaluations_index_pagina_e_busca_no_servidor(): void
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);
        $this->createInstructorEvaluation(['selection_id' => $selection->id]);

        $response = $this->actingAs($env['secretaria'])->get('/instructorevaluations?periodoId='.$env['term']->id.'&search=Aluno%20Credo');
        $response->assertOk();

        $ies = $response->viewData('ies');
        $this->assertInstanceOf(LengthAwarePaginator::class, $ies);
        $this->assertSame(20, $ies->perPage());
        $this->assertSame(1, $ies->total());

        $missing = $this->actingAs($env['secretaria'])->get('/instructorevaluations?periodoId='.$env['term']->id.'&search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('ies')->total());
    }

    /**
     * FIS-002: a listagem deve manter a ordenação de negócio por nome do
     * docente (`instructor.nompes`), agora aplicada no banco e não na coleção.
     */
    public function test_instructor_evaluations_mantem_ordenacao_por_nome_do_docente(): void
    {
        $env = $this->seedEnvironment();

        $docenteAAA = $this->createInstructor(['nompes' => 'Aaa Docente Ordenacao']);
        $docenteZZZ = $this->createInstructor(['nompes' => 'Zzz Docente Ordenacao']);

        $selecaoZZZ = $this->createSelection(['school_class_id' => $env['class']->id]);
        $selecaoAAA = $this->createSelection(['school_class_id' => $env['class']->id]);

        $this->createInstructorEvaluation([
            'selection_id' => $selecaoZZZ->id,
            'instructor_id' => $docenteZZZ->id,
            'instructor_name_snapshot' => 'Zzz Docente Ordenacao',
        ]);
        $this->createInstructorEvaluation([
            'selection_id' => $selecaoAAA->id,
            'instructor_id' => $docenteAAA->id,
            'instructor_name_snapshot' => 'Aaa Docente Ordenacao',
        ]);

        $response = $this->actingAs($env['secretaria'])
            ->get('/instructorevaluations?periodoId='.$env['term']->id);
        $response->assertOk();

        $ies = $response->viewData('ies');
        $this->assertSame(2, $ies->total());

        $ordem = $ies->getCollection()->pluck('instructor_id')->all();
        $this->assertSame([$docenteAAA->id, $docenteZZZ->id], $ordem);
    }

    public function test_mailoutbox_pagina_e_busca_no_servidor(): void
    {
        $admin = $this->admin();
        $this->createMailOutbox(['recipient' => 'alvo@example.com', 'idempotency_key' => 'chave-alvo']);
        $this->createMailOutbox(['recipient' => 'outro@example.com', 'idempotency_key' => 'chave-outro']);

        $response = $this->actingAs($admin)->get('/mailoutbox?search=alvo');
        $response->assertOk();

        $outbox = $response->viewData('outbox');
        $this->assertInstanceOf(LengthAwarePaginator::class, $outbox);
        $this->assertSame(50, $outbox->perPage());
        $this->assertSame(1, $outbox->total());

        $missing = $this->actingAs($admin)->get('/mailoutbox?search=INEXISTENTE');
        $missing->assertOk();
        $this->assertSame(0, $missing->viewData('outbox')->total());
    }

    /**
     * A busca acima de 255 caracteres é rejeitada pela validação do servidor.
     */
    public function test_busca_acima_do_limite_e_rejeitada_pela_validacao(): void
    {
        $env = $this->seedEnvironment();
        $longa = str_repeat('a', 300);

        $this->actingAs($env['secretaria'])
            ->from('/requisitions')
            ->get('/requisitions?periodoId='.$env['term']->id.'&search='.$longa)
            ->assertSessionHasErrors('search');

        $this->actingAs($env['secretaria'])
            ->from('/instructors')
            ->get('/instructors?search='.$longa)
            ->assertSessionHasErrors('search');
    }

    /**
     * Rota paginada nega acesso a quem não possui a permissão de listagem.
     */
    public function test_rota_paginada_nega_acesso_sem_permissao(): void
    {
        $env = $this->seedEnvironment();

        $this->actingAs($env['aluno'])
            ->get('/selections?search=MAC0101')
            ->assertForbidden();
    }

    /**
     * O número de queries da listagem não pode crescer com o volume de linhas.
     */
    public function test_listagem_de_caixa_de_saida_nao_cresce_com_o_volume(): void
    {
        $admin = $this->admin();
        $this->createMailOutbox(['recipient' => 'um@example.com', 'idempotency_key' => 'chave-1']);

        // Aquece o cache de permissões do Spatie, que é carregado uma única vez
        // e não deve ser confundido com queries por linha da listagem.
        $this->actingAs($admin)->get('/mailoutbox')->assertOk();

        $comUma = $this->countListQueries(fn () => $this->actingAs($admin)->get('/mailoutbox')->assertOk());

        for ($i = 2; $i <= 6; $i++) {
            $this->createMailOutbox([
                'recipient' => 'volume'.$i.'@example.com',
                'idempotency_key' => 'chave-'.$i,
            ]);
        }

        $comVarias = $this->countListQueries(fn () => $this->actingAs($admin)->get('/mailoutbox')->assertOk());

        $this->assertSame($comUma, $comVarias, 'A listagem paginada não pode adicionar queries por linha.');
    }

    /**
     * Lista de e-mails mantém o orçamento de queries mesmo com várias turmas.
     */
    public function test_emails_selections_nao_cresce_com_o_volume(): void
    {
        $env = $this->seedEnvironment();
        $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        // Aquece o cache de permissões do Spatie antes de medir o orçamento.
        $this->actingAs($env['secretaria'])->get('/emails/selections')->assertOk();

        $comUma = $this->countListQueries(
            fn () => $this->actingAs($env['secretaria'])->get('/emails/selections')->assertOk()
        );

        for ($i = 0; $i < 4; $i++) {
            $class = $this->createSchoolClass(['school_term_id' => $env['term']->id]);
            $enrollment = $this->createEnrollment(['school_class_id' => $class->id]);
            $this->createSelection(['enrollment_id' => $enrollment->id]);
        }

        $comVarias = $this->countListQueries(
            fn () => $this->actingAs($env['secretaria'])->get('/emails/selections')->assertOk()
        );

        $this->assertSame($comUma, $comVarias, 'As relações devem ser carregadas em lote.');
    }

    private function countListQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function createSelfEvaluation(array $attributes = []): SelfEvaluation
    {
        $selection = array_key_exists('selection_id', $attributes)
            ? Selection::find($attributes['selection_id'])
            : $this->createSelection();

        return SelfEvaluation::create(array_merge([
            'selection_id' => $selection->id,
            'student_amount' => 1,
            'homework_amount' => 1,
            'secondary_activity' => null,
            'workload' => 1,
            'workload_reason' => null,
            'comments' => null,
        ], $attributes));
    }

    private function createInstructorEvaluation(array $attributes = []): InstructorEvaluation
    {
        $selection = array_key_exists('selection_id', $attributes)
            ? Selection::find($attributes['selection_id'])
            : $this->createSelection();

        $instructorId = $attributes['instructor_id']
            ?? $selection->requisition?->instructor_id
            ?? Instructor::first()?->id;

        return InstructorEvaluation::create(array_merge([
            'selection_id' => $selection->id,
            'instructor_id' => $instructorId,
            'instructor_name_snapshot' => Instructor::find($instructorId)?->nompes ?? 'Docente Snapshot',
            'instructor_role_snapshot' => 'Professor',
            'ease_of_contact' => 0,
            'efficiency' => 0,
            'reliability' => 0,
            'overall' => 0,
            'comments' => null,
        ], $attributes));
    }

    private function createMailOutbox(array $attributes = []): MailOutbox
    {
        return MailOutbox::create(array_merge([
            'mailable' => 'App\\Mail\\TestMail',
            'recipient' => 'destinatario@example.com',
            'subject' => 'Teste',
            'payload' => '{}',
            'payload_version' => MailOutbox::PAYLOAD_VERSION,
            'idempotency_key' => 'chave-'.uniqid(),
            'status' => MailOutbox::STATUS_QUEUED,
            'attempts' => 0,
        ], $attributes));
    }
}
