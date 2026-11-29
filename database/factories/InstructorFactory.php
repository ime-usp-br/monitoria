<?php

namespace Database\Factories;

use App\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

class InstructorFactory extends Factory
{
    public function definition()
    {
        return [
            'department_id' => Department::factory(),
            'codpes' => $this->faker->unique()->numerify('2#######'),
            'nompes' => $this->faker->unique()->name(),
            'codema' => $this->faker->unique()->safeEmail(),
        ];
    }
}
