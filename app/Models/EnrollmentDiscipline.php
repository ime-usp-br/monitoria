<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Linha lógica de inscrição por disciplina (DOS-026 / RGN-017).
 *
 * `vigente = 1` identifica a inscrição que ocupa o limite do aluno;
 * `vigente = null` preserva a linha como histórica (preterida ou liberada
 * após `Recusado`), sem apagar a inscrição nem a seleção associada.
 */
class EnrollmentDiscipline extends Model
{
    use HasFactory;

    protected $table = 'enrollment_disciplines';

    protected $fillable = [
        'enrollment_id',
        'discipline_id',
        'student_id',
        'school_term_id',
        'vigente',
    ];

    protected $casts = [
        'vigente' => 'boolean',
    ];

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'enrollment_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function schoolTerm(): BelongsTo
    {
        return $this->belongsTo(SchoolTerm::class, 'school_term_id');
    }

    /**
     * Registra a inscrição como a linha lógica vigente da disciplina.
     *
     * A linha vigente anterior da mesma disciplina/período é rebaixada para
     * histórica em vez de ser apagada, mantendo o rastro de preterição ou de
     * recusa (RGN-017).
     */
    public static function recordCurrent(Enrollment $enrollment): self
    {
        $schoolclass = SchoolClass::query()->find($enrollment->school_class_id);

        $coddis = $schoolclass?->coddis;
        $termId = $schoolclass?->school_term_id;

        if (! $coddis || ! $termId) {
            throw new \RuntimeException('Inscrição sem disciplina ou período não pode ser registrada logicamente.');
        }

        self::query()
            ->where('student_id', $enrollment->student_id)
            ->where('school_term_id', $termId)
            ->where('discipline_id', $coddis)
            ->where('vigente', 1)
            ->where('enrollment_id', '!=', $enrollment->getKey())
            ->update(['vigente' => null]);

        return self::updateOrCreate(
            [
                'enrollment_id' => $enrollment->getKey(),
                'discipline_id' => $coddis,
            ],
            [
                'student_id' => $enrollment->student_id,
                'school_term_id' => $termId,
                'vigente' => 1,
            ]
        );
    }

    /**
     * Rebaixa a linha para histórica, liberando o limite sem apagar dados.
     */
    public static function releaseForRecusal(?int $enrollmentId): void
    {
        if ($enrollmentId === null) {
            return;
        }

        self::query()
            ->where('enrollment_id', $enrollmentId)
            ->where('vigente', 1)
            ->update(['vigente' => null]);
    }

    public static function currentForStudentDiscipline(int $studentId, int $termId, string $coddis): ?self
    {
        return self::query()
            ->where('student_id', $studentId)
            ->where('school_term_id', $termId)
            ->where('discipline_id', $coddis)
            ->where('vigente', 1)
            ->first();
    }
}
