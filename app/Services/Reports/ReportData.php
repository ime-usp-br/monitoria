<?php

namespace App\Services\Reports;

/**
 * Conjunto imutável de dados do relatório semestral.
 *
 * As views LaTeX recebem apenas este DTO (arrays/valores simples), sem acesso
 * a Eloquent/DB (DEC-19/TEC-12).
 */
class ReportData
{
    /**
     * @param  array<string, array<string, int|string>>  $departments
     * @param  array<string, int>  $totals
     * @param  array<string, mixed>  $tutorSummary
     * @param  array<string, array<int, array<string, mixed>>>  $internalTables
     * @param  array<string, array<int, array<string, mixed>>>  $externalTables
     * @param  array<string, string|null>  $graphs
     * @param  array{history?: array<int, array<string, mixed>>, courses?: array<int, array<string, mixed>>}  $graphData
     */
    public function __construct(
        public readonly int $termId,
        public readonly int $year,
        public readonly string $period,
        public readonly string $status,
        public readonly array $departments,
        public readonly array $totals,
        public readonly array $tutorSummary,
        public readonly array $internalTables,
        public readonly array $externalTables,
        public readonly array $graphs,
        public readonly array $graphData = [],
    ) {
    }

    public function department(string $abbreviation, string $field): int|string
    {
        return $this->departments[$abbreviation][$field] ?? ($field === 'name' ? $abbreviation : 0);
    }

    /**
     * @return array<int, string>
     */
    public function departmentAbbreviations(): array
    {
        return array_keys($this->departments);
    }
}
