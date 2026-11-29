<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Student;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;

class Frequency extends Model
{
    use HasFactory;

    protected $fillable = [
        'school_class_id',
        'school_term_id',
        'student_id',
        'month',
        'registered',
    ];

    protected $casts = [
        'registered' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (Frequency $frequency) {
            if (! $frequency->school_term_id && $frequency->school_class_id) {
                $frequency->school_term_id = SchoolClass::whereKey($frequency->school_class_id)
                    ->value('school_term_id');
            }
        });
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

    public static function createFromSelection(Selection $selection)
    {
        $term = $selection->schoolclass->schoolterm;
        $months = $term->period == "1° Semestre" ? [3,4,5,6] : [8,9,10,11];

        $frequencies = [];

        foreach($months as $month){
            $frequency = new Frequency;

            $frequency->schoolclass()->associate($selection->schoolclass);
            $frequency->schoolterm()->associate($term);
            $frequency->student()->associate($selection->student);
            $frequency->month = $month;

            $frequency->save();

            array_push($frequencies, $frequency);
        }

        return $frequencies;
    }
}
