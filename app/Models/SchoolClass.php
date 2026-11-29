<?php

namespace App\Models;

use App\Enums\SchoolTermStatus;
use App\Services\Replicado\ReplicadoGateway;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\SchoolTerm;
use App\Models\Instructor;
use App\Models\ClassSchedule;
use App\Models\Department;
use App\Models\Requisition;
use App\Models\Enrollment;
use App\Models\Selection;
use Carbon\Carbon;

class SchoolClass extends Model
{
    use HasFactory;

    protected $fillable = [
        'codtur',
        'tiptur',
        'nomdis',
        'coddis',
        'dtainitur',
        'dtafimtur',
        'school_term_id',
        'department_id',
    ];

    protected $casts = [
        'dtainitur' => 'date:d/m/Y',
        'dtafimtur' => 'date:d/m/Y',
    ];

    public function setDtainiturAttribute($value)
    {
        $this->attributes['dtainitur'] = Carbon::createFromFormat('d/m/Y', $value);
    }

    public function setDtafimturAttribute($value)
    {
        $this->attributes['dtafimtur'] = Carbon::createFromFormat('d/m/Y', $value);
    }

    public function getDtainiturAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getDtafimturAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function schoolterm()
    {
        return $this->belongsTo(SchoolTerm::class, "school_term_id");
    }

    public function department()
    {
        return $this->belongsTo(Department::class, "department_id");
    }

    public function instructors()
    {
        return $this->belongsToMany(Instructor::class);
    }

    public function classschedules()
    {
        return $this->belongsToMany(ClassSchedule::class);
    }

    public function requisition(){
        return $this->hasOne(Requisition::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function selections()
    {
        return $this->hasMany(Selection::class);
    }

    public static function whereInOpenSchoolTerm()
    {
        return SchoolClass::whereHas('schoolterm', function($query){
            $query->where('status', SchoolTermStatus::EmAndamento->value);
        });
    }

    public function getEnrollmentByStudent(Student $student)
    {
        return $this->enrollments()->where(['student_id'=>$student->id])->first();
    }

    public function isStudentEnrolled(Student $student)
    {
        if($this->enrollments){
            foreach($this->enrollments as $enrollment){
                if($enrollment->student == $student){
                    return true;
                }
            }
        }
        return false;
    }

    public function isSchoolTermOpen(){
        return $this->schoolterm->status_enum?->isAndamento() === true;
    }

    public function isRequisitionPeriod()
    {
        $start = Carbon::createFromFormat('d/m/Y', $this->schoolterm->start_date_requisitions)->startOfDay();
        $end = Carbon::createFromFormat('d/m/Y', $this->schoolterm->end_date_requisitions)->endOfDay();

        return ($start <= now() and $end >= now());
    }

    public function isInstructor($codpes){
        foreach($this->instructors as $instructor){
            if($instructor->codpes == $codpes){
                return true;
            }
        }
        return false;
    }

    public static function getDisciplinesFromReplicadoBySchoolTermAndInstructor(SchoolTerm $st, Instructor $instructor)
    {
        return app(ReplicadoGateway::class)->disciplinesBySchoolTermAndInstructor($st, $instructor);
    }

    public static function getDisciplinesFromReplicadoByInstitute($sglund){
        return app(ReplicadoGateway::class)->disciplinesByInstitute((string) $sglund);
    }

    public static function getFromReplicadoBySchoolTerm(SchoolTerm $schoolTerm)
    {
        return app(ReplicadoGateway::class)->schoolClassesBySchoolTerm($schoolTerm);
    }


    public function calcEstimadedEnrollment()
    {
        return app(ReplicadoGateway::class)->estimatedEnrollment((string) $this->coddis, (string) $this->codtur);
    }
}
