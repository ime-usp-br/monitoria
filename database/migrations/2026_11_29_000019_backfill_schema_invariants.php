<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill idempotente das invariantes lógicas que antecedem as constraints
 * físicas da ETP-015 (ETP-014).
 *
 * - Completa `selections.school_term_id` e `frequencies.school_term_id` a
 *   partir da turma quando ainda estiverem nulos.
 * - Deduplica grupos `(student_id, school_class_id, school_term_id)` de
 *   `selections`, mantendo a linha de maior prioridade e copiando as demais
 *   para `schema_rejects` antes da exclusão.
 * - Reexecutar a migration não cria novos registros de auditoria nem remove
 *   linhas adicionais (fingerprint + ausência de grupos).
 */
class BackfillSchemaInvariants extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('schema_quarantine') || ! Schema::hasTable('schema_rejects')) {
            return;
        }

        $this->backfillSchoolTerms();
        $this->dedupeSelectionGroups();
    }

    public function down()
    {
        // Backfill/saneamento não é revertido: a trilha permanece em
        // schema_quarantine/schema_rejects.
    }

    private function backfillSchoolTerms(): void
    {
        $this->backfillTable('selections', 'school_term_id', 'school_class_id', 'selection_backfilled_school_term');
        $this->backfillTable('frequencies', 'school_term_id', 'school_class_id', 'frequency_backfilled_school_term');
    }

    private function backfillTable(string $table, string $termColumn, string $classColumn, string $reason): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $termColumn)) {
            return;
        }

        $rows = DB::table($table)->whereNull($termColumn)->get();

        foreach ($rows as $row) {
            $termId = DB::table('school_classes')
                ->where('id', $row->{$classColumn})
                ->value('school_term_id');

            if ($termId !== null) {
                DB::table($table)->where('id', $row->id)->update([$termColumn => $termId]);

                SchemaQuarantine::record(self::class, $table, (int) $row->id, $reason, [
                    'column' => $termColumn,
                    'school_class_id' => $row->{$classColumn},
                    'school_term_id' => $termId,
                ]);

                continue;
            }

            SchemaQuarantine::record(self::class, $table, (int) $row->id, 'missing_parent_school_term', [
                'column' => $termColumn,
                'school_class_id' => $row->{$classColumn},
            ]);

            if ($table === 'selections') {
                $this->deleteSelection($row, null, 'missing_parent_school_term');
                continue;
            }

            SchemaQuarantine::reject(self::class, $table, (int) $row->id, 'missing_parent_school_term', (array) $row);
            DB::table($table)->where('id', $row->id)->delete();
        }
    }

    private function dedupeSelectionGroups(): void
    {
        if (! Schema::hasTable('selections') || ! Schema::hasColumn('selections', 'school_term_id')) {
            return;
        }

        $groups = DB::table('selections')
            ->select('student_id', 'school_class_id', 'school_term_id')
            ->selectRaw('COUNT(*) as total')
            ->whereNotNull('school_term_id')
            ->groupBy('student_id', 'school_class_id', 'school_term_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('selections')
                ->where('student_id', $group->student_id)
                ->where('school_class_id', $group->school_class_id)
                ->where('school_term_id', $group->school_term_id)
                ->orderBy('id')
                ->get();

            if ($rows->count() < 2) {
                continue;
            }

            $ordered = $rows->sort([$this, 'compareSelectionPriority'])->values();
            $keep = $ordered->first();

            SchemaQuarantine::record(self::class, 'selections', null, 'duplicate_selection_group', [
                'student_id' => $group->student_id,
                'school_class_id' => $group->school_class_id,
                'school_term_id' => $group->school_term_id,
                'keep_id' => (int) $keep->id,
                'ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ]);

            foreach ($ordered as $row) {
                if ((int) $row->id === (int) $keep->id) {
                    continue;
                }

                $this->deleteSelection($row, (int) $keep->id, 'duplicate_selection_group');
            }
        }
    }

    public function compareSelectionPriority(object $left, object $right): int
    {
        $rank = [
            'Ativo' => 3,
            'Concluído' => 2,
        ];

        $leftRank = $rank[$left->sitatl] ?? 1;
        $rightRank = $rank[$right->sitatl] ?? 1;

        if ($leftRank !== $rightRank) {
            return $rightRank <=> $leftRank;
        }

        return (int) $left->id <=> (int) $right->id;
    }

    private function deleteSelection(object $row, ?int $keptId, string $reason): void
    {
        SchemaQuarantine::record(self::class, 'selections', (int) $row->id, $reason, [
            'kept_id' => $keptId,
            'sitatl' => $row->sitatl,
        ]);

        $this->moveSelectionChildren((int) $row->id, $keptId);

        SchemaQuarantine::reject(self::class, 'selections', (int) $row->id, $reason, (array) $row);

        DB::table('selections')->where('id', $row->id)->delete();
    }

    private function moveSelectionChildren(int $selectionId, ?int $keptId): void
    {
        foreach (['self_evaluations', 'instructor_evaluations'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (DB::table($table)->where('selection_id', $selectionId)->get() as $child) {
                $keptHasChild = $keptId !== null
                    && DB::table($table)->where('selection_id', $keptId)->exists();

                if ($keptId !== null && ! $keptHasChild) {
                    DB::table($table)->where('id', $child->id)->update(['selection_id' => $keptId]);
                    continue;
                }

                $this->rejectChild($table, $child, $selectionId, $keptId);
            }
        }

        foreach (['certificate_requests', 'report_generations'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (DB::table($table)->where('selection_id', $selectionId)->get() as $child) {
                if ($keptId !== null) {
                    DB::table($table)->where('id', $child->id)->update(['selection_id' => $keptId]);
                    continue;
                }

                $this->rejectChild($table, $child, $selectionId, $keptId);
            }
        }

        if (Schema::hasTable('frequencies') && Schema::hasColumn('frequencies', 'selection_id')) {
            foreach (DB::table('frequencies')->where('selection_id', $selectionId)->get() as $child) {
                if ($keptId !== null) {
                    DB::table('frequencies')->where('id', $child->id)->update(['selection_id' => $keptId]);
                    continue;
                }

                $this->rejectChild('frequencies', $child, $selectionId, $keptId);
            }
        }
    }

    private function rejectChild(string $table, object $child, int $selectionId, ?int $keptId): void
    {
        SchemaQuarantine::record(self::class, $table, (int) $child->id, 'selection_child_moved_to_rejects', [
            'selection_id' => $selectionId,
            'kept_id' => $keptId,
        ]);

        SchemaQuarantine::reject(self::class, $table, (int) $child->id, 'cascade_of_selection_'.$selectionId, (array) $child);

        DB::table($table)->where('id', $child->id)->delete();
    }
}
