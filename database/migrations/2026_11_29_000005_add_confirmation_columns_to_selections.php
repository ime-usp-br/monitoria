<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddConfirmationColumnsToSelections extends Migration
{
    private const VIGENT_STATUSES = ['Aguardando Confirmação', 'Selecionado', 'Ativo'];

    public function up()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->timestamp('confirm_sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->unsignedBigInteger('school_term_id')->nullable()->after('school_class_id');
            $table->index('school_term_id');
        });

        // Backfill do semestre a partir da turma.
        DB::statement(
            'UPDATE selections s JOIN school_classes c ON c.id = s.school_class_id '
            .'SET s.school_term_id = c.school_term_id WHERE s.school_term_id IS NULL'
        );

        $this->quarantineDuplicateVigentes();

        // MariaDB 10.5 não tem índice único parcial: coluna gerada com NULL para
        // estados não vigentes (vários NULL são permitidos em índice único).
        DB::statement(
            "ALTER TABLE selections ADD COLUMN vigente TINYINT(1) AS (
                CASE WHEN sitatl IN ('Aguardando Confirmação','Selecionado','Ativo') THEN 1 ELSE NULL END
            ) STORED"
        );

        Schema::table('selections', function (Blueprint $table) {
            $table->unique(['student_id', 'school_term_id', 'vigente'], 'selections_student_term_vigente_unique');
            $table->unique(['student_id', 'school_class_id', 'vigente'], 'selections_student_class_vigente_unique');
            $table->foreign('school_term_id')->references('id')->on('school_terms')->restrictOnDelete();
        });
    }

    public function down()
    {
        Schema::table('selections', function (Blueprint $table) {
            $table->dropUnique('selections_student_term_vigente_unique');
            $table->dropUnique('selections_student_class_vigente_unique');
            $table->dropForeign(['school_term_id']);
        });

        DB::statement('ALTER TABLE selections DROP COLUMN vigente');

        Schema::table('selections', function (Blueprint $table) {
            $table->dropColumn(['school_term_id', 'confirm_sent_at', 'confirmed_at', 'declined_at']);
        });
    }

    /**
     * Resolve conflitos de vigência sem abortar o deploy.
     *
     * Cada seleção conflitante é gravada em schema_quarantine e, quando é
     * necessário excluí-la, o payload integral vai antes para schema_rejects.
     * As avaliações filhas são reatribuídas à seleção mantida ou também
     * rejeitadas antes da exclusão.
     */
    private function quarantineDuplicateVigentes(): void
    {
        $rows = DB::table('selections')
            ->whereIn('sitatl', self::VIGENT_STATUSES)
            ->whereNotNull('school_term_id')
            ->orderBy('id')
            ->get();

        if ($rows->count() < 2) {
            return;
        }

        $byId = $rows->keyBy('id');
        $deleted = [];
        $reasons = [];

        $groups = [
            ['student_id', 'school_term_id'],
            ['student_id', 'school_class_id'],
        ];

        do {
            $changed = false;

            foreach ($groups as $columns) {
                foreach ($this->groupRows($byId->all(), $columns) as $key => $groupRows) {
                    $alive = array_filter($groupRows, fn ($row) => ! isset($deleted[$row->id]));

                    if (count($alive) < 2) {
                        continue;
                    }

                    usort($alive, [$this, 'compareSelectionPriority']);
                    $winner = array_shift($alive);

                    foreach ($alive as $loser) {
                        if (isset($deleted[$loser->id])) {
                            continue;
                        }

                        $deleted[$loser->id] = true;
                        $reasons[$loser->id][] = [
                            'reason' => 'duplicate_vigent_selection',
                            'columns' => $columns,
                            'key' => $key,
                            'kept_id' => (int) $winner->id,
                        ];
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        foreach (array_keys($deleted) as $id) {
            $row = $byId->get($id);

            if ($row === null) {
                continue;
            }

            $keptId = $reasons[$id][0]['kept_id'] ?? null;

            foreach ($reasons[$id] as $record) {
                SchemaQuarantine::record(self::class, 'selections', (int) $id, $record['reason'], [
                    'columns' => $record['columns'],
                    'key' => $record['key'],
                    'kept_id' => $record['kept_id'],
                    'sitatl' => $row->sitatl,
                ]);
            }

            $this->moveSelectionChildrenToKept((int) $id, $keptId);

            SchemaQuarantine::reject(self::class, 'selections', (int) $id, 'duplicate_vigent_selection', (array) $row);

            DB::table('selections')->where('id', $id)->delete();
        }
    }

    /**
     * @param  array<int, object>  $rows
     * @param  array<int, string>  $columns
     * @return array<string, array<int, object>>
     */
    private function groupRows(array $rows, array $columns): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $key = implode('|', array_map(fn ($column) => (string) $row->{$column}, $columns));
            $groups[$key][] = $row;
        }

        return array_filter($groups, fn ($group) => count($group) > 1);
    }

    private function compareSelectionPriority(object $left, object $right): int
    {
        $rank = [
            'Ativo' => 3,
            'Selecionado' => 2,
            'Aguardando Confirmação' => 1,
        ];

        $leftRank = $rank[$left->sitatl] ?? 0;
        $rightRank = $rank[$right->sitatl] ?? 0;

        if ($leftRank !== $rightRank) {
            return $rightRank <=> $leftRank;
        }

        return (int) $left->id <=> (int) $right->id;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function moveSelectionChildrenToKept(int $selectionId, ?int $keptId): void
    {
        foreach (['self_evaluations', 'instructor_evaluations'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $children = DB::table($table)->where('selection_id', $selectionId)->get();

            foreach ($children as $child) {
                $keptHasChild = $keptId !== null
                    && DB::table($table)->where('selection_id', $keptId)->exists();

                if ($keptId !== null && ! $keptHasChild) {
                    DB::table($table)->where('id', $child->id)->update(['selection_id' => $keptId]);
                    continue;
                }

                SchemaQuarantine::record(self::class, $table, (int) $child->id, 'duplicate_selection_child', [
                    'selection_id' => $selectionId,
                    'kept_id' => $keptId,
                ]);
                SchemaQuarantine::reject(self::class, $table, (int) $child->id, 'cascade_of_selection_'.$selectionId, (array) $child);
                DB::table($table)->where('id', $child->id)->delete();
            }
        }
    }
}
