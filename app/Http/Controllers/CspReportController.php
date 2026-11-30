<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CspReportController extends Controller
{
    private const MAX_BYTES = 16384;

    /**
     * `application/csp-report` é o relatório legado de CSP;
     * `application/reports+json` é a Reporting API; `application/json` é
     * aceito para clientes que já enviam o header genérico.
     */
    private const ALLOWED_CONTENT_TYPES = [
        'application/csp-report',
        'application/reports+json',
        'application/json',
    ];

    private const RECOGNIZED_FIELDS = [
        'document-uri',
        'blocked-uri',
        'violated-directive',
        'effective-directive',
        'original-policy',
        'disposition',
        'script-sample',
        'line-number',
        'column-number',
        'source-file',
        'status-code',
        'referrer',
    ];

    public function __invoke(Request $request)
    {
        $raw = $request->getContent();

        if (strlen($raw) > self::MAX_BYTES) {
            // Guarda de volume: não é schema inválido, apenas descartado.
            Log::notice('csp_report_oversized', [
                'bytes' => strlen($raw),
                'ip' => $request->ip(),
            ]);

            return response()->noContent();
        }

        $contentType = $this->contentType($request);

        if (! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            return $this->invalid('unsupported_content_type', $request, [
                'content_type' => $contentType,
            ]);
        }

        $payload = json_decode($raw, true);

        if (! is_array($payload)) {
            return $this->invalid('invalid_json', $request);
        }

        $report = $this->extractReport($payload);

        if ($report === null) {
            return $this->invalid('invalid_schema', $request);
        }

        Log::warning('csp_report', [
            'report' => $this->sanitize($report),
            'ip' => $request->ip(),
        ]);

        return response()->noContent();
    }

    private function contentType(Request $request): string
    {
        $header = (string) $request->header('Content-Type', '');

        return strtolower(trim(explode(';', $header)[0]));
    }

    /**
     * Aceita o envelope `csp-report` (legado), o `body` da Reporting API e o
     * formato flat antigo, exigindo ao menos um campo reconhecido.
     */
    private function extractReport(array $payload): ?array
    {
        $candidates = [];

        if (isset($payload['csp-report'])) {
            $candidates[] = $payload['csp-report'];
        }

        if (isset($payload['body'])) {
            $candidates[] = $payload['body'];
        }

        if (array_is_list($payload) && isset($payload[0]) && is_array($payload[0])) {
            $candidates[] = $payload[0]['body'] ?? null;
        }

        $candidates[] = $payload;

        foreach ($candidates as $candidate) {
            if (! is_array($candidate) || $candidate === []) {
                continue;
            }

            if (array_intersect(array_keys($candidate), self::RECOGNIZED_FIELDS) !== []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function invalid(string $reason, Request $request, array $context = [])
    {
        Log::warning('csp_report_invalid', array_merge([
            'reason' => $reason,
            'content_type' => $this->contentType($request),
            'ip' => $request->ip(),
        ], $context));

        return response()->noContent();
    }

    private function sanitize(array $data): array
    {
        // Somente campos conhecidos do contrato CSP chegam ao log. Qualquer
        // chave adicional é descartada para impedir log forging/PII injetada.
        $allowed = array_intersect_key($data, array_flip(self::RECOGNIZED_FIELDS));
        $allowed = array_slice($allowed, 0, 20, true);

        foreach ($allowed as $key => $value) {
            if (is_array($value)) {
                $allowed[$key] = $this->sanitize($value);

                continue;
            }

            if (! is_string($value)) {
                $allowed[$key] = is_scalar($value) || $value === null ? $value : null;

                continue;
            }

            $allowed[$key] = $this->sanitizeString((string) $key, $value);
        }

        return $allowed;
    }

    private function sanitizeString(string $key, string $value): string
    {
        // Remove controles e quebras de linha antes de qualquer log.
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);

        if (in_array($key, ['document-uri', 'blocked-uri', 'source-file', 'referrer'], true)) {
            $parts = parse_url(trim($value));

            if (is_array($parts)) {
                // Userinfo, query e fragmento podem carregar credenciais/tokens.
                unset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment']);
                $value = $this->buildUrl($parts);
            }
        }

        return Str::limit(trim($value), 2000);
    }

    private function buildUrl(array $parts): string
    {
        $url = '';

        if (isset($parts['scheme'])) {
            $url .= $parts['scheme'].'://';
        }

        $url .= $parts['host'] ?? '';

        if (isset($parts['port'])) {
            $url .= ':'.$parts['port'];
        }

        $url .= $parts['path'] ?? '';

        return $url;
    }
}
