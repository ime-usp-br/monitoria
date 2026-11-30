<?php

namespace Tests\Feature\UI;

use Tests\TestCase;

class LocaleTest extends TestCase
{
    public function test_aplicacao_usa_portugues_do_brasil(): void
    {
        $this->assertSame('pt_BR', config('app.locale'));
        $this->assertSame('pt_BR', config('app.fallback_locale'));
        $this->assertSame('pt_BR', config('app.faker_locale'));
        $this->assertSame('pt_BR', app()->getLocale());
    }

    public function test_html_declara_idioma_pt_br(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<html lang="pt-BR">', false);
    }

    public function test_traducoes_do_laravel_estao_em_portugues(): void
    {
        $this->assertStringContainsString('obrigatório', __('validation.required', ['attribute' => 'nome']));
        $this->assertStringContainsString('Credenciais inválidas', __('auth.failed'));
        $this->assertStringContainsString('Anterior', __('pagination.previous'));
        $this->assertStringContainsString('Próxima', __('pagination.next'));
    }

    public function test_mensagens_da_paridade_de_validacao_estao_em_portugues(): void
    {
        $this->assertSame(
            'O valor selecionado em preferência de horário é inválido.',
            __('validation.in', ['attribute' => __('validation.attributes.preferencia_horario')])
        );

        $this->assertStringContainsString(
            'observações',
            __('validation.max.string', [
                'attribute' => __('validation.attributes.observacoes'),
                'max' => (int) config('monitoria.forms.observacoes_max'),
            ])
        );

        $this->assertStringContainsString(
            'perfis',
            __('validation.required', ['attribute' => __('validation.attributes.roles')])
        );
    }

    public function test_pagina_404_esta_em_portugues_e_mantem_idioma(): void
    {
        $response = $this->get('/rota-que-nao-existe');

        $response->assertNotFound();
        $response->assertSee('<html lang="pt-BR">', false);
        $response->assertSee('Página não encontrada');
        $response->assertSee('Voltar para a página inicial');
    }
}
