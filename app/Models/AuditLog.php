<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * Trilha imutável: depois de criada, a linha não pode ser alterada.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = [])
    {
        if ($this->exists) {
            throw new RuntimeException('Registros de auditoria são imutáveis.');
        }

        return parent::save($options);
    }

    public function delete()
    {
        throw new RuntimeException('Registros de auditoria não podem ser excluídos.');
    }

    /**
     * Ator identificado do evento. `actor_id` pode ser nulo quando o evento
     * ocorre por link público ou tentativa anônima; nesse caso `actor_codpes`
     * permanece vazio e a trilha continua íntegra.
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @param  array{actor_id?: int|null, actor_codpes?: string|null, entity_type?: string, entity_id?: int|null, before?: array|null, after?: array|null, ip?: string|null, user_agent?: string|null, created_at?: mixed}  $data
     */
    public static function record(string $action, array $data = []): self
    {
        $log = new static();
        $log->forceFill([
            'actor_id' => $data['actor_id'] ?? null,
            'actor_codpes' => (string) ($data['actor_codpes'] ?? ''),
            'action' => $action,
            'entity_type' => $data['entity_type'] ?? '',
            'entity_id' => $data['entity_id'] ?? null,
            'before' => $data['before'] ?? null,
            'after' => $data['after'] ?? null,
            'ip' => $data['ip'] ?? null,
            'user_agent' => $data['user_agent'] ?? null,
            'created_at' => $data['created_at'] ?? now(),
        ]);

        $log->save();

        return $log;
    }
}
