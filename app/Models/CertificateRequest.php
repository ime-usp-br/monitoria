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

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class, 'school_term_id');
    }
}
