<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Varredura final e somente leitura das invariantes de integridade (ETP-014).
 *
 * As migrations anteriores já reconciliam/quarentenam os casos conhecidos.
 * Esta etapa registra qualquer resíduo que tenha escapado (órfão, duplicata
 * ou grupo de seleção repetido) em schema_quarantine, sem abortar o pipeline
 * e sem excluir linhas. A deduplicação efetiva fica em 000019.
 */
class QuarantineSchemaViolations extends Migration
{
    /**
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const ORPHAN_RELATIONS = [
        'school_classes.school_term_id' => ['school_classes', 'school_term_id', 'school_terms'],
        'school_classes.department_id' => ['school_classes', 'department_id', 'departments'],
        'instructors.department_id' => ['instructors', 'department_id', 'departments'],
        'requisitions.instructor_id' => ['requisitions', 'instructor_id', 'instructors'],
        'requisitions.school_class_id' => ['requisitions', 'school_class_id', 'school_classes'],
        'enrollments.student_id' => ['enrollments', 'student_id', 'students'],
        'enrollments.school_class_id' => ['enrollments', 'school_class_id', 'school_classes'],
        'school_records.student_id' => ['school_records', 'student_id', 'students'],
        'school_records.schoolterm_id' => ['school_records', 'schoolterm_id', 'school_terms'],
        'selections.student_id' => ['selections', 'student_id', 'students'],
        'selections.school_class_id' => ['selections', 'school_class_id', 'school_classes'],
        'selections.enrollment_id' => ['selections', 'enrollment_id', 'enrollments'],
        'selections.requisition_id' => ['selections', 'requisition_id', 'requisitions'],
        'selections.school_term_id' => ['selections', 'school_term_id', 'school_terms'],
        'frequencies.student_id' => ['frequencies', 'student_id', 'students'],
        'frequencies.school_class_id' => ['frequencies', 'school_class_id', 'school_classes'],
        'frequencies.school_term_id' => ['frequencies', 'school_term_id', 'school_terms'],
        'self_evaluations.selection_id' => ['self_evaluations', 'selection_id', 'selections'],
        'instructor_evaluations.selection_id' => ['instructor_evaluations', 'selection_id', 'selections'],
        'courses.student_id' => ['courses', 'student_id', 'students'],
        'courses.schoolterm_id' => ['courses', 'schoolterm_id', 'school_terms'],
    ];

    public function up()
    {
        if (! Schema::hasTable('schema_quarantine') || ! Schema::hasTable('schema_rejects')) {
            return;
        }

        $this->scanOrphans();
        $this->scanDuplicateRows('self_evaluations', ['selection_id'], 'residual_duplicate_self_evaluation');
        $this->scanDuplicateRows('instructor_evaluations', ['selection_id'], 'residual_duplicate_instructor_evaluation');
        $this->scanDuplicateRows('courses', ['student_id', 'schoolterm_id'], 'residual_duplicate_course');
        $this->scanDuplicateRows('selections', ['student_id', 'school_class_id', 'school_term_id'], 'duplicate_selection_group');
        $this->scanDuplicateCodpes();
    }

    public function down()
    {
        // Auditoria de saneamento não é revertida.
    }

    private function scanOrphans(): void
    {
        foreach (self::ORPHAN_RELATIONS as $label => [$table, $column, $parent]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $rows = DB::table($table)
                ->leftJoin($parent, "{$parent}.id", '=', "{$table}.{$column}")
                ->whereNotNull("{$table}.{$column}")
                ->whereNull("{$parent}.id")
                ->select("{$table}.*")
                ->get();

            foreach ($rows as $row) {
                SchemaQuarantine::record(self::class, $table, (int) $row->id, 'residual_orphan', [
                    'relation' => $label,
                    'column' => $column,
                    'parent_table' => $parent,
                ]);
            }
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function scanDuplicateRows(string $table, array $columns, string $reason): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        $groups = DB::table($table)
            ->select($columns)
            ->selectRaw('MIN(id) as keep_id')
            ->selectRaw('GROUP_CONCAT(id ORDER BY id) as ids')
            ->whereNotNull($columns[0])
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $values = [];
            foreach ($columns as $column) {
                $values[$column] = $group->{$column};
            }

            SchemaQuarantine::record(self::class, $table, null, $reason, [
                'columns' => $columns,
                'values' => $values,
                'keep_id' => (int) $group->keep_id,
                'ids' => $group->ids,
            ]);
        }
    }

    private function scanDuplicateCodpes(): void
    {
        foreach (['users', 'students', 'instructors'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'codpes')) {
                continue;
            }

            $groups = DB::table($table)
                ->select('codpes')
                ->selectRaw('MIN(id) as keep_id')
                ->selectRaw('GROUP_CONCAT(id ORDER BY id) as ids')
                ->whereNotNull('codpes')
                ->where('codpes', '!=', '')
                ->groupBy('codpes')
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($groups as $group) {
                SchemaQuarantine::record(self::class, $table, null, 'residual_duplicate_codpes', [
                    'codpes' => (string) $group->codpes,
                    'keep_id' => (int) $group->keep_id,
                    'ids' => $group->ids,
                ]);
            }
        }
    }
}
