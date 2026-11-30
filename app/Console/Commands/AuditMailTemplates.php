<?php

namespace App\Console\Commands;

use App\Models\MailTemplate;
use App\Services\MailTemplateSyntax;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AuditMailTemplates extends Command
{
    protected $signature = 'mailtemplates:audit';

    protected $description = 'Audita templates de e-mail para diretivas perigosas e sintaxe suportada';

    public function handle(MailTemplateSyntax $syntax): int
    {
        $templates = MailTemplate::orderBy('id')->get();

        if ($templates->isEmpty()) {
            $this->warn('Nenhum template de e-mail encontrado.');

            return self::SUCCESS;
        }

        $rows = [];
        $errors = 0;

        foreach ($templates as $template) {
            $problems = [];
            $placeholders = [];

            if (! MailTemplate::isValidMailClass($template->mail_class)) {
                $problems[] = 'mail_class fora do catálogo: '.$template->mail_class;
            }

            if (! MailTemplate::isValidSendingFrequency($template->sending_frequency)) {
                $problems[] = 'sending_frequency fora do catálogo: '.$template->sending_frequency;
            }

            foreach (['subject', 'body'] as $field) {
                $value = html_entity_decode((string) $template->{$field});

                try {
                    $syntax->toTwig($value);
                } catch (\Throwable $exception) {
                    $problems[] = $field.': '.$exception->getMessage();
                }

                $unsupported = $syntax->unsupportedDirectives($value);

                if (! empty($unsupported)) {
                    $problems[] = $field.' diretivas: '.implode(', ', $unsupported);
                }

                $unsupported = $syntax->unsupportedPlaceholders($value);

                if (! empty($unsupported)) {
                    $problems[] = $field.' placeholders: '.implode(', ', $unsupported);
                }

                preg_match_all('/\{\{\s*(.*?)\s*\}\}/s', $value, $matches);

                foreach ($matches[1] ?? [] as $placeholder) {
                    $placeholders[] = $placeholder;
                }
            }

            if (! empty($problems)) {
                $errors++;
            }

            $rows[] = [
                $template->id,
                $template->mail_class,
                $template->name,
                empty($problems) ? 'OK' : 'ERRO',
                Str::limit(implode(' | ', array_unique($problems)) ?: '-', 120),
                Str::limit(implode(', ', array_unique($placeholders)) ?: '-', 120),
            ];
        }

        $this->table(
            ['ID', 'Classe', 'Nome', 'Status', 'Problemas', 'Placeholders'],
            $rows
        );

        if ($errors > 0) {
            $this->error($errors.' template(s) com problema(s). Corrija antes de enviar e-mails em produção.');

            return self::FAILURE;
        }

        $this->info('Todos os templates passaram na auditoria estática.');

        return self::SUCCESS;
    }
}
