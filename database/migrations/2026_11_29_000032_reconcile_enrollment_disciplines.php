<?php

use App\Models\Enrollment;
use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciliação determinística das inscrições legadas e aplicação das
 * constraints de unicidade da inscrição lógica por disciplina (ETP-041).
 *
 * Critério de vigência:
 * 1. se o aluno já possui uma linha vigente, ela é preservada;
 * 2. caso contrário, vence a inscrição com seleção `Ativo`/`Concluído` mais
 *    recente;
 * 3. sem seleção ativa mas com qualquer seleção (ex.: `Recusado`), mantém a
 *    inscrição de menor `id` e registra as demais como históricas, sem apagar;
 * 4. sem nenhuma seleção, mantém a de menor `id` e copia as demais para
 *    `schema_rejects` antes de removê-las.
 *
 * Nenhuma linha com histórico de seleção é excluída. A constraint nomeada
 * `enrollment_disciplines_enrollment_discipline_unique` é aplicada somente
 * depois do saneamento, e a constraint de vigência
 * `enrollment_disciplines_student_discipline_term_vigente_unique` garante no
 * banco uma única linha vigente por aluno/disciplina/período.
 */
class ReconcileEnrollmentDisciplines extends Migration
{
    private const ACTIVE_SELECTION_STATUSES = ['Ativo', 'Concluído', 'Concluido'];

    private const UNIQUE_ENROLLMENT_DISCIPLINE = 'enrollment_disciplines_enrollment_discipline_unique';

    private const UNIQUE_STUDENT_DISCIPLINE_VIGENTE = 'enrollment_disciplines_student_discipline_term_vigente_unique';

    public function up()
    {
        if (! Schema::hasTable('enrollment_disciplines')) {
            return;
        }

        $this->reconcileLegacyEntries();
        $this->applyUniqueness();
    }

    public function down()
    {
        if (! Schema::hasTable('enrollment_disciplines')) {
            return;
        }

        $this->dropIndex(self::UNIQUE_STUDENT_DISCIPLINE_VIGENTE);
        $this->dropIndex(self::UNIQUE_ENROLLMENT_DISCIPLINE);
    }

