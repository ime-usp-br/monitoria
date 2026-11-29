<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class DepartmentFactory extends Factory
{
    public function definition()
    {
        return [
            'codset' => $this->faker->unique()->numberBetween(1000, 99999),
            'nomabvset' => strtoupper($this->faker->unique()->lexify('???')),
            'nomset' => 'Departamento '.$this->faker->words(3, true),
            'sglund' => 'IME',
            'nomund' => 'Instituto de Matemática e Estatística',
        ];
    }
}
