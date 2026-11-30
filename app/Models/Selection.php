<?php

namespace App\Models;

use Znck\Eloquent\Traits\BelongsToThrough;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SelfEvaluation;
use App\Models\SchoolTerm;
use App\Enums\SelectionStatus;
use Carbon\Carbon;


class Selection extends Model
{
    use HasFactory;
    use BelongsToThrough;

    public const MOTIVO_SEM_INSCRICAO = 'eleicao_sem_inscricao';

    public const DEFAULT_STATUS = SelectionStatus::AguardandoConfirmacao->value;

    protected $fillable = [
        'student_id',
        'school_class_id',
        'school_term_id',
        'enrollment_id',
        'requisition_id',
        'selecionado_sem_inscricao',
        'motivo_sem_inscricao',
        'codpescad',# Código da Pessoal que Cadastrou
        'dtafimvin',# Data Fim Vinculo
        'sitatl',# Situação Atual - Aguardando Confirmação, Recusado, Ativo, Concluído e Desligado
        'motdes',# Motivo do Desligamento
        'confirm_sent_at',
        'confirmed_at',
        'declined_at',
    ];

    protected $casts = [
        'dtafimvin' => 'date:d/m/Y',
        'selecionado_sem_inscricao' => 'boolean',
        'confirm_sent_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'declined_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Selection $selection) {
            if (! $selection->school_term_id && $selection->school_class_id) {
                $selection->school_term_id = SchoolClass::whereKey($selection->school_class_id)
                    ->value('school_term_id');
            }

            if (! $selection->sitatl) {
                $selection->sitatl = self::DEFAULT_STATUS;
            }
        });
    }

    /**
     * Chave lógica da eleição: (student_id, school_class_id, school_term_id).
     * Deve ser consultada sob lock para serializar submissões concorrentes.
     */
    public static function findByElectionKey(
        int $studentId,
        int $schoolClassId,
        int $schoolTermId,
        bool $lockForUpdate = false
    ): ?self {
        return static::query()
            ->where('student_id', $studentId)
            ->where('school_class_id', $schoolClassId)
            ->where('school_term_id', $schoolTermId)
            ->orderByDesc('id')
            ->when($lockForUpdate, static fn ($query) => $query->lockForUpdate())
            ->first();
    }

    public function getStatusEnumAttribute(): ?SelectionStatus
    {
        return SelectionStatus::fromLegacy($this->attributes['sitatl'] ?? null);
    }

    public function getVigenteAttribute(): ?int
    {
        if (array_key_exists('vigente', $this->attributes) && $this->attributes['vigente'] !== null) {
            return (int) $this->attributes['vigente'];
        }

        return $this->status_enum?->isVigente() ? 1 : null;
    }

    public function isVigente(): bool
    {
        return $this->vigente === 1;
    }

    public function isOverdueConfirmation(): bool
    {
        if (! $this->confirm_sent_at || $this->status_enum !== SelectionStatus::AguardandoConfirmacao) {
            return false;
        }

        return $this->confirm_sent_at->copy()->addDays(3)->isPast();
    }

    public function setDtafimvinAttribute($value)
    {
        $this->attributes['dtafimvin'] = Carbon::createFromFormat('d/m/Y', $value);
    }

    public function getDtafimvinAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function schoolclass()
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }

    public function enrollment()
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function requisition()
    {
        return $this->belongsTo(Requisition::class);
    }

    public function certificateRequests()
    {
        return $this->hasMany(CertificateRequest::class);
    }

    public function selfevaluation()
    {
        return $this->hasOne(SelfEvaluation::class);
    }

    public function instructorevaluation()
    {
        return $this->hasOne(InstructorEvaluation::class);
    }

    public function schoolterm()
    {
        return $this->belongsToThrough(SchoolTerm::class, SchoolClass::class);
    }
}