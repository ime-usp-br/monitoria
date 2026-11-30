<?php

namespace Tests\Unit;

use App\Services\PiiAnonymizer;
use Tests\TestCase;

class PiiAnonymizerTest extends TestCase
{
    public function test_mascara_campos_livres(): void
    {
        $anonymizer = app(PiiAnonymizer::class);

        $this->assertSame('***', $anonymizer->mask());
        $this->assertSame('***', $anonymizer->maskValue('Fulano de Tal'));
        $this->assertNull($anonymizer->maskValue(null));
    }

    public function test_codpes_sintetico_e_irreversivel_e_detectavel(): void
    {
        $anonymizer = app(PiiAnonymizer::class);

        $first = $anonymizer->syntheticCodpes(42);
        $second = $anonymizer->syntheticCodpes(42);

        $this->assertStringStartsWith('anon-', $first);
        $this->assertNotSame('42', $first);
        $this->assertNotSame($first, $second);
        $this->assertTrue($anonymizer->isAnonymizedCodpes($first));
        $this->assertFalse($anonymizer->isAnonymizedCodpes('12345678'));
        $this->assertFalse($anonymizer->isAnonymizedCodpes(null));

        $userCodpes = $anonymizer->syntheticUserCodpes(42);
        $this->assertLessThan(0, $userCodpes);
        $this->assertTrue($anonymizer->isAnonymizedUserCodpes($userCodpes));
        $this->assertFalse($anonymizer->isAnonymizedUserCodpes('12345678'));
    }

    public function test_scrub_de_payload_mascara_pii_e_preserva_agregados(): void
    {
        $anonymizer = app(PiiAnonymizer::class);

        $payload = [
            'student_id' => 7,
            'codpes' => '12345678',
            'student' => [
                'nompes' => 'Fulano de Tal',
                'email' => 'fulano@ime.usp.br',
                'codpes' => '12345678',
            ],
            'recommendations' => ['11111111', '22222222', '33333333'],
            'comments' => 'texto livre sensivel',
            'motdes' => 'motivo pessoal',
            'action_result' => 'kept',
            'total' => 3,
        ];

        $clean = $anonymizer->scrubPayload($payload);

        $this->assertSame(7, $clean['student_id']);
        $this->assertSame('***', $clean['codpes']);
        $this->assertSame('***', $clean['student']['nompes']);
        $this->assertSame('***', $clean['student']['email']);
        $this->assertSame('***', $clean['student']['codpes']);
        $this->assertSame('***', $clean['comments']);
        $this->assertSame('***', $clean['motdes']);
        $this->assertSame('kept', $clean['action_result']);
        $this->assertSame(3, $clean['total']);
        $this->assertCount(3, $clean['recommendations']);
        $this->assertSame(['***', '***', '***'], $clean['recommendations']);
    }

    public function test_scrub_e_idempotente(): void
    {
        $anonymizer = app(PiiAnonymizer::class);

        $payload = ['codpes' => '123', 'nested' => ['email' => 'a@b.c']];
        $once = $anonymizer->scrubPayload($payload);
        $twice = $anonymizer->scrubPayload($once);

        $this->assertSame($once, $twice);
    }
}
