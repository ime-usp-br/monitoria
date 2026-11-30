<?php

use App\Enums\RequisitionPriority;
use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\SchemaQuarantine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Constraints físicas de domínio e integridade dos pivôs (DOS-007 / INV-005 /
 * DTC-004 / CTN-037).
 *
 * As etapas anteriores (ETP-014) saneiam órfãos, duplicatas e grafias legadas.
 * Esta migration fecha o schema:
 *
 * - `school_terms.status`, `selections.sitatl` e `requisitions.priority`
 *   recebem CHECK construído a partir dos enums canônicos, aceitando apenas as
 *   grafias legadas explicitamente mapeadas por `fromLegacy()`.
 * - Os pivôs `instructor_school_class`, `class_schedule_school_class`,
 *   `activity_requisition` e `model_has_scholarships` recebem UNIQUE e/ou
 *   FOREIGN KEY RESTRICT.
 * - `selections` ganha `selections_student_class_term_unique`, que fecha a
 *   chave lógica `(student_id, school_class_id, school_term_id)` enquanto a
 *   seleção está vigente (coluna gerada `vigente`, de 000005). A coluna
 *   participa do índice para preservar o histórico de seleções finais
 *   (Desligado/Concluído/Recusado), que o sistema mantém para reposição e
 *   relatórios — por isso o unique convive com
 *   `selections_student_class_vigente_unique` e
 *   `selections_student_term_vigente_unique` em vez de subsumi-los.
 *
 * A migration é idempotente e tolerante a dumps legados: valores fora do
 * domínio, duplicatas de pivô e órfãos são registrados em
 * `schema_quarantine`/`schema_rejects` antes de qualquer remoção.
 */
