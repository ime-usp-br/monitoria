<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Collection;
use App\Models\SchoolClass;
use App\Models\SchoolRecord;
use App\Models\Course;
use App\Models\Selection;
use App\Enums\SchoolTermStatus;
use App\Services\SchoolTermLocator;
use App\Support\CalendarWindow;
use Carbon\Carbon;

class SchoolTerm extends Model
{
    use HasFactory;
    use \Staudenmeir\EloquentHasManyDeep\HasRelationships;

    public const DEFAULT_STATUS = SchoolTermStatus::EmPreparacao->value;

    protected $fillable = [
        'year',
        'period',
        'status',
        'max_enrollments',
        'public_notice_file_path',
        'started_at',
        'finished_at',
        'start_date_requisitions',
        'end_date_requisitions',
        'start_date_enrollments',
        'end_date_enrollments',
        'start_date_evaluations',
        'end_date_evaluations',
    ];

    protected $casts = [
        'started_at' => 'date:d/m/Y',
        'finished_at' => 'date:d/m/Y',
        'start_date_requisitions' => 'date:d/m/Y',
        'end_date_requisitions' => 'date:d/m/Y',
        'start_date_enrollments' => 'date:d/m/Y',
        'end_date_enrollments' => 'date:d/m/Y',
        'start_date_evaluations' => 'date:d/m/Y',
        'end_date_evaluations' => 'date:d/m/Y',
    ];    

    public function setStartedAtAttribute($value)
    {
        $this->attributes['started_at'] = Carbon::createFromFormat('d/m/Y', $value)->startOfDay();
    }

    public function setFinishedAtAttribute($value)
    {
        $this->attributes['finished_at'] = Carbon::createFromFormat('d/m/Y', $value)->endOfDay();
    }

    public function setStartDateEvaluationsAttribute($value)
    {
        $this->attributes['start_date_evaluations'] = Carbon::createFromFormat('d/m/Y', $value)->startOfDay();
    }

    public function setEndDateEvaluationsAttribute($value)
    {
        $this->attributes['end_date_evaluations'] = Carbon::createFromFormat('d/m/Y', $value)->endOfDay();
    }

    public function setStartDateRequisitionsAttribute($value)
    {
        $this->attributes['start_date_requisitions'] = Carbon::createFromFormat('d/m/Y', $value)->startOfDay();
    }

    public function setEndDateRequisitionsAttribute($value)
    {
        $this->attributes['end_date_requisitions'] = Carbon::createFromFormat('d/m/Y', $value)->endOfDay();
    }

    public function setStartDateEnrollmentsAttribute($value)
    {
        $this->attributes['start_date_enrollments'] = Carbon::createFromFormat('d/m/Y', $value)->startOfDay();
    }

    public function setEndDateEnrollmentsAttribute($value)
    {
        $this->attributes['end_date_enrollments'] = Carbon::createFromFormat('d/m/Y', $value)->endOfDay();
    }

    public function getStartedAtAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getFinishedAtAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getStartDateEvaluationsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getEndDateEvaluationsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getStartDateRequisitionsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getEndDateRequisitionsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getStartDateEnrollmentsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getEndDateEnrollmentsAttribute($value)
    {
        return $value ? Carbon::parse($value)->format('d/m/Y') : '';
    }

    public function getStatusEnumAttribute(): ?SchoolTermStatus
    {
        return SchoolTermStatus::fromLegacy($this->attributes['status'] ?? null);
    }

    protected static function booted(): void
    {
        static::creating(function (SchoolTerm $term) {
            if (! $term->status) {
                $term->status = self::DEFAULT_STATUS;
            }
        });
    }

    public function schoolclasses()
    {
        return $this->hasMany(SchoolClass::class);
    }

    public function schoolrecords()
    {
        return $this->hasMany(SchoolRecord::class);
    }

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function selections()
    {
        return $this->hasManyThrough(Selection::class, SchoolClass::class);
    }

    public function tutors()
    {
        return $this->hasManyDeepFromRelations($this->selections(), (new Selection())->student())->where("selections.sitatl","!=","Desligado");
    }

    public function getTutorsCourses()
    {
        $courses = [];
        foreach($this->tutors as $tutor){
            $course = $tutor->courses()->whereBelongsTo($this)->first();
            if($course){
                array_push($courses, $tutor->courses()->whereBelongsTo($this)->first());
            }
        }
        return new Collection($courses);

    }

    public static function isRequisitionPeriod()
    {
        return app(SchoolTermLocator::class)->isWindowOpen('solicitacao') ? 1 : 0;
    }

    public static function isEnrollmentPeriod()
    {
        return app(SchoolTermLocator::class)->isWindowOpen('inscricao') ? 1 : 0;
    }

    public static function isEvaluationPeriod()
    {
        return app(SchoolTermLocator::class)->isWindowOpen('avaliacao') ? 1 : 0;
    }

    public function isInEvaluationPeriod()
    {
        if ($this->status_enum !== SchoolTermStatus::EmAndamento) {
            return 0;
        }

        return CalendarWindow::isOpen($this->start_date_evaluations, $this->end_date_evaluations) ? 1 : 0;
    }

    public static function getSchoolTermInRequisitionPeriod()
    {
        return app(SchoolTermLocator::class)->activeWindowFor('solicitacao');
    }

    public static function getSchoolTermInEnrollmentPeriod()
    {
        return app(SchoolTermLocator::class)->activeWindowFor('inscricao');
    }

    public static function getSchoolTermInEvaluationPeriod()
    {
        return app(SchoolTermLocator::class)->activeWindowFor('avaliacao');
    }

    public static function getOpenSchoolTerm()
    {
        return app(SchoolTermLocator::class)->forStage('andamento');
    }

    public static function getLatest()
    {
        $year = SchoolTerm::max("year");
        $period = SchoolTerm::where("year",$year)->max("period");
        return SchoolTerm::where(["year"=>$year,"period"=>$period])->first();
    } 
}
