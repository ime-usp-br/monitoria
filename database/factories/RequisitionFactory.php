<?php

namespace Database\Factories;

use App\Models\Instructor;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

class RequisitionFactory extends Factory
{
    public function definition()
    {
        return [
            'instructor_id' => Instructor::factory(),
            'school_class_id' => SchoolClass::factory(),
            'requested_number' => 1,
            'priority' => '1',
            'comments' => $this->faker->sentence(),
        ];
    }
}
