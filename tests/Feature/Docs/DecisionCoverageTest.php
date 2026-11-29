<?php

namespace Tests\Feature\Docs;

use Tests\TestCase;

class DecisionCoverageTest extends TestCase
{
    public function test_todas_as_decisoes_aplicaveis_estao_mapeadas_no_plano_e_na_matriz(): void
    {
        $consolidado = (string) file_get_contents(base_path('docs/CONSOLIDADO_DECISOES.md'));
        $plano = (string) file_get_contents(base_path('docs/PLANO_IMPLEMENTACAO.md'));
        $coverage = (string) file_get_contents(base_path('e2e/coverage.yaml'));

        preg_match_all('/\b(DEC-\d{2}[A-Z]?|TEC-\d{2})\b/', $consolidado, $matches);

        $decisoes = array_values(array_unique($matches[1]));
        sort($decisoes);

        // DEC-06 é a única decisão descartada pelo consolidado.
        $decisoes = array_values(array_filter($decisoes, fn (string $id) => $id !== 'DEC-06'));

        $this->assertNotEmpty($decisoes);

        foreach ($decisoes as $id) {
            $this->assertStringContainsString($id, $plano, "{$id} não aparece no PLANO_IMPLEMENTACAO.md.");
        }

        foreach (['DEC-23', 'DEC-24', 'DEC-25', 'TEC-13', 'TEC-14'] as $id) {
            $this->assertStringContainsString($id, $plano, "{$id} precisa estar rastreado no plano.");
        }

        $this->assertStringContainsString('CEN-', $coverage, 'A matriz E2E deve conter cenários CEN-*.');
    }
}
