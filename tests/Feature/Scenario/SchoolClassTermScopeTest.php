<?php

namespace Tests\Feature\Scenario;

use App\Models\Department;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use Carbon\Carbon;

class SchoolClassTermScopeTest extends ScenarioTestCase
{
    public function test_mesma_codtur_em_dois_semestres_nao_colide(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 12:00:00', 'America/Sao_Paulo'));
        $secretaria = $this->secretaria();
        $instructor = $this->createInstructor();
        $department = Department::firstOrCreate(
            ['codset' => 5000],
            ['nomabvset' => 'MAC', 'nomset' => 'Computação', 'sglund' => 'IME', 'nomund' => 'IME']
        );

        $andamento = $this->createOpenTerm();
        $preparacao = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => 'Em Preparação',
        ]));

        $existing = $this->createSchoolClass([
            'school_term_id' => $andamento->id,
            'department_id' => $department->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
            'instructors' => [$instructor->id],
        ]);

        $this->actingAs($secretaria)->from('/schoolclasses')->post('/schoolclasses', [
            'periodoId' => $preparacao->id,
            'department_id' => $department->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
            'nomdis' => 'Introdução à Computação',
            'tiptur' => 'Teoria',
            'dtainitur' => '01/08/2027',
            'dtafimtur' => '15/12/2027',
            'horarios' => [
                ['diasmnocp' => 'seg', 'horent' => '08:00', 'horsai' => '10:00'],
            ],
            'instrutores' => [
                ['codpes' => '2000'],
            ],
        ])->assertRedirect('/schoolclasses');

        $classes = SchoolClass::where('codtur', '2026101')->where('coddis', 'MAC0110')->get();

        $this->assertCount(2, $classes);
        $this->assertTrue($classes->contains('school_term_id', $andamento->id));
        $this->assertTrue($classes->contains('school_term_id', $preparacao->id));
        $this->assertSame($andamento->id, $existing->fresh()->school_term_id);
    }

    public function test_busca_de_turma_respeita_o_periodo_informado(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 12:00:00', 'America/Sao_Paulo'));
        $secretaria = $this->secretaria();
        $andamento = $this->createOpenTerm();
        $preparacao = SchoolTerm::create(array_merge($this->openTermAttributes(), [
            'year' => (int) now()->format('Y') + 1,
            'period' => '2° Semestre',
            'status' => 'Em Preparação',
        ]));

        $classAndamento = $this->createSchoolClass([
            'school_term_id' => $andamento->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
        ]);
        $classPreparacao = $this->createSchoolClass([
            'school_term_id' => $preparacao->id,
            'codtur' => '2026101',
            'coddis' => 'MAC0110',
        ]);

        $resp = $this->actingAs($secretaria)
            ->get('/schoolclasses/search?coddis=MAC0110&periodoId='.$preparacao->id);

        $resp->assertOk();
        $turmas = $resp->viewData('turmas');
        $this->assertTrue($turmas->contains('id', $classPreparacao->id));
        $this->assertFalse($turmas->contains('id', $classAndamento->id));
    }
}
