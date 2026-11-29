<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SchoolTermFactory extends Factory
{
    public function definition()
    {
        return [
            'year' => $this->faker->unique()->numberBetween(2000, 2100),
            'period' => $this->faker->randomElement(['1° Semestre', '2° Semestre']),
            'status' => 'Encerrado',
            'max_enrollments' => 5,
            'public_notice_file_path' => 'editais/ficticio.pdf',
            'started_at' => now()->subMonths(4)->format('d/m/Y'),
            'finished_at' => now()->addMonths(2)->format('d/m/Y'),
            'start_date_requisitions' => now()->subMonths(5)->format('d/m/Y'),
            'end_date_requisitions' => now()->subMonths(4)->format('d/m/Y'),
            'start_date_enrollments' => now()->subMonths(3)->format('d/m/Y'),
            'end_date_enrollments' => now()->subMonths(2)->format('d/m/Y'),
            'start_date_evaluations' => now()->addMonth()->format('d/m/Y'),
            'end_date_evaluations' => now()->addMonths(2)->format('d/m/Y'),
        ];
    }
}
