<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Enums\SelectionStatus;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\User;
use App\Support\CalendarWindow;

class Frequency extends Model
{
    use HasFactory;

    protected $fillable = [
        'school_class_id',
        'school_term_id',
        'student_id',
        'selection_id',
        'month',
        'year',
        'registered',
        'actor_user_id',
        'actor_codpes',
        'actor_name',
        'actor_role',
        'registered_at',
    ];

    protected $casts = [
        'registered' => 'boolean',
        'year' => 'integer',
        'registered_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Frequency $frequency) {
            if (! $frequency->school_term_id && $frequency->school_class_id) {
                $frequency->school_term_id = SchoolClass::whereKey($frequency->school_class_id)
                    ->value('school_term_id');
            }

            if (! $frequency->year && $frequency->school_term_id) {
                $frequency->year = SchoolTerm::whereKey($frequency->school_term_id)->value('year');
            }

            if (
                ! $frequency->selection_id
                && $frequency->student_id
                && $frequency->school_class_id
                && $frequency->school_term_id
            ) {
                $frequency->selection_id = static::deterministicSelectionId($frequency);
            }
        });
    }

    /**
     * Só deriva o vínculo quando ele é inequívoco. Zero ou múltiplas seleções
     * eleitas exigem vínculo explícito (ou quarentena no backfill legado).
     */
    private static function deterministicSelectionId(Frequency $frequency): ?int
    {
        $candidates = Selection::query()
            ->where('student_id', $frequency->student_id)
            ->where('school_class_id', $frequency->school_class_id)
            ->where('school_term_id', $frequency->school_term_id)
            ->whereIn('sitatl', [
                SelectionStatus::Ativo->value,
                SelectionStatus::Concluido->value,
                'Concluido',
            ])
            ->orderBy('id')
            ->pluck('id');

        return $candidates->count() === 1 ? (int) $candidates->first() : null;
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class, 'school_term_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, "student_id");
    }

    public function schoolclass()
    {
        return $this->belongsTo(SchoolClass::class, "school_class_id");
    }

    public function selection()
    {
        return $this->belongsTo(Selection::class, 'selection_id');
    }

    /**
     * Conta autenticada responsável pela última alteração de presença.
     * Registros feitos por link assinado não têm usuário; a autoria fica no
     * `actor_codpes`/`actor_name`/`actor_role` da própria frequência.
     */
    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @param  array{actor_user_id: int|null, actor_codpes: string, actor_name: string, actor_role: string}  $actor
     */
    public function recordActor(array $actor): self
    {
        $this->actor_user_id = $actor['actor_user_id'];
        $this->actor_codpes = $actor['actor_codpes'];
        $this->actor_name = $actor['actor_name'];
        $this->actor_role = $actor['actor_role'];
        $this->registered_at = CalendarWindow::now();

        return $this;
    }

    /**
     * Cria/reaproveita as frequências do vínculo (RGN-004 / CTN-006).
     *
     * Na reposição após desligamento as linhas já existentes do mesmo aluno e
     * turma são reaproveitadas: recebem o novo `selection_id` e o ano do
     * período, sem recriar meses nem colidir com
     * UNIQUE(student_id, school_class_id, month). Só meses ausentes são
     * criados.
     *
     * @return array<int, Frequency>
     */
    public static function createFromSelection(Selection $selection)
    {
        $term = $selection->schoolclass->schoolterm;
        $months = $term->period == "1° Semestre" ? [3,4,5,6] : [8,9,10,11];

        $existing = static::query()
            ->where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->whereIn('month', $months)
            ->orderBy('month')
            ->get()
            ->keyBy('month');

        $frequencies = [];

        foreach($months as $month){
            $frequency = $existing->get($month);

            if (! $frequency) {
                $frequency = new Frequency;
                $frequency->month = $month;
            }

            $frequency->schoolclass()->associate($selection->schoolclass);
            $frequency->schoolterm()->associate($term);
            $frequency->student()->associate($selection->student);
            $frequency->selection()->associate($selection);
            $frequency->year = $term->year;

            $frequency->save();

            array_push($frequencies, $frequency);
        }

        return $frequencies;
    }
}
