<?php

namespace App\Models;

use Znck\Eloquent\Traits\BelongsToThrough;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\Enrollment;
use App\Models\Instructor;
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

    /**
     * Cargo congelado no snapshot de autoria documental (RGN-008).
     */
    public const RESPONSIBLE_ROLE = 'Docente';

    protected $fillable = [
        'student_id',
        'school_class_id',
        'school_term_id',
        'enrollment_id',
        'requisition_id',
        'instructor_id',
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

            // O docente principal é designado e congelado na seleção. A
            // transferência posterior da solicitação não reescreve este
            // vínculo (RGN-008 / INV-008).
            if (! $selection->instructor_id && $selection->requisition_id) {
                $selection->instructor_id = Requisition::whereKey($selection->requisition_id)
                    ->value('instructor_id');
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

    public function instructor()
    {
        return $this->belongsTo(Instructor::class, 'instructor_id');
    }

    /**
     * Docente principal congelado na seleção; documentos legados sem o
     * snapshot usam a solicitação apenas como evidência de compatibilidade.
     */
    public function responsibleInstructor(): ?Instructor
    {
        if ($this->instructor_id) {
            return $this->instructor ?? Instructor::find($this->instructor_id);
        }

        return $this->requisition?->instructor;
    }

    /**
     * @return array{instructor_id: int|null, instructor_name_snapshot: string|null, instructor_role_snapshot: string|null}
     */
    public function responsibleInstructorSnapshot(): array
    {
        $instructor = $this->responsibleInstructor();

        return [
            'instructor_id' => $instructor?->getKey(),
            'instructor_name_snapshot' => $instructor?->nome_exibicao ?: $instructor?->nompes,
            'instructor_role_snapshot' => $instructor ? self::RESPONSIBLE_ROLE : null,
        ];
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