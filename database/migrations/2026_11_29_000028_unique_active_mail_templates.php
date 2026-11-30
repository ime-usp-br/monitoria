<?php

use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Unicidade física de modelo de e-mail ativo por finalidade e frequência
 * (RGN-018 / CTN-025 / DOS-027).
 *
 * MariaDB não suporta índice único parcial. A coluna gerada `active_slot`
 * materializa a chave lógica apenas quando `active = 1` e retorna NULL quando
 * o modelo está inativo; como NULL não colide em índice único, o resultado é
 * o mesmo de um índice parcial: no máximo um ativo por
 * `(mail_class, sending_frequency)`.
 *
 * Antes de impor a constraint, duplicatas legadas são saneadas com precedência
 * explícita: permanece ativo o registro atualizado mais recentemente e os
 * demais são desativados (não apagados) com trilha em `schema_quarantine`.
 */
class UniqueActiveMailTemplates extends Migration
{
    private const SLOT_COLUMN = 'active_slot';

    private const SLOT_INDEX = 'mail_templates_active_unique';

    public function up(): void
    {
        $this->deactivateLegacyDuplicates();

        if (! Schema::hasColumn('mail_templates', self::SLOT_COLUMN)) {
            DB::statement(
                'ALTER TABLE `mail_templates` ADD COLUMN `'.self::SLOT_COLUMN.'` VARCHAR(255) '
                ."GENERATED ALWAYS AS (CASE WHEN `active` = 1 THEN CONCAT(`mail_class`, '::', `sending_frequency`) ELSE NULL END) STORED"
            );
        }

        if (! $this->hasIndex('mail_templates', self::SLOT_INDEX)) {
            DB::statement('ALTER TABLE `mail_templates` ADD UNIQUE INDEX `'.self::SLOT_INDEX.'` (`'.self::SLOT_COLUMN.'`)');
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('mail_templates', self::SLOT_INDEX)) {
            DB::statement('ALTER TABLE `mail_templates` DROP INDEX `'.self::SLOT_INDEX.'`');
        }

        if (Schema::hasColumn('mail_templates', self::SLOT_COLUMN)) {
            DB::statement('ALTER TABLE `mail_templates` DROP COLUMN `'.self::SLOT_COLUMN.'`');
        }
    }

    /**
     * Precedência explícita: mantém o modelo ativo mais recentemente
     * atualizado (desempate pelo maior id) e desativa os anteriores.
     */
    private function deactivateLegacyDuplicates(): void
    {
        $groups = DB::table('mail_templates')
            ->select('mail_class', 'sending_frequency')
            ->where('active', true)
            ->groupBy('mail_class', 'sending_frequency')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('mail_templates')
                ->where('mail_class', $group->mail_class)
                ->where('sending_frequency', $group->sending_frequency)
                ->where('active', true)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get();

            $kept = $rows->first();

            if ($kept === null) {
                continue;
            }

            foreach ($rows->slice(1) as $duplicate) {
                SchemaQuarantine::record(self::class, 'mail_templates', (int) $duplicate->id, 'duplicate_active_mail_template', [
                    'mail_class' => $group->mail_class,
                    'sending_frequency' => $group->sending_frequency,
                    'kept_id' => (int) $kept->id,
                    'action' => 'deactivated',
                ]);

                DB::table('mail_templates')
                    ->where('id', $duplicate->id)
                    ->update(['active' => false]);
            }
        }
    }

    private function hasIndex(string $table, string $index): bool
    {
        $connection = Schema::getConnection();
        $database = $connection->getDatabaseName();

        return collect($connection->select(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$database, $table, $index]
        ))->isNotEmpty();
    }
}
