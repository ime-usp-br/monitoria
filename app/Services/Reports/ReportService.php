<?php

namespace App\Services\Reports;

use App\Models\Course;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use Illuminate\Support\Facades\Storage;

/**
 * Fonte única dos dados dos relatórios semestrais (DEC-19/TEC-12).
 *
 * Toda consulta Eloquent/DB acontece aqui; os templates LaTeX recebem apenas
 * o DTO ReportData.
 */
class ReportService
{
    public const DEPARTMENTS = [
        'MAC' => 'Ciência da Computação',
        'MAP' => 'Matemática Aplicada',
        'MAE' => 'Estatística',
        'MAT' => 'Matemática',
    ];

    public function forTerm(SchoolTerm $term): ReportData
    {
        $classes = SchoolClass::where('school_term_id', $term->getKey())
            ->with([
                'department',
                'requisition.instructor',
                'requisition.activities',
                'selections.student',
                'selections.enrollment',
                'enrollments.student',
            ])
            ->get();

        $coursesByStudent = Course::where('schoolterm_id', $term->getKey())
            ->get()
            ->groupBy('student_id');

        $departments = [];
        $internalTables = [];
        $externalTables = [];

        foreach (self::DEPARTMENTS as $abbreviation => $name) {
            $departmentClasses = $classes->filter(
                fn (SchoolClass $class) => strtoupper((string) $class->department?->nomabvset) === $abbreviation
            );

            $departmentSelections = $departmentClasses->flatMap(
                fn (SchoolClass $class) => $class->selections->where('sitatl', '!=', 'Desligado')
            );

            $departments[$abbreviation] = [
                'name' => $name,
                'classes' => $departmentClasses->count(),
                'requested' => (int) $departmentClasses->sum(fn (SchoolClass $class) => (int) ($class->requisition?->requested_number ?? 0)),
                'enrollments' => (int) $departmentClasses->sum(fn (SchoolClass $class) => $class->enrollments->count()),
                'selections' => $departmentSelections->count(),
            ];

            $internalTables[$abbreviation] = $this->internalRows($departmentClasses, $coursesByStudent);
            $externalTables[$abbreviation] = $this->externalRows($departmentClasses);
        }

        $totalSelections = $classes->sum(fn (SchoolClass $class) => $class->selections->where('sitatl', '!=', 'Desligado')->count());
        $totalEnrollments = $classes->sum(fn (SchoolClass $class) => $class->enrollments->count());
        $totalStudents = $classes->flatMap(
            fn (SchoolClass $class) => $class->enrollments->pluck('student_id')
        )->unique()->count();

        $totals = [
            'classes' => $classes->count(),
            'requested' => (int) $classes->sum(fn (SchoolClass $class) => (int) ($class->requisition?->requested_number ?? 0)),
            'enrollments' => $totalEnrollments,
            'students' => $totalStudents,
            'selections' => $totalSelections,
        ];

        return new ReportData(
            termId: (int) $term->getKey(),
            year: (int) $term->year,
            period: (string) $term->period,
            status: (string) $term->status,
            departments: $departments,
            totals: $totals,
            tutorSummary: $this->tutorSummary($term, $classes, $coursesByStudent),
            internalTables: $internalTables,
            externalTables: $externalTables,
            graphs: $this->graphs((int) $term->getKey()),
        );
    }

    private function internalRows($classes, $coursesByStudent): array
    {
        return $classes
            ->filter(fn (SchoolClass $class) => $class->selections->where('sitatl', '!=', 'Desligado')->isNotEmpty())
            ->map(function (SchoolClass $class) use ($coursesByStudent) {
                $selections = $class->selections
                    ->where('sitatl', '!=', 'Desligado')
                    ->map(fn (Selection $selection) => [
                        'name' => (string) ($selection->student?->nome_exibicao ?? ''),
                        'email' => (string) ($selection->student?->codema ?? ''),
                        'voluntary' => (bool) ($selection->enrollment?->voluntario ?? false),
                        'course' => (string) ($coursesByStudent->get($selection->student_id)?->first()?->nomcur ?? 'Não Encontrado'),
                    ])
                    ->values()
                    ->all();

                return [
                    'coddis' => (string) $class->coddis,
                    'codtur' => (string) $class->codtur,
                    'nomdis' => (string) $class->nomdis,
                    'instructor' => (string) ($class->requisition?->instructor?->getNomAbrev() ?? ''),
                    'instructor_email' => (string) ($class->requisition?->instructor?->codema ?? ''),
                    'selections' => $selections,
                ];
            })
            ->values()
            ->all();
    }

