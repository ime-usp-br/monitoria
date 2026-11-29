<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class StudentFactory extends Factory
{
    public function definition()
    {
        return [
            'codpes' => $this->faker->unique()->numerify('1#######'),
            'nompes' => $this->faker->unique()->name(),
            'codema' => $this->faker->unique()->safeEmail(),
        ];
    }
}
