<?php

namespace Tests\Feature\Docs;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class DocsConsistencyTest extends TestCase
{
    private const NORMATIVE_DOCS = [
        'README.md',
        'docs/TECHNICAL_DOCUMENTATION.md',
        'docs/deploy/README.md',
        'docs/SEGURANCA_DEPLOY.md',
        'docs/SEGREDOS_ROTACAO.md',
    ];

    private const OBSOLETE_CONTEXT = [
        'removid', 'removida', 'removido', 'não existe', 'nao existe',
        'inexistente', 'descontinu', 'substitu', 'legado', 'históric',
        'historico', 'transição', 'migração', 'mapeamento', 'fromlegacy',
        'converteu', 'aceita apenas na leitura', 'não é papel',
    ];

    public function test_nenhum_markdown_mantem_marcador_de_fase_2(): void
    {
        foreach ($this->markdownFiles() as $path => $content) {
            $this->assertStringNotContainsString(
                '[Alvo Fase 2',
                $content,
                "Marcador pendente de Fase 2 encontrado em {$path}."
            );
        }
    }

    public function test_licenca_interna_esta_registrada_sem_declaracao_mit(): void
    {
        $composerRaw = (string) file_get_contents(base_path('composer.json'));

        $this->assertStringNotContainsString('"license": "MIT"', $composerRaw);

        $composer = json_decode($composerRaw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotSame('MIT', $composer['license'] ?? null, 'composer.json não pode declarar MIT.');
        $this->assertSame('proprietary', $composer['license'] ?? null, 'composer.json deve declarar licença interna/proprietária.');

        $license = (string) file_get_contents(base_path('LICENSE'));
        $this->assertStringContainsString('PND-014', $license);
        $this->assertStringContainsStringIgnoringCase('uso interno', $license);

        foreach (['README.md', 'docs/CONSOLIDADO_DECISOES.md'] as $relative) {
            $content = (string) file_get_contents(base_path($relative));

            $this->assertStringContainsString(
                'PND-014',
                $content,
                "{$relative} deve registrar a licença interna com referência a PND-014."
            );

            foreach ([
                'MIT License',
                'licensed under the MIT',
                'licenciado sob a MIT',
                'distribuído sob a licença MIT',
                'distribuida sob a licença MIT',
            ] as $affirmative) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $affirmative,
                    $content,
                    "{$relative} não pode afirmar distribuição MIT."
                );
            }
        }
    }

    public function test_documentos_normativos_nao_promovem_termos_obsoletos(): void
    {
        foreach (self::NORMATIVE_DOCS as $relative) {
            $path = base_path($relative);
            $this->assertFileExists($path);

            $content = (string) file_get_contents($path);

            foreach (['/students/test', '/api/user', '/olddb', '`Monitor`'] as $term) {
                $this->assertTermOnlyInObsoleteContext($relative, $content, $term);
            }

            $this->assertNoCurrentBinaryStatus($relative, $content);
        }
    }

    /**
     * @return array<string, string>
     */
    private function markdownFiles(): array
    {
        $files = [];

        $finder = Finder::create()
            ->files()
            ->name('*.md')
            ->in(base_path())
            ->exclude(['vendor', 'node_modules', '.git', 'storage', 'tmp']);

        foreach ($finder as $file) {
            $files[$file->getRelativePathname()] = (string) $file->getContents();
        }

        return $files;
    }

    private function assertTermOnlyInObsoleteContext(string $file, string $content, string $term): void
    {
        $lines = preg_split('/\R/', $content) ?: [];

        foreach ($lines as $index => $line) {
            if (stripos($line, $term) === false) {
                continue;
            }

            $context = $this->contextAround($lines, $index);

            foreach (self::OBSOLETE_CONTEXT as $keyword) {
                if (str_contains($context, $keyword)) {
                    continue 2;
                }
            }

            $this->fail("{$file} promove o termo obsoleto {$term} na linha ".($index + 1).'.');
        }
    }

    private function assertNoCurrentBinaryStatus(string $file, string $content): void
    {
        $lines = preg_split('/\R/', $content) ?: [];

        foreach ($lines as $index => $line) {
            if (stripos($line, 'Aberto') === false || stripos($line, 'Fechado') === false) {
                continue;
            }

            $context = $this->contextAround($lines, $index);

            foreach (self::OBSOLETE_CONTEXT as $keyword) {
                if (str_contains($context, $keyword)) {
                    continue 2;
                }
            }

            $this->fail("{$file} ainda apresenta Aberto/Fechado como status vigente na linha ".($index + 1).'.');
        }
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function contextAround(array $lines, int $index): string
    {
        return strtolower(implode(' ', array_filter([
            $lines[$index - 2] ?? '',
            $lines[$index - 1] ?? '',
            $lines[$index],
            $lines[$index + 1] ?? '',
            $lines[$index + 2] ?? '',
        ])));
    }
}