    private function reconcileLegacyEntries(): void
    {
        $groups = DB::table('enrollments as e')
            ->join('school_classes as c', 'c.id', '=', 'e.school_class_id')
            ->whereNotNull('c.school_term_id')
            ->whereNotNull('c.coddis')
            ->select('e.student_id', 'c.school_term_id', 'c.coddis')
            ->selectRaw('GROUP_CONCAT(e.id ORDER BY e.id) as enrollment_ids')
            ->groupBy('e.student_id', 'c.school_term_id', 'c.coddis')
            ->get();

        foreach ($groups as $group) {
            $ids = array_values(array_map(
                static fn (string $id): int => (int) $id,
                array_filter(explode(',', (string) $group->enrollment_ids), 'strlen')
            ));

            $this->reconcileGroup(
                (int) $group->student_id,
                (int) $group->school_term_id,
                (string) $group->coddis,
                $ids
            );
        }
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function reconcileGroup(int $studentId, int $termId, string $coddis, array $ids): void
    {
        $enrollments = DB::table('enrollments')->whereIn('id', $ids)->get()->keyBy('id');
        $pivots = DB::table('enrollment_disciplines')->whereIn('enrollment_id', $ids)->get();

        // Grupo com uma única inscrição não precisa de reconciliação: apenas
        // garante o registro lógico quando ele ainda não existe. Estados de
        // vigência existentes (inclusive `Recusado` liberado) são preservados.
        if (count($ids) === 1) {
            $id = $ids[0];

            if (! $enrollments->has($id)) {
                return;
            }

            if (! $pivots->where('enrollment_id', $id)->count()) {
                $this->upsertPivot($enrollments->get($id), $studentId, $termId, $coddis, true);
            }

            return;
        }

        $activeSelections = DB::table('selections')
            ->whereIn('enrollment_id', $ids)
            ->whereIn('sitatl', self::ACTIVE_SELECTION_STATUSES)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('enrollment_id');

        $anySelection = DB::table('selections')->whereIn('enrollment_id', $ids)->exists();
        $currentPivots = $pivots->where('vigente', 1)->pluck('enrollment_id')->map(fn ($id) => (int) $id)->all();

        $winnerId = $this->resolveWinner($ids, $currentPivots, $activeSelections);

        if ($winnerId === null) {
            return;
        }

        SchemaQuarantine::record(self::class, 'enrollments', $winnerId, 'duplicate_enrollment_discipline', [
            'student_id' => $studentId,
            'school_term_id' => $termId,
            'discipline_id' => $coddis,
            'kept_id' => $winnerId,
            'ids' => $ids,
            'has_selection' => $anySelection,
            'disposition' => $anySelection ? 'preserved_as_history' : 'copy_to_rejects',
        ]);

        foreach ($ids as $id) {
            if (! $enrollments->has($id)) {
                continue;
            }

            if ($id === $winnerId) {
                $this->upsertPivot($enrollments->get($id), $studentId, $termId, $coddis, true);

                continue;
            }

            if ($anySelection) {
                $this->upsertPivot($enrollments->get($id), $studentId, $termId, $coddis, false);

                continue;
            }

            $this->rejectAndDeleteEnrollment($enrollments->get($id), $studentId, $termId, $coddis, $winnerId);
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<int, int>  $currentPivots
     */
    private function resolveWinner(array $ids, array $currentPivots, Collection $activeSelections): ?int
    {
        if ($ids === []) {
            return null;
        }

        if ($currentPivots !== []) {
            $withSelection = $this->mostRecentActiveSelection($currentPivots, $activeSelections);

            return $withSelection ?? min($currentPivots);
        }

        $withSelection = $this->mostRecentActiveSelection($ids, $activeSelections);

        if ($withSelection !== null) {
            return $withSelection;
        }

        return min($ids);
    }

    /**
     * @param  array<int, int>  $candidates
     */
    private function mostRecentActiveSelection(array $candidates, Collection $activeSelections): ?int
    {
        $winner = null;
        $winnerRank = null;

        foreach ($candidates as $candidate) {
            $selection = $activeSelections->get($candidate)?->first();

            if (! $selection) {
                continue;
            }

            $rank = [
                (string) ($selection->updated_at ?? $selection->created_at ?? ''),
                (int) $selection->id,
            ];

            if ($winner === null || $rank > $winnerRank) {
                $winner = (int) $candidate;
                $winnerRank = $rank;
            }
        }

        return $winner;
    }

    private function upsertPivot(object $enrollment, int $studentId, int $termId, string $coddis, bool $current): void
    {
        $enrollmentId = (int) $enrollment->id;

        if ($current) {
            DB::table('enrollment_disciplines')
                ->where('student_id', $studentId)
                ->where('school_term_id', $termId)
                ->where('discipline_id', $coddis)
                ->where('vigente', 1)
                ->where('enrollment_id', '!=', $enrollmentId)
                ->update(['vigente' => null, 'updated_at' => now()]);
        }

        $existing = DB::table('enrollment_disciplines')
            ->where('enrollment_id', $enrollmentId)
            ->where('discipline_id', $coddis)
            ->first();

        $values = [
            'student_id' => $studentId,
            'school_term_id' => $termId,
            'vigente' => $current ? 1 : null,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('enrollment_disciplines')->where('id', $existing->id)->update($values);

            return;
        }

        DB::table('enrollment_disciplines')->insert($values + [
            'enrollment_id' => $enrollmentId,
            'discipline_id' => $coddis,
            'created_at' => now(),
        ]);
    }

    private function rejectAndDeleteEnrollment(
        object $enrollment,
        int $studentId,
        int $termId,
        string $coddis,
        int $keptId
    ): void {
        $enrollmentId = (int) $enrollment->id;

        SchemaQuarantine::reject(self::class, 'enrollments', $enrollmentId, 'duplicate_enrollment_discipline_no_selection', [
            'student_id' => $studentId,
            'school_term_id' => $termId,
            'discipline_id' => $coddis,
            'kept_id' => $keptId,
            'payload' => (array) $enrollment,
        ]);

        DB::table('model_has_scholarships')
            ->where('model_type', Enrollment::class)
            ->where('model_id', $enrollmentId)
            ->delete();

        DB::table('enrollment_disciplines')->where('enrollment_id', $enrollmentId)->delete();
        DB::table('enrollments')->where('id', $enrollmentId)->delete();
    }

    private function applyUniqueness(): void
    {
        if (! $this->indexExists('enrollment_disciplines', self::UNIQUE_ENROLLMENT_DISCIPLINE)) {
            DB::statement(
                'ALTER TABLE `enrollment_disciplines` ADD UNIQUE `'.self::UNIQUE_ENROLLMENT_DISCIPLINE.'` '
                .'(`enrollment_id`, `discipline_id`)'
            );
        }

        if (! $this->indexExists('enrollment_disciplines', self::UNIQUE_STUDENT_DISCIPLINE_VIGENTE)) {
            DB::statement(
                'ALTER TABLE `enrollment_disciplines` ADD UNIQUE `'.self::UNIQUE_STUDENT_DISCIPLINE_VIGENTE.'` '
                .'(`student_id`, `discipline_id`, `school_term_id`, `vigente`)'
            );
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }

    private function dropIndex(string $index): void
    {
        if (! $this->indexExists('enrollment_disciplines', $index)) {
            return;
        }

        DB::statement('ALTER TABLE `enrollment_disciplines` DROP INDEX `'.$index.'`');
    }
}
