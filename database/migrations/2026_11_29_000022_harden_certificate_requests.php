<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ciclo de vida do atestado (DOS-008 / INV-008 / RGN-009 / CTN-011 / RRS-002).
 *
 * - `status` passa a ter domínio fechado: `pendente`, `enviado`, `erro` e
 *   `cancelado`. O valor é atualizado pelos eventos reais da outbox, nunca
 *   pelo simples enfileiramento.
 * - `reissued_from_id` marca a reemissão e preserva a cadeia histórica.
 * - `protocol` permanece UNIQUE.
 * - `active_selection_id` é uma coluna gerada que vale `selection_id` somente
 *   enquanto o pedido está `pendente`/`enviado`; a UNIQUE impede dois pedidos
 *   ativos para a mesma seleção. Pedidos `erro`/`cancelado` liberam a coluna
 *   (NULL não colide na UNIQUE).
 *
 * A migration é idempotente e tolerante a dumps legados: status fora do
 * domínio são normalizados, protocolos duplicados são desambiguados e pedidos
 * ativos duplicados da mesma seleção recebem `cancelado` no mais antigo.
 */
class HardenCertificateRequests extends Migration
{
    /**
     * @var array<int, string>
     */
    private const STATUSES = ['pendente', 'enviado', 'erro', 'cancelado'];

    public function up(): void
    {
        $this->addReissueColumn();
        $this->normalizeStatuses();
        $this->supersedeDuplicateActiveRequests();
        $this->ensureProtocolUnique();
        $this->addActiveSelectionUnique();
        $this->addStatusCheck();
        $this->addReissueForeignKey();
    }

    public function down(): void
    {
        $this->dropForeignKeyIfExists('certificate_requests', 'certificate_requests_reissued_from_id_foreign');
        $this->dropConstraintIfExists('certificate_requests', 'certificate_requests_status_check');
        $this->dropIndexIfExists('certificate_requests', 'certificate_requests_active_selection_unique');
        $this->dropColumnIfExists('certificate_requests', 'active_selection_id');
        $this->dropColumnIfExists('certificate_requests', 'reissued_from_id');
    }

    private function addReissueColumn(): void
    {
        if (! $this->hasTable('certificate_requests')
            || Schema::hasColumn('certificate_requests', 'reissued_from_id')) {
            return;
        }

        Schema::table('certificate_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('reissued_from_id')->nullable()->after('outbox_id');
        });
    }

    private function normalizeStatuses(): void
    {
        if (! $this->hasTable('certificate_requests') || ! Schema::hasColumn('certificate_requests', 'status')) {
            return;
        }

        DB::table('certificate_requests')
            ->whereNotNull('status')
            ->update(['status' => DB::raw('LOWER(TRIM(`status`))')]);

        DB::table('certificate_requests')
            ->whereNotIn('status', self::STATUSES)
            ->update(['status' => 'erro']);
    }

    private function supersedeDuplicateActiveRequests(): void
    {
        if (! $this->hasTable('certificate_requests') || ! Schema::hasColumn('certificate_requests', 'status')) {
            return;
        }

        $duplicates = DB::table('certificate_requests')
            ->whereIn('status', ['pendente', 'enviado'])
            ->select('selection_id')
            ->selectRaw('MAX(id) as keep_id')
            ->groupBy('selection_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            DB::table('certificate_requests')
                ->where('selection_id', $duplicate->selection_id)
                ->whereIn('status', ['pendente', 'enviado'])
                ->where('id', '!=', (int) $duplicate->keep_id)
                ->update(['status' => 'cancelado']);
        }
    }

    private function ensureProtocolUnique(): void
    {
        if (! $this->hasTable('certificate_requests')
            || ! Schema::hasColumn('certificate_requests', 'protocol')) {
            return;
        }

        $duplicates = DB::table('certificate_requests')
            ->whereNotNull('protocol')
            ->select('protocol')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('protocol')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $rows = DB::table('certificate_requests')
                ->where('protocol', $duplicate->protocol)
                ->orderBy('id')
                ->get(['id']);

            $keep = true;

            foreach ($rows as $row) {
                if ($keep) {
                    $keep = false;

                    continue;
                }

                DB::table('certificate_requests')
                    ->where('id', $row->id)
                    ->update(['protocol' => mb_substr((string) $duplicate->protocol, 0, 20).'-'.$row->id]);
            }
        }

        if (! $this->indexExists('certificate_requests', 'certificate_requests_protocol_unique')) {
            DB::statement('ALTER TABLE `certificate_requests` ADD UNIQUE `certificate_requests_protocol_unique` (`protocol`)');
        }
    }

    private function addActiveSelectionUnique(): void
    {
        if (! $this->hasTable('certificate_requests') || ! Schema::hasColumn('certificate_requests', 'selection_id')) {
            return;
        }

        if (! Schema::hasColumn('certificate_requests', 'active_selection_id')) {
            DB::statement(
                "ALTER TABLE `certificate_requests` ADD COLUMN `active_selection_id` BIGINT UNSIGNED "
                ."GENERATED ALWAYS AS (CASE WHEN `status` IN ('pendente','enviado') THEN `selection_id` ELSE NULL END) STORED"
            );
        }

        if (! $this->indexExists('certificate_requests', 'certificate_requests_active_selection_unique')) {
            DB::statement(
                'ALTER TABLE `certificate_requests` ADD UNIQUE `certificate_requests_active_selection_unique` (`active_selection_id`)'
            );
        }
    }

    private function addStatusCheck(): void
    {
        if (! $this->hasTable('certificate_requests')
            || ! Schema::hasColumn('certificate_requests', 'status')
            || $this->constraintExists('certificate_requests', 'certificate_requests_status_check')) {
            return;
        }

        $values = implode(', ', array_map(fn (string $status) => DB::getPdo()->quote($status), self::STATUSES));

        DB::statement(
            'ALTER TABLE `certificate_requests` ADD CONSTRAINT `certificate_requests_status_check` '
            ."CHECK (`status` IN ({$values}))"
        );
    }

    private function addReissueForeignKey(): void
    {
        if (! $this->hasTable('certificate_requests')
            || ! Schema::hasColumn('certificate_requests', 'reissued_from_id')
            || $this->foreignKeyExists('certificate_requests', 'reissued_from_id')) {
            return;
        }

        DB::statement(
            'ALTER TABLE `certificate_requests` ADD CONSTRAINT `certificate_requests_reissued_from_id_foreign` '
            .'FOREIGN KEY (`reissued_from_id`) REFERENCES `certificate_requests` (`id`) '
            .'ON DELETE RESTRICT ON UPDATE RESTRICT'
        );
    }

    private function hasTable(string $table): bool
    {
        return Schema::hasTable($table);
    }

    private function indexExists(string $table, string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->exists();
    }

    private function constraintExists(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->exists();
    }

    private function dropIndexIfExists(string $table, string $index): void
    {
        if ($this->indexExists($table, $index)) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $index));
        }
    }

    private function dropConstraintIfExists(string $table, string $name): void
    {
        if ($this->constraintExists($table, $name)) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP CONSTRAINT `%s`', $table, $name));
        }
    }

    private function dropForeignKeyIfExists(string $table, string $name): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();

        if ($exists) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $table, $name));
        }
    }

    private function dropColumnIfExists(string $table, string $column): void
    {
        if ($this->hasTable($table) && Schema::hasColumn($table, $column)) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $column));
        }
    }
}
