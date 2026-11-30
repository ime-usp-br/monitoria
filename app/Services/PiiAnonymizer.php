<?php

namespace App\Services;

/**
 * Anonimização irreversível de PII (RGN-013 / CTN-017).
 *
 * Não há função de reidentificação: identificadores são substituídos por um
 * marcador aleatório por linha (prefixo configurável) e campos livres são
 * mascarados. Payloads de auditoria preservam a estrutura e as contagens
 * agregadas, mas perdem nomes, e-mails, codpes, motivos e comentários.
 */
class PiiAnonymizer
{
    /**
     * Chaves (exatas) cujo valor é sempre pessoal.
     *
     * @var array<int, string>
     */
    private const SENSITIVE_KEYS = [
        'actor_codpes',
        'codpes',
        'codpescad',
        'codema',
        'email',
        'instructor_name_snapshot',
        'instructor_role_snapshot',
        'motivo_sem_inscricao',
        'motdes',
        'nome_social',
        'nompes',
        'observacoes',
        'recipient',
        'requested_codpes',
        'subject',
        'password',
        'remember_token',
        'payload',
        'reason',
        'justification',
    ];

    /**
     * Chaves que contêm um conjunto de PII e devem preservar apenas o tamanho.
     *
     * @var array<int, string>
     */
    private const COLLECTION_KEYS = [
        'recommendations',
        'students',
        'student',
        'instructor',
        'participants',
    ];

    public function mask(): string
    {
        return (string) config('privacy.mask', '***');
    }

    public function anonymizedName(): string
    {
        return (string) config('privacy.anonymized_name', 'Titular anonimizado');
    }

    public function anonymizedEmail(int|string $id): string
    {
        return sprintf((string) config('privacy.anonymized_email_format', 'anonimizado-%s@anonimizado.invalid'), $id);
    }

    /**
     * Codpes sintético e irreversível. O prefixo também serve de marcador de
     * idempotência: uma linha já anonimizada nunca é reprocessada.
     */
    public function syntheticCodpes(int|string $id): string
    {
        return (string) config('privacy.anonymized_codpes_prefix', 'anon-').$id.'-'.bin2hex(random_bytes(4));
    }

    /**
     * `users.codpes` é INTEGER NOT NULL no schema legado; usa um inteiro
     * sintético negativo (nunca colide com codpes reais) para anonimizar.
     */
    public function syntheticUserCodpes(int|string $id): int
    {
        return -1000000000 - (int) $id;
    }

    public function isAnonymizedUserCodpes(mixed $codpes): bool
    {
        return is_numeric($codpes) && (int) $codpes < 0;
    }

    public function isAnonymizedCodpes(?string $codpes): bool
    {
        if ($codpes === null || $codpes === '') {
            return false;
        }

        return str_starts_with($codpes, (string) config('privacy.anonymized_codpes_prefix', 'anon-'));
    }

    public function anonymizedFilePath(int|string $id): string
    {
        return (string) config('privacy.anonymized_file_prefix', 'anonimizado/').$id;
    }

    public function isAnonymizedFilePath(?string $path): bool
    {
        if ($path === null || $path === '') {
            return false;
        }

        return str_starts_with($path, (string) config('privacy.anonymized_file_prefix', 'anonimizado/'));
    }

    public function maskValue(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                // Preserva a cardinalidade (agregado) sem preservar os valores.
                return array_map(fn () => $this->mask(), $value);
            }

            return $this->scrub($value);
        }

        if ($value === null) {
            return null;
        }

        return $this->mask();
    }

    /**
     * Mascara recursivamente PII em payloads JSON (`before`/`after`).
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    public function scrubPayload(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        return $this->scrub($payload);
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function scrub(array $value): array
    {
        $scrubbed = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isCollectionKey($key)) {
                $scrubbed[$key] = $this->maskValue($item);

                continue;
            }

            if (is_string($key) && $this->isSensitiveKey($key)) {
                $scrubbed[$key] = $this->maskValue($item);

                continue;
            }

            $scrubbed[$key] = is_array($item) ? $this->scrub($item) : $item;
        }

        return $scrubbed;
    }

    private function isSensitiveKey(string $key): bool
    {
        if (in_array($key, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        return preg_match('/codpes|nompes|nome_social|codema|e-?mail|motdes|observa|comment|recipient|subject/i', $key) === 1;
    }

    private function isCollectionKey(string $key): bool
    {
        return in_array($key, self::COLLECTION_KEYS, true);
    }
}
