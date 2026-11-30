<?php

namespace Tests\Feature\Security;

use App\Models\MailTemplate;
use Tests\Feature\Scenario\ScenarioTestCase;

class MailTemplateAuditCommandTest extends ScenarioTestCase
{
    public function test_auditoria_aprova_template_valido(): void
    {
        MailTemplate::create([
            'name' => 'Template válido',
            'description' => 'Template válido',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Manual',
            'active' => true,
            'subject' => 'Turma {{ $schoolclass->coddis }}',
            'body' => '<p>Olá {{ $student->nompes }}</p>',
        ]);

        $this->artisan('mailtemplates:audit')
            ->expectsOutputToContain('Todos os templates passaram')
            ->assertExitCode(0);
    }

    public function test_auditoria_reprova_template_com_php(): void
    {
        MailTemplate::create([
            'name' => 'Template inseguro',
            'description' => 'Template com PHP',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'Manual',
            'active' => true,
            'subject' => 'Teste',
            'body' => '@php system("id"); @endphp',
        ]);

        $this->artisan('mailtemplates:audit')
            ->expectsOutputToContain('template(s) com problema')
            ->assertExitCode(1);
    }

    public function test_auditoria_reprova_configuracao_fora_do_catalogo(): void
    {
        MailTemplate::create([
            'name' => 'Template frequência inválida',
            'description' => 'Frequência fora do catálogo',
            'mail_class' => 'NotifySelectStudent',
            'sending_frequency' => 'A cada minuto',
            'active' => false,
            'subject' => 'Teste',
            'body' => '<p>Corpo</p>',
        ]);

        $this->artisan('mailtemplates:audit')
            ->expectsOutputToContain('sending_frequency fora do catálogo')
            ->assertExitCode(1);

        MailTemplate::query()->delete();

        MailTemplate::create([
            'name' => 'Template classe inválida',
            'description' => 'Classe fora do catálogo',
            'mail_class' => 'NotifyUnknownPurpose',
            'sending_frequency' => 'Manual',
            'active' => false,
            'subject' => 'Teste',
            'body' => '<p>Corpo</p>',
        ]);

        $this->artisan('mailtemplates:audit')
            ->expectsOutputToContain('mail_class fora do catálogo')
            ->assertExitCode(1);
    }
}
