<?php

namespace App\Models;

use App\Services\Replicado\ReplicadoGateway;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Student;
use App\Models\SchoolTerm;

class Course extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id',
        'schoolterm_id',
        'nomcur',
        'nomund',
        'sglund',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class);
    }

    public static function getCourseFromReplicado(Student $student, SchoolTerm $st)
    {
        return app(ReplicadoGateway::class)->courseFromReplicado($student, $st);
    }
}