class AddSchemaConstraints extends Migration
{
    /**
     * Pivôs simples: [tabela, coluna esquerda, tabela esquerda, coluna direita, tabela direita, nome do UNIQUE].
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private const PIVOTS = [
        ['instructor_school_class', 'instructor_id', 'instructors', 'school_class_id', 'school_classes', 'instructor_school_class_pair_unique'],
        ['class_schedule_school_class', 'class_schedule_id', 'class_schedules', 'school_class_id', 'school_classes', 'class_schedule_school_class_pair_unique'],
        ['activity_requisition', 'activity_id', 'activities', 'requisition_id', 'requisitions', 'activity_requisition_pair_unique'],
    ];

    public function up(): void
    {
        $this->sanitizeDomains();
        $this->sanitizePivots();
        $this->ensureStatusDefaults();

        $this->addCheck('school_terms', 'school_terms_status_check', 'status', SchoolTermStatus::databaseValues(), false);
        $this->addCheck('selections', 'selections_sitatl_check', 'sitatl', SelectionStatus::databaseValues(), true);
        $this->addCheck('requisitions', 'requisitions_priority_check', 'priority', RequisitionPriority::databaseValues(), false);

        foreach (self::PIVOTS as [$table, $left, $leftTable, $right, $rightTable, $unique]) {
            $this->addUnique($table, $unique, [$left, $right]);
            $this->addForeignKey($table, $left, $leftTable, $table.'_'.$left.'_foreign');
            $this->addForeignKey($table, $right, $rightTable, $table.'_'.$right.'_foreign');
        }

        $this->restrictScholarshipForeignKey();
        $this->addSelectionKeyUnique();
    }

    public function down(): void
    {
        $this->dropUniqueIfExists('selections', 'selections_student_class_term_unique');
        $this->dropConstraintIfExists('requisitions', 'requisitions_priority_check');
        $this->dropConstraintIfExists('selections', 'selections_sitatl_check');
        $this->dropConstraintIfExists('school_terms', 'school_terms_status_check');

        foreach (array_reverse(self::PIVOTS) as [$table, $left, $leftTable, $right, $rightTable, $unique]) {
            $this->dropForeignKeyIfExists($table, $table.'_'.$right.'_foreign');
            $this->dropForeignKeyIfExists($table, $table.'_'.$left.'_foreign');
            $this->dropUniqueIfExists($table, $unique);
        }

        $this->restoreScholarshipForeignKeyCascade();
        $this->dropDefaults();
    }

    private function sanitizeDomains(): void
    {
        $this->sanitizeColumn('school_terms', 'status', SchoolTermStatus::databaseValues(), SchoolTermStatus::Encerrado->value, 'invalid_school_term_status');
        $this->sanitizeColumn('selections', 'sitatl', SelectionStatus::databaseValues(), SelectionStatus::Desligado->value, 'invalid_selection_status');
        $this->sanitizeColumn('requisitions', 'priority', RequisitionPriority::databaseValues(), '1', 'invalid_requisition_priority');
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function sanitizeColumn(string $table, string $column, array $allowed, string $fallback, string $reason): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $invalid = DB::table($table)
            ->whereNotNull($column)
            ->whereNotIn($column, $allowed)
            ->get(['id', $column]);

        foreach ($invalid as $row) {
            $this->record($table, (int) $row->id, $reason, [
                'column' => $column,
                'value' => $row->{$column},
                'replacement' => $fallback,
            ]);

            DB::table($table)->where('id', $row->id)->update([$column => $fallback]);
        }
    }

    private function sanitizePivots(): void
    {
        foreach (self::PIVOTS as [$table, $left, $leftTable, $right, $rightTable]) {
            $this->pruneOrphans($table, $left, $leftTable, $right, $rightTable);
            $this->dedupePairs($table, $left, $right);
        }
    }

    private function pruneOrphans(string $table, string $left, string $leftTable, string $right, string $rightTable): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable($leftTable) || ! Schema::hasTable($rightTable)) {
            return;
        }

        $orphans = DB::table($table.' as pivot')
            ->leftJoin($leftTable.' as left_parent', 'left_parent.id', '=', 'pivot.'.$left)
            ->leftJoin($rightTable.' as right_parent', 'right_parent.id', '=', 'pivot.'.$right)
            ->where(function ($query) {
                $query->whereNull('left_parent.id')->orWhereNull('right_parent.id');
            })
            ->select('pivot.*')
            ->get();

        foreach ($orphans as $row) {
            $this->record($table, isset($row->id) ? (int) $row->id : null, 'orphan_pivot', [
                'left' => $left,
                'right' => $right,
                'left_value' => $row->{$left},
                'right_value' => $row->{$right},
            ]);

            $this->reject($table, isset($row->id) ? (int) $row->id : null, 'orphan_pivot', (array) $row);

            $query = DB::table($table)->where($left, $row->{$left})->where($right, $row->{$right});

            if (isset($row->id)) {
                $query->where('id', $row->id);
            }

            $query->delete();
        }
    }

    private function dedupePairs(string $table, string $left, string $right): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $groups = DB::table($table)
            ->select($left, $right)
            ->selectRaw('MIN(id) as keep_id')
            ->groupBy($left, $right)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table($table)
                ->where($left, $group->{$left})
                ->where($right, $group->{$right})
                ->orderBy('id')
                ->get();

            $keep = (int) $group->keep_id;

            foreach ($rows as $row) {
                if ((int) $row->id === $keep) {
                    continue;
                }

                $this->record($table, (int) $row->id, 'duplicate_pivot_pair', [
                    'left' => $left,
                    'right' => $right,
                    'left_value' => $row->{$left},
                    'right_value' => $row->{$right},
                    'kept_id' => $keep,
                ]);

                $this->reject($table, (int) $row->id, 'duplicate_pivot_pair', (array) $row);

                DB::table($table)->where('id', $row->id)->delete();
            }
        }
    }

    private function ensureStatusDefaults(): void
    {
        $this->setDefault('school_terms', 'status', SchoolTermStatus::EmPreparacao->value);
        $this->setDefault('selections', 'sitatl', SelectionStatus::AguardandoConfirmacao->value);
        $this->setDefault('requisitions', 'priority', '1');
    }

    private function setDefault(string $table, string $column, string $value): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `%s` ALTER COLUMN `%s` SET DEFAULT %s',
            $table,
            $column,
            $this->quote($value)
        ));
    }

    /**
     * @param  array<int, string>  $values
     */
    private function addCheck(string $table, string $name, string $column, array $values, bool $nullable): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        if ($this->constraintExists($table, $name)) {
            return;
        }

        $quoted = implode(', ', array_map([$this, 'quote'], $values));
        $nullGuard = $nullable ? "`{$column}` IS NULL OR " : '';

