<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Política de retenção de dados pessoais por tabela (DOS-012 / RGN-013).
 *
 * A tabela é abastecida a partir de `config/privacy.php` por
 * `syncFromConfig()`; o job `PurgeExpiredPersonalData` a lê em ordem de
 * execução para nunca violar as FKs `restrictOnDelete`.
 *
 * @property string $table_name
 * @property string $action
 * @property string $timestamp_column
 * @property int $retention_days
 * @property array<int, string>|null $pii_fields
 * @property string $legal_basis
 * @property int $execution_order
 * @property string|null $notes
 * @property bool $enabled
 */
class RetentionPolicy extends Model
{
    public const ACTION_DELETE = 'delete';
    public const ACTION_ANONYMIZE = 'anonymize';

    protected $fillable = [
        'table_name',
        'action',
        'timestamp_column',
        'retention_days',
        'pii_fields',
        'legal_basis',
        'execution_order',
        'notes',
        'enabled',
    ];

    protected $casts = [
        'pii_fields' => 'array',
        'retention_days' => 'integer',
        'execution_order' => 'integer',
        'enabled' => 'boolean',
    ];

    /**
     * Sincroniza a matriz declarativa de `config/privacy.php` na tabela.
     * Idempotente: atualiza prazos/base legal sem duplicar linhas.
     */
    public static function syncFromConfig(): void
    {
        foreach ((array) config('privacy.retention', []) as $table => $policy) {
            static::updateOrCreate(
                ['table_name' => $table],
                [
                    'action' => $policy['action'] ?? self::ACTION_ANONYMIZE,
                    'timestamp_column' => $policy['timestamp'] ?? 'created_at',
                    'retention_days' => (int) ($policy['days'] ?? 0),
                    'pii_fields' => array_values((array) ($policy['pii'] ?? [])),
                    'legal_basis' => (string) ($policy['legal_basis'] ?? ''),
                    'execution_order' => (int) ($policy['order'] ?? 0),
                    'notes' => $policy['notes'] ?? null,
                    'enabled' => true,
                ]
            );
        }
    }

    /**
     * @return Collection<int, RetentionPolicy>
     */
    public static function ordered(): Collection
    {
        return static::query()
            ->where('enabled', true)
            ->orderBy('execution_order')
            ->orderBy('id')
            ->get();
    }

    public function cutoff(): Carbon
    {
        return now()->subDays(max(0, $this->retention_days));
    }
}
