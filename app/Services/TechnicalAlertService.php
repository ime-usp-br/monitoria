<?php

namespace App\Services;

use App\Mail\NotifyTechnicalAlert;
use App\Support\CorrelationId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Alertas técnicos automáticos (DEC-20).
 *
 * Toda notificação passa por aqui: registra no canal `alerts` (sem PII),
 * enfileira o e-mail em `mail_outbox` (INV-006/DTC-005) para TECH_ALERT_EMAIL
 * quando configurado e aplica deduplicação para não inundar a caixa em caso de
 * erro repetido. O alerta nunca envia e-mail diretamente fora da outbox.
 */
class TechnicalAlertService
{
    /**
     * @param  array<string, scalar|null>  $details
     */
    public function notify(string $title, array $details = [], ?string $dedupeKey = null): void
    {
        if ($dedupeKey !== null && ! $this->shouldSend($dedupeKey)) {
            return;
        }

        // Mensagens técnicas podem conter URL com credenciais/tokens ou
        // quebras de linha de log forging (DTC-016/SEG-014).
        $title = $this->sanitizeText($title, 200);
        $details = $this->sanitizeDetails($details);

        $context = [
            'title' => $title,
            'correlation_id' => CorrelationId::get(),
            'details' => $details,
        ];

        try {
            Log::channel('alerts')->error($title, $context);
        } catch (Throwable) {
            // O canal de log não pode derrubar o fluxo que gerou o alerta.
        }

        $email = trim((string) config('monitoria.alerts.email'));

        if ($email === '') {
            return;
        }

        try {
            app(MailOutboxService::class)->queue(
                new NotifyTechnicalAlert($title, $details, CorrelationId::current()),
                $email,
                null,
                'tech-alert:'.sha1(implode('|', [
                    $title,
                    $dedupeKey ?? CorrelationId::current(),
                    now()->format('YmdHi'),
                ]))
            );
        } catch (Throwable $exception) {
            try {
                Log::channel('alerts')->error('Falha ao enfileirar e-mail de alerta técnico na outbox.', [
                    'error' => $exception->getMessage(),
                    'correlation_id' => CorrelationId::get(),
                ]);
            } catch (Throwable) {
                // Silencioso por definição.
            }
        }
    }

    public function reportException(Throwable $exception): void
    {
        $request = app()->runningInConsole() ? null : request();

        $details = [
            'exception' => $exception::class,
            'message' => Str::limit($exception->getMessage(), 1000),
            'method' => $request?->method(),
            'path' => $request === null ? 'console' : '/'.$request->path(),
            'route' => $request?->route()?->getName(),
        ];

        $this->notify(
            'Erro 500 na aplicação',
            $details,
            'exception:'.sha1($exception::class.'|'.$exception->getFile().'|'.$exception->getLine())
        );
    }

    public function reportFailedJob(string $jobName, ?string $connection, ?string $queue, Throwable $exception): void
    {
        $this->notify(
            'Job falhou definitivamente na fila',
            [
                'job' => $jobName,
                'connection' => $connection,
                'queue' => $queue,
                'exception' => $exception::class,
                'message' => Str::limit($exception->getMessage(), 1000),
            ],
            'job:'.sha1($jobName.'|'.$exception::class)
        );
    }

    public function reportSchedulerMissing(?int $ageSeconds): void
    {
        $this->notify(
            'Agendador sem heartbeat',
            ['age_seconds' => $ageSeconds ?? 'ausente'],
            'scheduler-heartbeat'
        );
    }

    /**
     * @param  array<string, scalar|null>  $details
     * @return array<string, scalar|null>
     */
    private function sanitizeDetails(array $details): array
    {
        $clean = [];

        foreach ($details as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = $this->sanitizeText($value);

                continue;
            }

            $clean[$key] = is_scalar($value) || $value === null ? $value : null;
        }

        return $clean;
    }

    private function sanitizeText(string $value, int $limit = 1000): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $value);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = str_replace("\n", ' ', $text);

        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://)([^/\s@]+@)~i', '$1', $text);
        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s<>"?]+)\?[^\s<>"]*~i', '$1', $text);
        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://[^\s<>"#]+)#[^\s<>"]*~i', '$1', $text);

        return Str::limit(trim($text), $limit);
    }

    private function shouldSend(string $dedupeKey): bool
    {
        $minutes = max(1, (int) config('monitoria.alerts.dedupe_minutes', 15));

        try {
            return Cache::add('tech-alert:'.sha1($dedupeKey), true, now()->addMinutes($minutes));
        } catch (Throwable) {
            return true;
        }
    }
}
