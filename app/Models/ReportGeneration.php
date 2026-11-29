<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * Estado de uma geração assíncrona de documento (DTC-002).
 *
 * A linha nasce em `gerando`, passa a `pronto` quando o job grava o artefato
 * e a `erro` quando o job falha. O download só entrega o arquivo no estado
 * `pronto`, de modo que um PDF incompleto nunca é servido como atual.
 */
class ReportGeneration extends Model
{
    use HasFactory;

    public const TYPE_REPORT = 'report';
    public const TYPE_CERTIFICATE = 'certificate';

    public const STATUS_GENERATING = 'gerando';
    public const STATUS_READY = 'pronto';
    public const STATUS_ERROR = 'erro';

    protected $fillable = [
        'type',
        'status',
        'school_term_id',
        'selection_id',
        'requested_by_user_id',
        'disk',
        'file_path',
        'file_name',
        'error_message',
        'completed_at',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
    ];

    public function schoolterm(): BelongsTo
    {
        return $this->belongsTo(SchoolTerm::class, 'school_term_id');
    }

    public function selection(): BelongsTo
    {
        return $this->belongsTo(Selection::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function isReady(): bool
    {
        return $this->status === self::STATUS_READY;
    }

    public function isFailed(): bool
    {
        return $this->status === self::STATUS_ERROR;
    }

    public function isGenerating(): bool
    {
        return $this->status === self::STATUS_GENERATING;
    }

    public function markReady(string $filePath, ?string $fileName = null): void
    {
        $this->forceFill([
            'status' => self::STATUS_READY,
            'file_path' => $filePath,
            'file_name' => $fileName ?? $this->file_name,
            'error_message' => null,
            'completed_at' => now(),
        ])->save();
    }

    public function markFailed(string|Throwable $error): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;

        $this->forceFill([
            'status' => self::STATUS_ERROR,
            'error_message' => mb_substr($message !== '' ? $message : 'Falha ao gerar o documento.', 0, 2000),
            'completed_at' => now(),
        ])->save();
    }

    public function absolutePath(): ?string
    {
        if ($this->file_path === null || $this->file_path === '') {
            return null;
        }

        return storage_path('app/'.ltrim($this->file_path, '/'));
    }
}
