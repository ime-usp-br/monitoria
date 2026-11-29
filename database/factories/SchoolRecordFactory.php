<?php

namespace Database\Factories;

use App\Models\SchoolTerm;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

class SchoolRecordFactory extends Factory
{
    public function definition()
    {
        return [
            'student_id' => Student::factory(),
            'schoolterm_id' => SchoolTerm::factory(),
            'file_path' => 'school_records/'.$this->faker->unique()->uuid().'.pdf',
        ];
    }
}
