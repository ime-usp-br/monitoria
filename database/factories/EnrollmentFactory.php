<?php

namespace Database\Factories;

use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

class EnrollmentFactory extends Factory
{
    public function definition()
    {
        return [
            'school_class_id' => SchoolClass::factory(),
            'student_id' => Student::factory(),
            'voluntario' => false,
            'disponibilidade_diurno' => true,
            'disponibilidade_noturno' => false,
            'preferencia_horario' => 'Manhã',
            'observacoes' => null,
        ];
    }
}
