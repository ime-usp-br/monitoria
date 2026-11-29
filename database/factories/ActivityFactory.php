<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ActivityFactory extends Factory
{
    public function definition()
    {
        return [
            'description' => $this->faker->unique()->randomElement([
                'Atendimento a alunos',
                'Correção de listas de exercícios',
                'Fiscalização de provas',
            ]).' '.$this->faker->unique()->numberBetween(1, 999999),
        ];
    }
}