    private function externalRows($classes): array
    {
        return $classes
            ->filter(fn (SchoolClass $class) => $class->selections->where('sitatl', '!=', 'Desligado')->isNotEmpty())
            ->map(fn (SchoolClass $class) => [
                'coddis' => (string) $class->coddis,
                'codtur' => (string) $class->codtur,
                'nomdis' => (string) $class->nomdis,
                'activities' => $class->requisition?->activities?->pluck('description')->map(fn ($value) => (string) $value)->values()->all() ?? [],
                'requested' => (int) ($class->requisition?->requested_number ?? 0),
                'elected' => $class->selections->where('sitatl', '!=', 'Desligado')->count(),
            ])
            ->values()
            ->all();
    }

    private function tutorSummary(SchoolTerm $term, $classes, $coursesByStudent): array
    {
        $tutors = $classes->flatMap(
            fn (SchoolClass $class) => $class->selections->where('sitatl', '!=', 'Desligado')
        )->unique('student_id');

        $courses = $tutors
            ->map(fn (Selection $selection) => $coursesByStudent->get($selection->student_id)?->first())
            ->filter()
            ->values();

        $pos = $courses->filter(fn (Course $course) => $this->isPos($course->nomcur));
        $grad = $courses->filter(fn (Course $course) => ! $this->isPos($course->nomcur));

        $label = 'Dos '.$tutors->count().' monitores ';
        if ($tutors->count() !== $courses->count()) {
            $label .= 'foi possível encontrar o curso de '.$courses->count().' deles, onde ';
        }

        if ($grad->isNotEmpty() && $pos->isEmpty()) {
            $label .= 'todos são alunos de graduação. ';
        } elseif ($grad->isEmpty() && $pos->isNotEmpty()) {
            $label .= 'todos são alunos de pós graduação. ';
        } else {
            $label .= $grad->count().' são alunos de graduação e '.$pos->count().' são alunos de pós-graduação. ';
        }

        $label .= $this->courseDistributionLabel($grad, 'graduação');
        $label .= $this->courseDistributionLabel($pos, 'pós-graduação');

        return [
            'tutors' => $tutors->count(),
            'courses' => $courses->count(),
            'graduation' => $grad->count(),
            'postgraduate' => $pos->count(),
            'label' => trim($label),
        ];
    }

    private function courseDistributionLabel($courses, string $level): string
    {
        if ($courses->isEmpty()) {
            return '';
        }

        $grouped = $courses->groupBy('nomcur')->map(fn ($group) => $group->count())->sort()->reverse();
        $label = 'Os monitores alunos de '.$level.' '.(
            $grouped->count() > 1
                ? 'estão distribuídos em '.$grouped->count().' cursos em que os mais frequentes são '
                : 'são do curso '
        );

        $remaining = min(2, $grouped->count() - 1);
        $first = true;

        foreach ($grouped as $course => $count) {
            if (! $first) {
                $label .= $remaining !== 0 ? ', ' : ' e ';
            }

            $label .= $course.' com '.$count.($count > 1 ? ' monitores' : ' monitor');
            $first = false;

            if ($remaining === 0) {
                $label .= '. ';
                break;
            }

            $remaining--;
        }

        return $label;
    }

    private function isPos(?string $course): bool
    {
        return str_contains((string) $course, 'Doutorado') || str_contains((string) $course, 'Mestrado');
    }

    /**
     * @return array<string, string|null>
     */
    private function graphs(int $termId): array
    {
        $directory = 'graphs/'.$termId;

        $pie = $directory.'/monitorias_pie_'.$termId.'.jpg';
        $departments = $directory.'/monitorias_por_departamento.jpg';

        return [
            'pie' => Storage::disk('local')->exists($pie) ? $pie : null,
            'departments' => Storage::disk('local')->exists($departments) ? $departments : null,
        ];
    }
}
