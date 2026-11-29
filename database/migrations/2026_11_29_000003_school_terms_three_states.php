<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class SchoolTermsThreeStates extends Migration
{
    public function up()
    {
        $this->assertNoDuplicateSlots();

        DB::statement(
            "ALTER TABLE school_terms ADD COLUMN status_slot TINYINT UNSIGNED "
            . "GENERATED ALWAYS AS (CASE status "
            . "WHEN 'Em Preparação' THEN 1 "
            . "WHEN 'Em Andamento' THEN 2 "
            . "ELSE NULL END) STORED"
        );

        DB::statement('ALTER TABLE school_terms ADD UNIQUE school_terms_status_slot_unique (status_slot)');
    }

    public function down()
    {
        DB::statement('ALTER TABLE school_terms DROP INDEX school_terms_status_slot_unique');
        DB::statement('ALTER TABLE school_terms DROP COLUMN status_slot');
    }

    /**
     * Impede que a criação do índice único falhe silenciosamente quando o
     * banco legado já contém mais de um período no mesmo estado operacional.
     * A decisão de qual registro manter é manual (DEC-07B).
     */
    private function assertNoDuplicateSlots(): void
    {
        $slots = [
            'Em Preparação' => 1,
            'Em Andamento' => 2,
        ];

        $problems = [];

        foreach ($slots as $status => $slot) {
            $count = DB::table('school_terms')->where('status', $status)->count();

            if ($count > 1) {
                $problems[] = "{$count} períodos com status '{$status}' (slot {$slot}; máximo 1)";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Reconciliação manual necessária antes do unique de status_slot:\n - "
                . implode("\n - ", $problems)
                . "\nEscolha explicitamente qual período permanece em cada slot."
            );
        }
    }
}
