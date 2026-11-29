<?php

namespace App\Models;

use Znck\Eloquent\Traits\BelongsToThrough;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Selection;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;

class SelfEvaluation extends Model
{
    use HasFactory;
    use BelongsToThrough;


    protected $fillable = [
        'selection_id',
        'student_amount',
        'homework_amount',
        'secondary_activity',
        'workload',
        'workload_reason',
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

    public function getWorkloadAsString()
    {
        $workloadAsString = [0=>"Pesado", 1=>"Razoável", 2=>"Leve"];

        return $workloadAsString[$this->workload];
    }
}
