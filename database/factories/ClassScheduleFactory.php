<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ClassScheduleFactory extends Factory
{
    public function definition()
    {
        $hour = $this->faker->unique()->numberBetween(6, 22);

        return [
            'diasmnocp' => $this->faker->randomElement(['seg', 'ter', 'qua', 'qui', 'sex']),
            'horent' => sprintf('%02d:00', $hour),
            'horsai' => sprintf('%02d:50', $hour),
        ];
    }
}
