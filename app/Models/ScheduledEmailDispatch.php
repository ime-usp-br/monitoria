<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Execução durável de um disparo agendado, por template e período
 * (DOS-018 / DTC-007).
 *
 * `period_key` é a janela de idempotência (`once`, `Y-m`, `Y-m-d`). Enquanto
 * `pending`, o disparo truncado é retomado no próximo ciclo; quando
 * `completed`, a ocorrência nunca é reenviada. A UNIQUE física impede que dois
 * processos concorrentes criem execuções distintas para o mesmo período.
 */
class ScheduledEmailDispatch extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'mail_template_id',
        'period_key',
        'status',
        'scheduled_for',
        'queued_count',
        'completed_at',
    ];

    protected $casts = [
        'scheduled_for' => 'datetime',
        'completed_at' => 'datetime',
        'queued_count' => 'integer',
    ];

    public function mailTemplate(): BelongsTo
    {
        return $this->belongsTo(MailTemplate::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }
}
