<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Trilha de auditoria do saneamento físico do schema (DTC-004/ETP-014).
 *
 * A quarentena registra toda violação detectada pelas migrations de
 * saneamento. Quando a violação exige remover uma linha do banco, o payload
 * integral é copiado antes para `schema_rejects`; nenhuma exclusão pode
 * ocorrer em silêncio.
 *
 * As migrations de deploy usam os métodos estáticos `record()` e `reject()`,
 * de modo que o modelo é o único ponto de escrita dessa trilha.
 */
class SchemaQuarantine extends Model
{
    protected $table = 'schema_quarantine';

    protected $guarded = [];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * @param  array<string, mixed>  $details
     */
    public static function record(
        string $migration,
        string $table,
        ?int $recordId,
        string $reason,
        array $details = []
    ): void {
        $details = self::normalize($details);

        DB::table('schema_quarantine')->insertOrIgnore([
            'migration' => self::limit($migration),
            'table_name' => self::limit($table),
            'record_id' => $recordId,
            'reason' => self::limit($reason),
            'details' => $details === [] ? null : self::encode($details),
            'fingerprint' => self::fingerprint('quarantine', $migration, $table, $recordId, $reason, $details),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Copia a linha antes de removê-la da tabela alvo.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function reject(
        string $migration,
        string $table,
        ?int $recordId,
        string $reason,
        array $payload
    ): void {
        $payload = self::normalize($payload);

        DB::table('schema_rejects')->insertOrIgnore([
            'migration' => self::limit($migration),
            'table_name' => self::limit($table),
            'record_id' => $recordId,
            'reason' => self::limit($reason),
            'payload' => self::encode($payload),
            'fingerprint' => self::fingerprint('reject', $migration, $table, $recordId, $reason, $payload),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function fingerprint(
        string $kind,
        string $migration,
        string $table,
        ?int $recordId,
        string $reason,
        array $data
    ): string {
        return hash('sha256', self::encode([
            'kind' => $kind,
            'migration' => $migration,
            'table' => $table,
            'record_id' => $recordId,
            'reason' => $reason,
            'data' => self::normalize($data),
        ]));
    }

    public static function countRecorded(): int
    {
        return (int) DB::table('schema_quarantine')->count();
    }

    public static function countRejected(): int
    {
        return (int) DB::table('schema_rejects')->count();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        ksort($data);

        return array_map(static function ($value) {
            if (is_array($value)) {
                return self::normalize($value);
            }

            if (is_object($value)) {
                return self::normalize((array) $value);
            }

            return $value;
        }, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function limit(string $value): string
    {
        return mb_substr($value, 0, 191);
    }
}
