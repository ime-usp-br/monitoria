<?php

namespace Database\Factories;

use App\Models\Requisition;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

class RecommendationFactory extends Factory
{
    public function definition()
    {
        return [
            'student_id' => Student::factory(),
            'requisition_id' => Requisition::factory(),
        ];
    }
}
