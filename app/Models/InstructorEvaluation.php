<?php

namespace App\Models;

use Znck\Eloquent\Traits\BelongsToThrough;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Selection;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Instructor;
use App\Models\Requisition;

class InstructorEvaluation extends Model
{
    use HasFactory;
    use BelongsToThrough;

    public static $eval_as_string = [
        0=>"Ótimo",
        1=>'Bom',
        2=>'Regular'
    ];

    protected $fillable = [
        'selection_id',
        'instructor_id',
        'instructor_name_snapshot',
        'instructor_role_snapshot',
        'ease_of_contact',
        'efficiency',
        'reliability',
        'overall',
        'comments',
    ];

    public function selection()
    {
        return $this->belongsTo(Selection::class, "selection_id");
    }

    public function student()
    {
        return $this->belongsToThrough(Student::class, Selection::class);
    }

    public function schoolclass()
    {
        return $this->belongsToThrough(SchoolClass::class, Selection::class);
    }

    public function schoolterm()
    {
        return $this->belongsToThrough(SchoolTerm::class, [SchoolClass::class, Selection::class]);
    }

    /**
     * Autoria congelada no snapshot. Documentos legados sem `instructor_id`
     * preservam a antiga derivação pela solicitação apenas para leitura.
     */
    public function instructor()
    {
        if ($this->instructor_id !== null) {
            return $this->belongsTo(Instructor::class, 'instructor_id');
        }

        return $this->belongsToThrough(Instructor::class, [Requisition::class, Selection::class]);
    }

    public function getEaseOfContactAsString()
    {
        return InstructorEvaluation::$eval_as_string[$this->ease_of_contact];
    }

    public function getEfficiencyAsString()
    {
        return InstructorEvaluation::$eval_as_string[$this->efficiency];
    }

    public function getReliabilityAsString()
    {
        return InstructorEvaluation::$eval_as_string[$this->reliability];
    }

    public function getOverallAsString()
    {
        return InstructorEvaluation::$eval_as_string[$this->overall];
    }
}
