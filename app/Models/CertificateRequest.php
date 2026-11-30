<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CertificateRequest extends Model
{
    use HasFactory;

    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_ENVIADO = 'enviado';
    public const STATUS_ERRO = 'erro';

    protected $fillable = [
        'selection_id',
        'instructor_id',
        'instructor_name_snapshot',
        'instructor_role_snapshot',
        'requested_by_user_id',
        'requested_codpes',
        'school_term_id',
        'requested_at',
        'email_message_id',
        'outbox_id',
        'status',
        'protocol',
    ];

    protected $casts = [
        'requested_at' => 'datetime',
    ];

    public function selection()
    {
        return $this->belongsTo(Selection::class);
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class, 'instructor_id');
    }

    /**
     * Snapshot histórico; pedidos legados sem autor caem na seleção apenas
     * como evidência de compatibilidade.
     */
    public function responsibleInstructor(): ?Instructor
    {
        if ($this->instructor_id) {
            return $this->instructor ?? Instructor::find($this->instructor_id);
        }

        return $this->selection?->responsibleInstructor();
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class, 'school_term_id');
    }
}
