<?php

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\Requisition;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

class SelectionFactory extends Factory
{
    public function definition()
    {
        return [
            'student_id' => Student::factory(),
            'school_class_id' => SchoolClass::factory(),
            'enrollment_id' => Enrollment::factory(),
            'requisition_id' => Requisition::factory(),
            'selecionado_sem_inscricao' => false,
            'codpescad' => 1,
            'sitatl' => 'Concluido',
            'motdes' => null,
        ];
    }
}