        DB::statement(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `%s` CHECK (%s`%s` IN (%s))',
            $table,
            $name,
            $nullGuard,
            $column,
            $quoted
        ));
    }

    /**
     * Fecha a chave lógica da eleição enquanto a seleção está vigente.
     *
     * A coluna `vigente` (000005) é 1 para Aguardando Confirmação/Ativo e NULL
     * para estados finais; assim o banco impede duas monitorias simultâneas
     * para o mesmo aluno/turma/período sem apagar o histórico de reposição.
     */
    private function addSelectionKeyUnique(): void
    {
        if (! Schema::hasTable('selections') || ! Schema::hasColumn('selections', 'vigente')) {
            return;
        }

        $this->addUnique('selections', 'selections_student_class_term_unique', [
            'student_id',
            'school_class_id',
            'school_term_id',
            'vigente',
        ]);
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function addUnique(string $table, string $name, array $columns): void
    {
        if (! Schema::hasTable($table) || $this->indexExists($table, $name)) {
            return;
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return;
            }
        }

        $quoted = implode(', ', array_map(fn (string $column) => '`'.$column.'`', $columns));

        DB::statement(sprintf('ALTER TABLE `%s` ADD UNIQUE `%s` (%s)', $table, $name, $quoted));
    }

    private function addForeignKey(string $table, string $column, string $parent, string $name): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable($parent) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        if ($this->foreignKeyExists($table, $column)) {
            return;
        }

        DB::statement(sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT',
            $table,
            $name,
            $column,
            $parent
        ));
    }

    private function restrictScholarshipForeignKey(): void
    {
        if (! Schema::hasTable('model_has_scholarships')) {
            return;
        }

        $constraint = 'model_has_scholarships_scholarship_id_foreign';
        $rule = $this->deleteRule('model_has_scholarships', $constraint);

        if ($rule === 'RESTRICT' || $rule === 'NO ACTION') {
            return;
        }

        if ($rule !== null) {
            DB::statement('ALTER TABLE `model_has_scholarships` DROP FOREIGN KEY `'.$constraint.'`');
        }

        DB::statement(
            'ALTER TABLE `model_has_scholarships` ADD CONSTRAINT `'.$constraint.'` '
            .'FOREIGN KEY (`scholarship_id`) REFERENCES `scholarships` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT'
        );
    }

    private function restoreScholarshipForeignKeyCascade(): void
    {
        if (! Schema::hasTable('model_has_scholarships')) {
            return;
        }

        $constraint = 'model_has_scholarships_scholarship_id_foreign';
        $rule = $this->deleteRule('model_has_scholarships', $constraint);

        if ($rule === 'CASCADE') {
            return;
        }

        if ($rule !== null) {
            DB::statement('ALTER TABLE `model_has_scholarships` DROP FOREIGN KEY `'.$constraint.'`');
        }

        DB::statement(
            'ALTER TABLE `model_has_scholarships` ADD CONSTRAINT `'.$constraint.'` '
            .'FOREIGN KEY (`scholarship_id`) REFERENCES `scholarships` (`id`) ON DELETE CASCADE'
        );
    }

    private function dropDefaults(): void
    {
        foreach ([
            ['school_terms', 'status'],
            ['selections', 'sitatl'],
            ['requisitions', 'priority'],
        ] as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            DB::statement(sprintf('ALTER TABLE `%s` ALTER COLUMN `%s` DROP DEFAULT', $table, $column));
        }
    }

    private function dropConstraintIfExists(string $table, string $name): void
    {
        if ($this->constraintExists($table, $name)) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP CONSTRAINT `%s`', $table, $name));
        }
    }

    private function dropUniqueIfExists(string $table, string $name): void
    {
        if ($this->indexExists($table, $name)) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $name));
        }
    }

    private function dropForeignKeyIfExists(string $table, string $name): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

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

    private function constraintExists(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }

    private function indexExists(string $table, string $name): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $name)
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

    private function deleteRule(string $table, string $constraint): ?string
    {
        return DB::table('information_schema.REFERENTIAL_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->value('DELETE_RULE');
    }

    private function quote(string $value): string
    {
        return DB::getPdo()->quote($value);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(string $table, ?int $recordId, string $reason, array $details): void
    {
        if (! Schema::hasTable('schema_quarantine')) {
            return;
        }

        SchemaQuarantine::record(self::class, $table, $recordId, $reason, $details);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function reject(string $table, ?int $recordId, string $reason, array $payload): void
    {
        if (! Schema::hasTable('schema_rejects')) {
            return;
        }

        SchemaQuarantine::reject(self::class, $table, $recordId, $reason, $payload);
    }
}
