<?php

namespace Tests\Feature\Scenario;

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
}
