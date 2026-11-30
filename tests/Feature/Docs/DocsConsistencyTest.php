<?php

namespace Tests\Feature\Docs;

use Illuminate\Support\Facades\Route;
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

    public function test_contrato_de_payload_esta_documentado(): void
    {
        $doc = (string) file_get_contents(base_path('docs/TECHNICAL_DOCUMENTATION.md'));

        foreach ([
            '`audit_logs.before`/`after`',
            '`mail_outbox.payload`',
            '`payload_version`',
            '{"version":1,"mailable"',
            '`MailOutboxPayload::ALLOWED_CLASSES`',
            '2026_11_29_000031_add_payload_contract_comments',
        ] as $needle) {
            $this->assertStringContainsString(
                $needle,
                $doc,
                "O contrato de payload não está documentado ({$needle})."
            );
        }
    }

    public function test_higiene_de_schema_e_dependencias_residuais_esta_documentada(): void
    {
        $doc = (string) file_get_contents(base_path('docs/TECHNICAL_DOCUMENTATION.md'));

        foreach ([
            '2026_11_29_000030_drop_redundant_indexes_and_tables',
            '`queue_monitor` permanece com dono explícito e retenção',
            '`personal_access_tokens` e o pacote `laravel/sanctum` foram **removidos**',
            '`pip-audit -r app/Scripts/Python/requirements.txt`',
        ] as $needle) {
            $this->assertStringContainsString($needle, $doc, "Higiene residual não documentada: {$needle}.");
        }

        $this->assertStringNotContainsString(
            'A antiga única `(codpes, nompes)` permanece como legado',
            $doc,
            'A documentação não pode manter o índice redundante como legado.'
        );

        $stackLine = collect(preg_split('/\R/', $doc) ?: [])
            ->first(fn (string $line): bool => str_starts_with($line, '**Stack:**'));

        $this->assertNotNull($stackLine, 'A documentação deve declarar a linha de Stack.');
        $this->assertStringNotContainsStringIgnoringCase(
            'Sanctum',
            $stackLine,
            'A linha de Stack não pode declarar Laravel Sanctum, removido do composer.json.'
        );
    }

    public function test_lock_python_tem_hashes_para_todas_as_distribuicoes(): void
    {
        $lines = preg_split('/\R/', (string) file_get_contents(base_path('app/Scripts/Python/requirements.txt'))) ?: [];
        $packages = 0;

        foreach ($lines as $index => $line) {
            if (! preg_match('/^([A-Za-z0-9_.-]+)==([^\s\\\\]+)\s*\\\\$/', $line, $match)) {
                continue;
            }

            $packages++;
            $hashes = 0;
            $cursor = $index + 1;

            while (isset($lines[$cursor])
                && preg_match('/^\s+--hash=sha256:([a-f0-9]{64})\s*\\\\?$/', $lines[$cursor], $hash)) {
                $hashes++;
                $cursor++;
            }

            $this->assertGreaterThan(
                0,
                $hashes,
                "A distribuição {$match[1]}=={$match[2]} está sem --hash=sha256."
            );
        }

        $this->assertGreaterThanOrEqual(19, $packages, 'O lock Python deve conter todas as distribuições pinadas.');
    }

    public function test_dependencias_estao_fixadas_por_revisao_e_sanctum_removido(): void
    {
        $composer = json_decode(
            (string) file_get_contents(base_path('composer.json')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $lock = json_decode(
            (string) file_get_contents(base_path('composer.lock')),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertArrayNotHasKey('laravel/sanctum', $composer['require'] ?? []);

        $theme = (string) ($composer['require']['uspdev/laravel-usp-theme'] ?? '');
        $this->assertMatchesRegularExpression(
            '/#[a-f0-9]{40}$/',
            $theme,
            'O tema VCS deve estar fixado por revisão de 40 caracteres.'
        );

        $revision = substr($theme, -40);
        $locked = collect($lock['packages'] ?? [])->firstWhere('name', 'uspdev/laravel-usp-theme');

        $this->assertNotNull($locked, 'O tema VCS deve constar do composer.lock.');
        $this->assertSame($revision, $locked['source']['reference'] ?? null);
        $this->assertSame($revision, $locked['dist']['reference'] ?? null);
    }

    public function test_rotas_documentadas_tem_wiring_real(): void
    {
        $doc = (string) file_get_contents(base_path('docs/TECHNICAL_DOCUMENTATION.md'));
        $lines = preg_split('/\R/', $doc) ?: [];

        $registered = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route): string => (string) $route->getActionName())
            ->all();

        $documented = 0;

        foreach ($lines as $index => $line) {
            if (! preg_match(
                '/^\|\s*(?:GET|POST|PUT|PATCH|DELETE|RES|OPTIONS|HEAD)\s*\|\s*`[^`]+`\s*\|\s*(?<controller>[\w\\\\]+)(?:@(?<action>\w+))?(?:\s*\([^)]*\))?\s*\|/u',
                $line,
                $match
            )) {
                continue;
            }

            $documented++;
            $controller = $match['controller'];
            $action = $match['action'] ?? null;

            $found = false;
            foreach ($registered as $uses) {
                if ($action !== null && $action !== '') {
                    if (str_ends_with($uses, '\\'.$controller.'@'.$action)) {
                        $found = true;
                        break;
                    }
                } elseif (str_contains($uses, '\\'.$controller.'@')
                    || str_ends_with($uses, '\\'.$controller)) {
                    $found = true;
                    break;
                }
            }

            $this->assertTrue(
                $found,
                sprintf(
                    'Rota documentada sem wiring real (%s%s) em docs/TECHNICAL_DOCUMENTATION.md:%d.',
                    $controller,
                    $action !== null && $action !== '' ? '@'.$action : '',
                    $index + 1
                )
            );
        }

        $this->assertGreaterThanOrEqual(
            50,
            $documented,
            'A tabela de rotas da documentação técnica deve permanecer verificável.'
        );
    }

    public function test_chaves_de_config_monitoria_citadas_existem(): void
    {
        $doc = (string) file_get_contents(base_path('docs/TECHNICAL_DOCUMENTATION.md'));
        $lines = preg_split('/\R/', $doc) ?: [];
        $monitoria = (array) config('monitoria', []);

        $checked = 0;

        foreach ($lines as $index => $line) {
            if (! str_contains($line, 'config/monitoria.php') || ! str_contains($line, 'fonte única')) {
                continue;
            }

            if (! preg_match('/fonte única de (.+?);/u', $line, $clause)) {
                $this->fail('Não foi possível isolar a enumeração de chaves de config/monitoria.php na linha '.($index + 1).'.');
            }

            $clauseText = preg_replace('/\([^)]*\)/', '', $clause[1]) ?? $clause[1];

            foreach (preg_split('/,|\s+e\s+/u', $clauseText) ?: [] as $token) {
                $token = trim($token, " \t`");

                if (! preg_match('/^[a-z0-9_]+(?:\.[a-z_*]+)*$/', $token)) {
                    continue;
                }

                $root = explode('.', $token)[0];
                $checked++;

                $this->assertArrayHasKey(
                    $root,
                    $monitoria,
                    sprintf(
                        'config/monitoria.php não possui a chave "%s" citada em docs/TECHNICAL_DOCUMENTATION.md:%d.',
                        $token,
                        $index + 1
                    )
                );
            }
        }

        $this->assertGreaterThanOrEqual(
            13,
            $checked,
            'A documentação deve continuar enumerando as chaves reais de config/monitoria.php.'
        );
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
