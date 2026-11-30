<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MailOutbox extends Model
{
    protected $table = 'mail_outbox';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public const PAYLOAD_VERSION = 1;

    protected $fillable = [
        'mailable',
        'recipient',
        'subject',
        'payload',
        'payload_version',
        'idempotency_key',
        'correlation_id',
        'status',
        'attempts',
        'error',
        'sent_at',
        'certificate_request_id',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'attempts' => 'integer',
        'payload_version' => 'integer',
    ];

    public function certificateRequest()
    {
        return $this->belongsTo(CertificateRequest::class);
    }

    public function isQueued(): bool
    {
        return $this->status === self::STATUS_QUEUED;
    }

    public function isSending(): bool
    {
        return $this->status === self::STATUS_SENDING;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }
}
