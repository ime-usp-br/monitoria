<?php

namespace Tests\Feature\Security;

use App\Models\SchoolClass;
use Tests\Feature\Scenario\ScenarioTestCase;

class LatexInjectionTest extends ScenarioTestCase
{
    public function test_payloads_de_injecao_sao_neutralizados_nos_templates_do_atestado()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $selection->student->nompes = 'Aluno \\input{/etc/passwd} 100% & $x$';
        $selection->student->save();

        $selection->schoolclass->nomdis = 'Curso \\write18{id} & Teste';
        $selection->schoolclass->save();

        foreach (['certificates.completed', 'certificates.ongoing'] as $view) {
            $latex = view($view, ['selection' => $selection->fresh()])->render();

            $this->assertStringNotContainsString('\\input{/etc/passwd}', $latex);
            $this->assertStringNotContainsString('\\write18{id}', $latex);
            $this->assertStringContainsString('\\textbackslash{}input', $latex);
            $this->assertStringContainsString('\\textbackslash{}write18', $latex);
        }
    }

    public function test_metadados_inseguros_sao_rejeitados_pela_allowlist()
    {
        $env = $this->seedEnvironment();
        $selection = $this->createSelection(['enrollment_id' => $env['enrollment']->id]);

        $selection->schoolclass->nomdis = 'Curso \\input{/etc/passwd}';
        $selection->schoolclass->save();

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(\App\Services\CertificateService::class)->assertEligible($selection->fresh());
    }
}
