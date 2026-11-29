<?php

namespace Tests\Feature\UI;

use Tests\TestCase;

class AccessibilityStaticTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private const PRIMARY_VIEWS = [
        'parent',
        'main',
        'users.index',
        'users.partials.form',
        'users.modals.search',
        'schoolclasses.index',
        'schoolterms.index',
        'schoolterms.partials.form',
        'tutors.index',
        'reports.index',
        'reports.modals.makeReport',
        'requisitions.index',
        'requisitions.partials.form',
        'enrollments.showAll',
        'enrollments.partials.form',
        'selections.enrollments',
        'certificates.index',
        'instructorevaluations.index',
        'instructorevaluations.partials.form',
        'selfevaluations.index',
        'selfevaluations.partials.form',
    ];

    public function test_views_principais_nao_tem_ids_duplicados(): void
    {
        foreach (self::PRIMARY_VIEWS as $view) {
            $content = $this->renderIncludes($view);
            $ids = [];

            preg_match_all('/\bid="([^"{}]+)"/', $content, $matches);

            foreach ($matches[1] as $id) {
                $ids[$id] = ($ids[$id] ?? 0) + 1;
            }

            $duplicates = array_keys(array_filter($ids, static fn (int $count): bool => $count > 1));

            $this->assertSame([], $duplicates, "IDs duplicados em {$view}: ".implode(', ', $duplicates));
        }
    }

    public function test_views_principais_associam_labels_a_ids(): void
    {
        foreach (self::PRIMARY_VIEWS as $view) {
            $content = $this->renderIncludes($view);

            preg_match_all('/\bid="([^"{}]+)"/', $content, $idMatches);
            preg_match_all('/\bfor="([^"{}]+)"/', $content, $forMatches);

            $ids = array_flip($idMatches[1]);
            $missing = array_values(array_filter(
                array_unique($forMatches[1]),
                static fn (string $target): bool => ! isset($ids[$target])
            ));

            $this->assertSame([], $missing, "Labels sem id correspondente em {$view}: ".implode(', ', $missing));
        }
    }

    public function test_tabelas_principais_tem_thead_e_scope(): void
    {
        foreach (self::PRIMARY_VIEWS as $view) {
            $content = $this->renderIncludes($view);

            preg_match_all('/<table\b.*?<\/table>/s', $content, $tables);

            foreach ($tables[0] as $index => $table) {
                $this->assertStringContainsString('<thead', $table, "Tabela #{$index} de {$view} sem <thead>");
                $this->assertStringContainsString('scope="col"', $table, "Tabela #{$index} de {$view} sem scope");
            }
        }
    }

    public function test_modais_tem_role_dialog_e_rotulo(): void
    {
        foreach (self::PRIMARY_VIEWS as $view) {
            $content = $this->renderIncludes($view);

            preg_match_all('/<div class="modal fade" id="([^"{}]+)"(.*?)>/s', $content, $modals, PREG_SET_ORDER);

            foreach ($modals as $modal) {
                $id = $modal[1];
                $attributes = $modal[2];

                $this->assertStringContainsString('role="dialog"', $attributes, "Modal {$id} de {$view} sem role=dialog");
                $this->assertStringContainsString('aria-modal="true"', $attributes, "Modal {$id} de {$view} sem aria-modal");
                $this->assertStringContainsString('aria-labelledby=', $attributes, "Modal {$id} de {$view} sem aria-labelledby");
            }
        }
    }

    public function test_botoes_e_links_de_icone_tem_nome_acessivel(): void
    {
        foreach (self::PRIMARY_VIEWS as $view) {
            $content = $this->renderIncludes($view);

            preg_match_all('/<(a|button)\b([^>]*)>\s*<i\b[^>]*><\/i>\s*<\/\1>/s', $content, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $attributes = $match[2];
                $this->assertMatchesRegularExpression(
                    '/aria-label=|title=|sr-only/',
                    $attributes.$match[0],
                    "Ícone sem nome acessível em {$view}: ".trim($match[0])
                );
            }
        }
    }

    private function renderIncludes(string $view, array $seen = []): string
    {
        if (in_array($view, $seen, true)) {
            return '';
        }

        $path = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');

        if (! is_file($path)) {
            return '';
        }

        $content = (string) file_get_contents($path);

        preg_match_all('/@include\(\s*[\'"]([^\'"]+)[\'"]/', $content, $matches);

        foreach (array_unique($matches[1]) as $include) {
            if (str_starts_with($include, 'laravel-usp-theme')) {
                continue;
            }

            if (str_contains($include, '$')) {
                continue;
            }

            $content .= "\n".$this->renderIncludes($include, [...$seen, $view]);
        }

        return $content;
    }
}
