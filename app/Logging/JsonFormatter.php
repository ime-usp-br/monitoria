<?php

namespace App\Logging;

use Monolog\Formatter\JsonFormatter as BaseJsonFormatter;
use Monolog\LogRecord;
use Stringable;
use Throwable;

/**
 * Logs estruturados em JSON com remoção de PII (DOS-018 / DTC-007 / DOS-012).
 *
 * O formato JSON permite que a rotação, o container e qualquer coletor
 * externo leiam latência, erro e correlação sem parser específico. Antes de
 * serializar, chaves sabidamente pessoais são substituídas e e-mails/CPF são
 * mascarados em qualquer string de contexto.
 */
class JsonFormatter extends BaseJsonFormatter
{
    private const REDACTED = '[redacted]';

    /**
     * @var array<int, string>
     */
    private const SENSITIVE_KEYS = [
        'authorization',
        'cookie',
        'cookies',
        'cpf',
        'cnpj',
        'codpes',
        'codema',
        'email',
        'recipient',
        'password',
        'password_confirmation',
        'token',
        'secret',
        'phone',
        'telefone',
        'address',
        'endereco',
        'nompes',
        'nascimento',
        'birthdate',
    ];

    public function format(LogRecord $record): string
    {
        return parent::format($this->scrubRecord($record));
    }

    public function formatBatch(array $records): string
    {
        return parent::formatBatch(array_map(
            fn (LogRecord $record): LogRecord => $this->scrubRecord($record),
            $records
        ));
    }

    private function scrubRecord(LogRecord $record): LogRecord
    {
        return new LogRecord(
            $record->datetime,
            $record->channel,
            $record->level,
            $this->scrubString($record->message),
            $this->scrubArray($record->context),
            $this->scrubArray($record->extra),
            $record->formatted,
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function scrubArray(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $this->scrubArray($value);

                continue;
            }

            if ($value instanceof Throwable) {
                $clean[$key] = $this->scrubString((string) $value);

                continue;
            }

            $clean[$key] = is_string($value) || $value instanceof Stringable
                ? $this->scrubString((string) $value)
                : $value;
        }

        return $clean;
    }

    private function scrubString(string $value): string
    {
        $value = (string) preg_replace(
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            '[redacted-email]',
            $value
        );

        return (string) preg_replace(
            '/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/',
            '[redacted-cpf]',
            $value
        );
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        return in_array($normalized, self::SENSITIVE_KEYS, true);
    }
}
