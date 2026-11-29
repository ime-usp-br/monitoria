<?php

namespace App\Support;

use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;

/**
 * Remove dados pessoais e SQL dos eventos enviados ao Sentry/GlitchTip
 * (DEC-17/DEC-20). A configuração usa um array callable para continuar
 * válida com `config:cache`.
 */
final class SentryScrubber
{
    /**
     * @var array<int, string>
     */
    private const SENSITIVE_KEYS = [
        'authorization',
        'cookie',
        'cookies',
        'password',
        'password_confirmation',
        'token',
        'secret',
        'cpf',
        'codpes',
    ];

    public static function beforeSend(Event $event, ?EventHint $hint = null): ?Event
    {
        $event->setRequest([]);
        $event->setUser(null);
        $event->setExtra([]);

        $event->setBreadcrumb(self::scrubBreadcrumbs($event->getBreadcrumbs()));

        return $event;
    }

    /**
     * @param  array<int, Breadcrumb>  $breadcrumbs
     * @return array<int, Breadcrumb>
     */
    private static function scrubBreadcrumbs(array $breadcrumbs): array
    {
        return array_values(array_filter(
            $breadcrumbs,
            static fn (Breadcrumb $breadcrumb): bool => ! self::isSensitiveBreadcrumb($breadcrumb)
        ));
    }

    private static function isSensitiveBreadcrumb(Breadcrumb $breadcrumb): bool
    {
        $category = strtolower($breadcrumb->getCategory());

        if (in_array($category, ['sql', 'query', 'database'], true)) {
            return true;
        }

        $message = strtolower((string) $breadcrumb->getMessage());

        if (preg_match('/\b(select|insert|update|delete|replace)\b.*\b(from|into|set|where)\b/', $message) === 1) {
            return true;
        }

        foreach (array_keys($breadcrumb->getMetadata()) as $key) {
            if (in_array(strtolower((string) $key), self::SENSITIVE_KEYS, true)) {
                return true;
            }
        }

        return false;
    }
}
