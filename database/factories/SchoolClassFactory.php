<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\SchoolTerm;
use Illuminate\Database\Eloquent\Factories\Factory;

class SchoolClassFactory extends Factory
{
    public function definition()
    {
        return [
            'school_term_id' => SchoolTerm::factory(),
            'department_id' => Department::factory(),
            'codtur' => $this->faker->unique()->numerify('######'),
            'coddis' => 'MAC'.$this->faker->unique()->numerify('####'),
            'nomdis' => 'Disciplina '.$this->faker->words(3, true),
            'tiptur' => 'Teoria',
            'dtainitur' => now()->subMonths(3)->format('d/m/Y'),
            'dtafimtur' => now()->addMonths(1)->format('d/m/Y'),
        ];
    }
}
