<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculo explícito entre frequência e seleção (DOS-002 / RGN-004 / CTN-006).
 *
 * A coluna `selection_id` é criada ANULÁVEL de propósito:
 *
 * - `selection_id` preenchido  => frequência vinculada a um registro de seleção;
 * - `selection_id` nulo        => frequência legada ou ambígua, quarentenada em
 *   `schema_rejects` com motivo `ambiguous_selection_backfill`. O nulo expressa
 *   "não foi possível determinar o vínculo sem inventar história"; não é um
 *   estado válido para novas frequências, que sempre gravam o vínculo.
 *
 * O backfill é determinístico: para cada frequência sem vínculo, procura a
 * única seleção `Ativo`/`Concluído` do mesmo `student_id` + `school_class_id` +
 * `school_term_id`. Com exatamente uma candidata, grava o vínculo; com zero ou
 * mais de uma, copia a linha para `schema_rejects` e mantém o nulo. O ano é
 * sempre derivado do período letivo da turma. Reexecutar a rotina não duplica
 * vínculos nem trilha de auditoria.
 */
class AddSelectionToFrequencies extends Migration
{
    /**
     * Estados de seleção que representam monitor eleito (INV-002 / RGN-010).
     *
     * @var array<int, string>
     */
    private const BACKFILL_STATUSES = ['Ativo', 'Concluído', 'Concluido'];

    public function up()
    {
        if (! Schema::hasColumn('frequencies', 'selection_id')) {
            Schema::table('frequencies', function (Blueprint $table) {
                $table->unsignedBigInteger('selection_id')->nullable()->after('school_term_id');
                $table->index('selection_id');
            });
        }

        if (! Schema::hasColumn('frequencies', 'year')) {
            Schema::table('frequencies', function (Blueprint $table) {
                $table->integer('year')->nullable()->after('month');
            });
        }

        $this->addSelectionForeignKey();
        $this->backfillYears();
        $this->backfillSelections();
    }

    public function down()
    {
        if ($this->hasSelectionForeignKey()) {
            Schema::table('frequencies', function (Blueprint $table) {
                $table->dropForeign(['selection_id']);
            });
        }

        Schema::table('frequencies', function (Blueprint $table) {
            $table->dropIndex(['selection_id']);
            $table->dropColumn(['selection_id', 'year']);
        });
    }

    private function addSelectionForeignKey(): void
    {
        if ($this->hasSelectionForeignKey()) {
            return;
        }

        Schema::table('frequencies', function (Blueprint $table) {
            $table->foreign('selection_id')->references('id')->on('selections')->restrictOnDelete();
        });
    }

    private function hasSelectionForeignKey(): bool
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'frequencies')
            ->where('COLUMN_NAME', 'selection_id')
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
    }

    /**
     * O ano da frequência é sempre o ano do período letivo da turma.
     */
    private function backfillYears(): void
    {
        if (! Schema::hasColumn('frequencies', 'year') || ! Schema::hasTable('school_terms')) {
            return;
        }

        DB::table('frequencies')
            ->whereNull('year')
            ->select('id', 'school_term_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $year = DB::table('school_terms')->where('id', $row->school_term_id)->value('year');

                    if ($year === null) {
                        continue;
                    }

                    DB::table('frequencies')->where('id', $row->id)->update(['year' => $year]);

                    SchemaQuarantine::record(self::class, 'frequencies', (int) $row->id, 'frequency_year_backfilled', [
                        'school_term_id' => (int) $row->school_term_id,
                        'year' => (int) $year,
                    ]);
                }
            });
    }

    /**
     * Vincula cada frequência legada à seleção eleita do mesmo aluno/turma/período.
     */
    private function backfillSelections(): void
    {
        if (! Schema::hasColumn('frequencies', 'selection_id') || ! Schema::hasTable('selections')) {
            return;
        }

        DB::table('frequencies')
            ->whereNull('selection_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $candidates = DB::table('selections')
                        ->where('student_id', $row->student_id)
                        ->where('school_class_id', $row->school_class_id)
                        ->where('school_term_id', $row->school_term_id)
                        ->whereIn('sitatl', self::BACKFILL_STATUSES)
                        ->orderBy('id')
                        ->pluck('id');

                    if ($candidates->count() === 1) {
                        DB::table('frequencies')
                            ->where('id', $row->id)
                            ->update(['selection_id' => $candidates->first()]);

                        SchemaQuarantine::record(self::class, 'frequencies', (int) $row->id, 'frequency_selection_backfilled', [
                            'selection_id' => (int) $candidates->first(),
                            'student_id' => (int) $row->student_id,
                            'school_class_id' => (int) $row->school_class_id,
                            'school_term_id' => (int) $row->school_term_id,
                        ]);

                        continue;
                    }

                    $this->quarantineAmbiguous($row, $candidates->map(fn ($id) => (int) $id)->all());
                }
            });
    }

    /**
     * Zero ou múltiplas candidatas: não inventa vínculo. A linha permanece com
     * `selection_id` nulo e seu payload é copiado para `schema_rejects`.
     *
     * @param  array<int, int>  $candidateIds
     */
    private function quarantineAmbiguous(object $row, array $candidateIds): void
    {
        $details = [
            'student_id' => (int) $row->student_id,
            'school_class_id' => (int) $row->school_class_id,
            'school_term_id' => (int) $row->school_term_id,
            'candidate_ids' => $candidateIds,
            'candidates_count' => count($candidateIds),
        ];

        SchemaQuarantine::record(self::class, 'frequencies', (int) $row->id, 'ambiguous_selection_backfill', $details);

        SchemaQuarantine::reject(
            self::class,
            'frequencies',
            (int) $row->id,
            'ambiguous_selection_backfill',
            array_merge((array) $row, $details)
        );
    }
}
