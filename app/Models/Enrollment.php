<?php

namespace App\Models;

use App\Services\SchoolTermLocator;
use App\Enums\SelectionStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\Selection;

class Enrollment extends Model
{
    use HasFactory;

    protected $fillable = [
        'school_class_id',
        'student_id',
        'voluntario',
        'disponibilidade_diurno',
        'disponibilidade_noturno',
        'preferencia_horario',
        'observacoes',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function schoolclass()
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }

    public function selection()
    {
        return $this->hasOne(Selection::class)->latestOfMany();
    }

    public function selections()
    {
        return $this->hasMany(Selection::class);
    }

    /**
     * Linhas lógicas de disciplina: a vigente ocupa o limite; as históricas
     * preservam preterições e recusas sem apagar a inscrição.
     */
    public function disciplineRecords(): HasMany
    {
        return $this->hasMany(EnrollmentDiscipline::class);
    }

    public function currentDiscipline(): HasOne
    {
        return $this->hasOne(EnrollmentDiscipline::class)->where('vigente', 1);
    }

    public function isCurrentDiscipline(): bool
    {
        return $this->currentDiscipline()->exists();
    }

    public function hasSelectionHistory(): bool
    {
        return $this->selections()->exists();
    }

    public function others_scholarships()
    {
        return $this->morphToMany(
            Scholarship::class,
            'model',
            'model_has_scholarships',
            'model_id',
            'scholarship_id',
        );
    }

    public function hasOtherSelectionInOpenSchoolTerm()
    {
        $schoolclass_id = $this->school_class_id;
        $term = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$term){
            return 0;
        }

        return $this->student->selections()->whereHas('schoolclass', function ($query) use ($schoolclass_id, $term){
            return $query->where('id', '!=', $schoolclass_id)
                         ->whereBelongsTo($term);
        })->whereIn('sitatl', SelectionStatus::activeValues())->first() ? 1 : 0;
    }
}
