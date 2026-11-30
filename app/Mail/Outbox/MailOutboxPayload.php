<?php

namespace App\Mail\Outbox;

use App\Mail\NotifyCertificateRequest;
use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyStudentAboutSelectionConfirmation;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Mail\NotifyTechnicalAlert;
use Illuminate\Contracts\Database\ModelIdentifier;
use Illuminate\Mail\Mailable;
use InvalidArgumentException;
use JsonException;

/**
 * Envelope versionado do payload da outbox (INV-006 / DTC-005 / DTC-016).
 *
 * O payload nunca é desserializado com `allowed_classes => true`: o envelope
 * declara a versão e a classe do mailable, e o `unserialize` aceita apenas os
 * mailables conhecidos e o `ModelIdentifier` usado por `SerializesModels`.
 * Linhas legadas (sem envelope) continuam restauráveis pela lista fechada.
 */
final class MailOutboxPayload
{
    public const VERSION = 1;

    public const LEGACY_VERSION = 0;

    /**
     * Classes instanciadas no grafo serializado do mailable. Os models são
     * substituídos por `ModelIdentifier` pelo trait `SerializesModels`, por
     * isso não é necessário liberar classes de model aqui.
     *
     * @var array<int, class-string>
     */
    private const ALLOWED_CLASSES = [
        NotifyCertificateRequest::class,
        NotifyInstructorAboutAttendanceRecord::class,
        NotifyInstructorAboutEvaluation::class,
        NotifyInstructorAboutSelectAssistant::class,
        NotifySelectStudent::class,
        NotifyStudentAboutSelectionConfirmation::class,
        NotifyStudentAboutSelfEvaluation::class,
        NotifyTechnicalAlert::class,
        ModelIdentifier::class,
    ];

    private function __construct(
        private readonly int $version,
        private readonly string $mailableClass,
        private readonly string $serialized
    ) {
    }

    public static function fromMailable(Mailable $mailable): self
    {
        return new self(
            self::VERSION,
            get_class($mailable),
            base64_encode(serialize($mailable))
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function fromStored(?string $payload, ?int $version, string $mailableClass): self
    {
        if ($payload === null || $payload === '') {
            throw new InvalidArgumentException('Payload vazio em mail_outbox.');
        }

        if ((int) $version >= self::VERSION) {
            try {
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Envelope de payload inválido em mail_outbox.', 0, $exception);
            }

            if (! is_array($decoded)
                || ! isset($decoded['version'], $decoded['mailable'], $decoded['payload'])
                || (int) $decoded['version'] !== self::VERSION
                || ! is_string($decoded['mailable'])
                || ! is_string($decoded['payload'])) {
                throw new InvalidArgumentException('Envelope de payload incompatível em mail_outbox.');
            }

            return new self(self::VERSION, $decoded['mailable'], $decoded['payload']);
        }

        return new self(self::LEGACY_VERSION, $mailableClass, $payload);
    }

    public function toJson(): string
    {
        return json_encode([
            'version' => $this->version,
            'mailable' => $this->mailableClass,
            'payload' => $this->serialized,
        ], JSON_THROW_ON_ERROR);
    }

    public function version(): int
    {
        return $this->version;
    }

    public function mailableClass(): string
    {
        return $this->mailableClass;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function restoreMailable(): Mailable
    {
        if (! in_array($this->mailableClass, self::ALLOWED_CLASSES, true)) {
            throw new InvalidArgumentException('Classe de mailable não permitida na outbox.');
        }

        $decoded = base64_decode($this->serialized, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Payload base64 inválido em mail_outbox.');
        }

        $mailable = @unserialize($decoded, ['allowed_classes' => self::ALLOWED_CLASSES]);

        if (! $mailable instanceof Mailable || get_class($mailable) !== $this->mailableClass) {
            throw new InvalidArgumentException('Não foi possível restaurar o e-mail da outbox.');
        }

        return $mailable;
    }
}
