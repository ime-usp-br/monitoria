<?php

namespace Tests\Unit;

use App\Services\LatexEscaper;
use PHPUnit\Framework\TestCase;

class LatexEscaperTest extends TestCase
{
    public function test_neutraliza_comandos_e_caracteres_especiais()
    {
        $escaped = LatexEscaper::escape('\\input{/etc/passwd} \\write18{id} 100% & # _ ^ ~ $');

        $this->assertStringNotContainsString('\\input', $escaped);
        $this->assertStringNotContainsString('\\write18', $escaped);
        $this->assertStringContainsString('\\textbackslash{}input', $escaped);
        $this->assertStringContainsString('\\%', $escaped);
        $this->assertStringContainsString('\\&', $escaped);
        $this->assertStringContainsString('\\_', $escaped);
    }

    public function test_preserva_texto_normal_e_acentos()
    {
        $this->assertSame('Introdução à Computação', LatexEscaper::escape('Introdução à Computação'));
    }
}
