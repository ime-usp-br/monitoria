<?php

namespace Tests\Feature\Scenario;

use App\Services\Reports\ReportPdfCache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

class PublicNoticeLinkTest extends ScenarioTestCase
{
    public function test_link_get_baixa_o_edital_do_semestre_sem_sessao(): void
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => '20261/edital.pdf']);
        Storage::put('20261/edital.pdf', 'conteudo do edital');

        $this->assertFalse(Route::has('schoolterms.download'));
        $this->assertTrue(Route::has('schoolterms.publicNotice'));

        $this->get(route('schoolterms.publicNotice', $term))
            ->assertOk()
            ->assertDownload('edital_monitoria_'.$term->year.'_1.pdf');
    }

    public function test_semestre_inexistente_retorna_404(): void
    {
        $this->get('/schoolterms/999999/edital')->assertNotFound();
    }

    public function test_path_adulterado_nao_permite_baixar_arquivo_privado(): void
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => '20261/edital.pdf']);
        Storage::put('20261/edital.pdf', 'conteudo do edital');
        Storage::put('20261/segredo.pdf', 'conteudo privado');

        $this->get('/schoolterms/'.$term->id.'/edital?path=20261/segredo.pdf')
            ->assertOk()
            ->assertDownload('edital_monitoria_'.$term->year.'_1.pdf');
    }

    public function test_semestre_sem_edital_retorna_404(): void
    {
        $term = $this->createOpenTerm(['public_notice_file_path' => null]);

        $this->get(route('schoolterms.publicNotice', $term))->assertNotFound();
    }

    /**
     * CTN-028 — o PDF do relatório nunca é servido como atual depois de uma
     * nova inscrição ou solicitação: a chave carrega o estado do período.
     */
    public function test_ctn_028_inscricao_ou_solicitacao_invalida_o_pdf_em_cache(): void
    {
        $env = $this->seedEnvironment();
        $termId = (int) $env['term']->id;
        $cache = app(ReportPdfCache::class);

        $cache->store($termId, 'internal', '%PDF-1.4 fotografia-inicial');
        $this->assertTrue($cache->isValid($termId, 'internal'));

        $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $env['class']->id,
        ]);

        $this->assertFalse(
            $cache->isValid($termId, 'internal'),
            'Nova inscrição deve invalidar o PDF interno em cache.'
        );

        $cache->store($termId, 'internal', '%PDF-1.4 apos-inscricao');
        $this->assertTrue($cache->isValid($termId, 'internal'));

        $this->createRequisition([
            'instructor_id' => $this->createInstructor([
                'department_id' => $env['department_mac']->id,
            ])->id,
            'school_class_id' => $env['class']->id,
        ]);

        $this->assertFalse(
            $cache->isValid($termId, 'internal'),
            'Nova solicitação deve invalidar o PDF em cache.'
        );

        $cache->store($termId, 'external', '%PDF-1.4 externo-inicial');
        $this->assertTrue($cache->isValid($termId, 'external'));

        $this->createEnrollment([
            'student_id' => $this->createStudent()->id,
            'school_class_id' => $env['class_mat']->id,
        ]);

        $this->assertFalse(
            $cache->isValid($termId, 'external'),
            'Nova inscrição deve invalidar também o PDF externo em cache.'
        );
    }
}
