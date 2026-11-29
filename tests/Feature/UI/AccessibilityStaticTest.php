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
        'schoolclasses.create',
        'schoolclasses.edit',
        'schoolterms.index',
        'schoolterms.partials.form',
        'tutors.index',
        'reports.index',
        'reports.modals.makeReport',
        'requisitions.index',
        'requisitions.create',
        'requisitions.edit',
        'requisitions.partials.form',
        'enrollments.showAll',
        'enrollments.partials.form',
        'selections.enrollments',
        'certificates.index',
        'instructorevaluations.index',
        'instructorevaluations.partials.form',
        'selfevaluations.index',
        'selfevaluations.partials.form',
        'partials.modal',
        'partials.deleteConfirm',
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

            foreach ($this->openingTags($content, 'div') as $tag) {
                if (preg_match('/\bclass="[^"]*\bmodal fade\b[^"]*"/i', $tag) !== 1) {
                    continue;
                }

                $label = trim($tag);

                $this->assertStringContainsString('role="dialog"', $tag, "Modal sem role=dialog em {$view}: {$label}");
                $this->assertStringContainsString('aria-modal="true"', $tag, "Modal sem aria-modal em {$view}: {$label}");
                $this->assertStringContainsString('aria-labelledby=', $tag, "Modal sem aria-labelledby em {$view}: {$label}");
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

    public function test_links_sem_href_nao_funcionam_como_botao(): void
    {
        foreach ($this->bladeFiles() as $path => $content) {
            foreach ($this->openingTags($content, 'a') as $tag) {
                if (preg_match('/\bhref\s*=/i', $tag) === 1) {
                    continue;
                }

                $actsAsButton = preg_match('/\bdata-toggle\s*=/i', $tag) === 1
                    || preg_match('/\bclass="[^"]*\bbtn\b/i', $tag) === 1;

                $this->assertFalse(
                    $actsAsButton,
                    'Link sem href atuando como botão em '.$path.': '.trim($tag)
                );
            }
        }

        $legacy = (string) file_get_contents(resource_path('js/app-legacy.js'));
        $this->assertStringNotContainsString('<a class="btn', $legacy, 'JS dinâmico ainda cria link sem href como botão.');
    }

    public function test_modais_tem_tabindex_negativo_e_rotulo(): void
    {
        $partial = $this->renderIncludes('partials.modal');
        $modalTags = array_values(array_filter(
            $this->openingTags($partial, 'div'),
            static fn (string $tag): bool => preg_match('/\bclass="[^"]*modal fade[^"]*"/i', $tag) === 1
        ));

        $this->assertCount(1, $modalTags, 'Partial canônico deve declarar exatamente um modal.');

        $this->assertMatchesRegularExpression('/\btabindex="-1"/', $modalTags[0], 'Partial canônico de modal sem tabindex="-1".');
        $this->assertStringContainsString('role="dialog"', $modalTags[0]);
        $this->assertStringContainsString('aria-modal="true"', $modalTags[0]);
        $this->assertStringContainsString('aria-labelledby=', $modalTags[0]);

        foreach ($this->bladeFiles() as $path => $content) {
            foreach ($this->openingTags($content, 'div') as $tag) {
                if (preg_match('/\bclass="[^"]*\bmodal fade\b[^"]*"/i', $tag) !== 1) {
                    continue;
                }

                $this->assertMatchesRegularExpression(
                    '/\btabindex="-1"/',
                    $tag,
                    'Modal sem tabindex="-1" em '.$path.': '.trim($tag)
                );
                $this->assertStringContainsString('role="dialog"', $tag, 'Modal sem role=dialog em '.$path);
                $this->assertStringContainsString('aria-modal="true"', $tag, 'Modal sem aria-modal em '.$path);
                $this->assertStringContainsString('aria-labelledby=', $tag, 'Modal sem rótulo em '.$path);
            }
        }
    }

    public function test_modais_das_telas_principais_usam_o_partial_canonico(): void
    {
        $views = [
            'partials.deleteConfirm',
            'reports.modals.makeReport',
            'requisitions.modals.addRecommendation',
            'requisitions.modals.addSchoolClass',
            'schoolclasses.modals.addClassSchedule',
            'schoolclasses.modals.addInstructor',
            'schoolclasses.modals.addSchoolClass',
            'schoolclasses.modals.chooseSchoolTerm',
            'schoolclasses.modals.import',
            'schoolclasses.modals.search',
            'selections.modals.selectUnenrolledStudentModal',
        ];

        foreach ($views as $view) {
            $path = resource_path('views/'.str_replace('.', '/', $view).'.blade.php');
            $content = (string) file_get_contents($path);

            $this->assertStringContainsString(
                "@component('partials.modal'",
                $content,
                "{$view} não usa o partial canônico de modal acessível."
            );
        }
    }

    /**
     * Extrai tags de abertura preservando atributos Blade como "{{ $x->id }}".
     *
     * @return array<int, string>
     */
    private function openingTags(string $content, string $tagName): array
    {
        $tags = [];
        $offset = 0;
        $needle = '<'.$tagName;
        $length = strlen($content);

        while (($start = stripos($content, $needle, $offset)) !== false) {
            $after = $content[$start + strlen($needle)] ?? '';
            $previous = $start > 0 ? $content[$start - 1] : '';

            if ($after !== '>' && ! ctype_space($after)) {
                $offset = $start + strlen($needle);
                continue;
            }

            if ($previous !== '' && (ctype_alnum($previous) || $previous === '-' || $previous === '_')) {
                $offset = $start + strlen($needle);
                continue;
            }

            $end = $start + strlen($needle);

            while ($end < $length) {
                if ($content[$end] === '>' && $content[$end - 1] !== '-') {
                    break;
                }

                $end++;
            }

            $tags[] = substr($content, $start, $end - $start + 1);
            $offset = $end + 1;
        }

        return $tags;
    }

    /**
     * @return array<string, string>
     */
    private function bladeFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'))
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }

        return $files;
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
