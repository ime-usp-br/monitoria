<?php

namespace App\Services\Reports;

use App\Enums\SelectionStatus;
use App\Models\Course;
use App\Models\SchoolClass;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\User;
use App\Services\DepartmentScope;
use Illuminate\Support\Facades\DB;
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

    /**
     * Linha de agrupamento para turmas cujo departamento está fora dos quatro
     * departamentos oficiais (RGN-019/CTN-027). O escopo é explícito e nunca
     * omite turmas reais (RRS-008).
     */
    public const OTHER_DEPARTMENT_KEY = 'OUTROS';

    public const OTHER_DEPARTMENT_NAME = 'Outros/Interdepartamental';

    public function forTerm(SchoolTerm $term, ?User $viewer = null): ReportData
    {
        // INV-003/RGN-012: Membro de Comissão só enxerga o próprio
        // departamento. Sem Instructor vinculado, o relatório é vazio.
        if ($viewer !== null && DepartmentScope::restrictsToDepartment($viewer)) {
            $departmentId = DepartmentScope::departmentIdFor($viewer);

            $classes = $departmentId === null
                ? collect()
                : SchoolClass::where('school_term_id', $term->getKey())
                    ->where('department_id', $departmentId)
                    ->with([
                        'department',
                        'requisitions.instructor',
                        'requisitions.activities',
                        'selections.student',
                        'selections.enrollment',
                        'enrollments.student',
                    ])
                    ->get();
        } else {
            $classes = SchoolClass::where('school_term_id', $term->getKey())
                ->with([
                    'department',
                    'requisitions.instructor',
                    'requisitions.activities',
                    'selections.student',
                    'selections.enrollment',
                    'enrollments.student',
                ])
                ->get();
        }

        $coursesByStudent = Course::where('schoolterm_id', $term->getKey())
            ->get()
            ->groupBy('student_id');

        $departments = [];
        $internalTables = [];
        $externalTables = [];

        $officialAbbreviations = array_keys(self::DEPARTMENTS);
        $otherClasses = $classes->reject(
            fn (SchoolClass $class) => in_array(
                $this->departmentAbbreviation($class),
                $officialAbbreviations,
                true
            )
        );

        $departmentDefinitions = self::DEPARTMENTS + [
            self::OTHER_DEPARTMENT_KEY => self::OTHER_DEPARTMENT_NAME,
        ];

        foreach ($departmentDefinitions as $abbreviation => $name) {
            $departmentClasses = $abbreviation === self::OTHER_DEPARTMENT_KEY
                ? $otherClasses
                : $classes->filter(
                    fn (SchoolClass $class) => $this->departmentAbbreviation($class) === $abbreviation
                );

            $departmentSelections = $this->classifySelections(
                $departmentClasses->flatMap(fn (SchoolClass $class) => $class->selections)
            );

            $departments[$abbreviation] = [
                'name' => $name,
                'classes' => $departmentClasses->count(),
                'requested' => (int) $departmentClasses->sum(fn (SchoolClass $class) => $this->referenceRequestedNumber($class)),
                'enrollments' => (int) $departmentClasses->sum(fn (SchoolClass $class) => $class->enrollments->count()),
                'elected' => $departmentSelections['elected']->count(),
                'pending' => $departmentSelections['pending']->count(),
                'refused' => $departmentSelections['refused']->count(),
            ];

            $internalTables[$abbreviation] = $this->internalRows($departmentClasses, $coursesByStudent);
            $externalTables[$abbreviation] = $this->externalRows($departmentClasses);
        }

        $totalsSelections = $this->classifySelections(
            $classes->flatMap(fn (SchoolClass $class) => $class->selections)
        );
        $totalEnrollments = $classes->sum(fn (SchoolClass $class) => $class->enrollments->count());
        $totalStudents = $classes->flatMap(
            fn (SchoolClass $class) => $class->enrollments->pluck('student_id')
        )->unique()->count();

        $totals = [
            'classes' => $classes->count(),
            'requested' => (int) $classes->sum(fn (SchoolClass $class) => $this->referenceRequestedNumber($class)),
            'enrollments' => $totalEnrollments,
            'students' => $totalStudents,
            'elected' => $totalsSelections['elected']->count(),
            'pending' => $totalsSelections['pending']->count(),
            'refused' => $totalsSelections['refused']->count(),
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
            graphData: $this->graphData($term),
        );
    }

    /**
     * Agregados usados pelos gráficos do relatório.
     *
     * Os gráficos são gerados por um processo Python que recebe este payload
     * em arquivo e não consulta o banco: a única via de dados do relatório é
     * este DTO PHP (DOS-023/DTC-012). A série histórica é composta apenas de
     * contagens agregadas, sem PII.
     *
     * @return array{history: array<int, array<string, mixed>>, courses: array<int, array<string, mixed>>}
     */
    private function graphData(SchoolTerm $term): array
    {
        $electedStatuses = array_values(array_unique([
            SelectionStatus::Ativo->value,
            SelectionStatus::Concluido->value,
            'Concluido',
        ]));

        $history = DB::table('selections')
            ->join('school_classes', 'school_classes.id', '=', 'selections.school_class_id')
            ->join('departments', 'departments.id', '=', 'school_classes.department_id')
            ->join('school_terms', 'school_terms.id', '=', 'selections.school_term_id')
            ->whereIn('selections.sitatl', $electedStatuses)
            ->selectRaw('school_terms.year as year, school_terms.period as period, departments.nomabvset as department, COUNT(*) as elected')
            ->groupBy('school_terms.year', 'school_terms.period', 'departments.nomabvset')
            ->orderBy('school_terms.year')
            ->orderBy('school_terms.period')
            ->get()
            ->map(static fn ($row): array => [
                'year' => (int) $row->year,
                'period' => (string) $row->period,
                'department' => (string) $row->department,
                'elected' => (int) $row->elected,
            ])
            ->all();

        $courses = Course::where('schoolterm_id', $term->getKey())
            ->get()
            ->map(function (Course $course): array {
                return [
                    'tipo' => $this->isPos($course->nomcur) ? 'Pós Graduação' : 'Graduação',
                    'local' => (string) $course->sglund === 'IME' ? 'IME' : 'Fora do IME',
                ];
            })
            ->countBy(static fn (array $course): string => $course['tipo'].'|'.$course['local'])
            ->map(static function (int $count, string $key): array {
                [$tipo, $local] = explode('|', $key, 2);

                return ['tipo' => $tipo, 'local' => $local, 'count' => $count];
            })
            ->values()
            ->all();

        return ['history' => $history, 'courses' => $courses];
    }

    private function internalRows($classes, $coursesByStudent): array
    {
        $rows = [];

        foreach ($classes as $class) {
            $classified = $this->classifySelections($class->selections);

            if ($classified['elected']->isEmpty()
                && $classified['pending']->isEmpty()
                && $classified['refused']->isEmpty()) {
                continue;
            }

            $map = fn (Selection $selection) => [
                'name' => (string) ($selection->student?->nome_exibicao ?? ''),
                'voluntary' => (bool) ($selection->enrollment?->voluntario ?? false),
                'course' => (string) ($coursesByStudent->get($selection->student_id)?->first()?->nomcur ?? 'Não Encontrado'),
            ];

            $reference = $class->requisitions->first();

            $rows[] = [
                'coddis' => (string) $class->coddis,
                'codtur' => (string) $class->codtur,
                'nomdis' => (string) $class->nomdis,
                'requisition_id' => $reference?->getKey(),
                'requested' => (int) ($reference?->requested_number ?? 0),
                'instructor' => (string) ($reference?->instructor?->getNomAbrev() ?? ''),
                'elected' => $classified['elected']->map($map)->values()->all(),
                'pending' => $classified['pending']->map($map)->values()->all(),
                'refused' => $classified['refused']->map($map)->values()->all(),
            ];
        }

        return $rows;
    }

    private function externalRows($classes): array
    {
        $rows = [];

        foreach ($classes as $class) {
            $classified = $this->classifySelections($class->selections);

            if ($classified['elected']->isEmpty()
                && $classified['pending']->isEmpty()
                && $classified['refused']->isEmpty()) {
                continue;
            }

            $reference = $class->requisitions->first();

            $rows[] = [
                'coddis' => (string) $class->coddis,
                'codtur' => (string) $class->codtur,
                'nomdis' => (string) $class->nomdis,
                'requisition_id' => $reference?->getKey(),
                'activities' => $reference?->activities?->pluck('description')->map(fn ($value) => (string) $value)->values()->all() ?? [],
                'requested' => (int) ($reference?->requested_number ?? 0),
                'elected' => $classified['elected']->count(),
                'pending' => $classified['pending']->count(),
                'refused' => $classified['refused']->count(),
            ];
        }

        return $rows;
    }

    /**
     * Número solicitado da solicitação de referência da turma (RGN-011).
     * A agregação por turma usa sempre a mesma referência do detalhamento.
     */
    private function referenceRequestedNumber(SchoolClass $class): int
    {
        return (int) ($class->requisitions->first()?->requested_number ?? 0);
    }

    /**
     * Sigla departamental normalizada; ausência de departamento também cai em
     * "Outros/Interdepartamental" em vez de desaparecer do relatório.
     */
    private function departmentAbbreviation(SchoolClass $class): ?string
    {
        $abbreviation = strtoupper(trim((string) $class->department?->nomabvset));

        return $abbreviation === '' ? null : $abbreviation;
    }

    /**
     * Separa as seleções pela semântica oficial de "monitor eleito" (RGN-010):
     * eleitos são exclusivamente `Ativo` e `Concluído`; pendentes e recusados
     * ficam em séries próprias e nunca entram no total de eleitos.
     *
     * @param  iterable<int, Selection>  $selections
     * @return array{elected: \Illuminate\Support\Collection<int, Selection>, pending: \Illuminate\Support\Collection<int, Selection>, refused: \Illuminate\Support\Collection<int, Selection>}
     */
    private function classifySelections(iterable $selections): array
    {
        $elected = collect();
        $pending = collect();
        $refused = collect();

        foreach ($selections as $selection) {
            $status = $selection->status_enum;

            if ($status === SelectionStatus::Ativo || $status === SelectionStatus::Concluido) {
                $elected->push($selection);
            } elseif ($status === SelectionStatus::AguardandoConfirmacao) {
                $pending->push($selection);
            } elseif ($status === SelectionStatus::Recusado) {
                $refused->push($selection);
            }
        }

        return ['elected' => $elected, 'pending' => $pending, 'refused' => $refused];
    }

    private function tutorSummary(SchoolTerm $term, $classes, $coursesByStudent): array
    {
        $tutors = $classes->flatMap(
            fn (SchoolClass $class) => $this->classifySelections($class->selections)['elected']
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
