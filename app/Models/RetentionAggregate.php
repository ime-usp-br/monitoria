<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Agregado institucional retido após o expurgo de PII (DOS-012 / INV-009 /
 * RGN-013 / CTN-017).
 *
 * `PurgeExpiredPersonalData` grava aqui a contagem por seleção/turma e por
 * período letivo antes de eliminar as linhas folha de `frequencies` e
 * `courses`. O agregado não contém PII, é cumulativo e idempotente: uma nova
 * execução do expurgo não o recalcula nem o duplica.
 *
 * @property string $table_name
 * @property string $scope_type
 * @property int $scope_id
 * @property string $metric
 * @property int $value
 */
class RetentionAggregate extends Model
{
    public const SCOPE_SELECTION = 'selection';
    public const SCOPE_SCHOOL_TERM = 'school_term';

    public const METRIC_ROWS = 'rows';
    public const METRIC_REGISTERED = 'registered';

    protected $fillable = [
        'table_name',
        'scope_type',
        'scope_id',
        'metric',
        'value',
    ];

    protected $casts = [
        'scope_id' => 'integer',
        'value' => 'integer',
    ];

    /**
     * Soma o agregado de forma idempotente. Só linhas efetivamente eliminadas
     * pelo expurgo devem chegar aqui, portanto uma segunda execução (sem
     * linhas expiradas) não altera o valor retido.
     */
    public static function add(
        string $table,
        string $scopeType,
        int|string $scopeId,
        string $metric,
        int $amount
    ): bool {
        if ($amount <= 0) {
            return false;
        }

        $key = [
            'table_name' => $table,
            'scope_type' => $scopeType,
            'scope_id' => (int) $scopeId,
            'metric' => $metric,
        ];

        $exists = DB::table('retention_aggregates')->where($key)->exists();

        if ($exists) {
            DB::table('retention_aggregates')
                ->where($key)
                ->increment('value', $amount, ['updated_at' => now()]);

            return true;
        }

        DB::table('retention_aggregates')->insert($key + [
            'value' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /**
     * Valor retido para uma métrica/escopo, zero quando nunca houve expurgo.
     */
    public static function value(
        string $table,
        string $scopeType,
        int|string $scopeId,
        string $metric
    ): int {
        return (int) static::query()
            ->where('table_name', $table)
            ->where('scope_type', $scopeType)
            ->where('scope_id', (int) $scopeId)
            ->where('metric', $metric)
            ->value('value');
    }

    /**
     * Agregado de frequências da seleção: total de vínculos e quantos foram
     * registrados, retidos após a eliminação das linhas folha.
     *
     * @return array{rows: int, registered: int}
     */
    public static function frequenciesForSelection(int|string $selectionId): array
    {
        return [
            'rows' => static::value('frequencies', self::SCOPE_SELECTION, $selectionId, self::METRIC_ROWS),
            'registered' => static::value('frequencies', self::SCOPE_SELECTION, $selectionId, self::METRIC_REGISTERED),
        ];
    }

}
