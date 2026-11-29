<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Support\CalendarWindow;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SchoolTermClosureService
{
    /**
     * Fecha períodos vencidos, inclusive os que venceram enquanto o serviço
     * esteve indisponível (catch-up). É idempotente: um período já
     * `Encerrado` não é reprocessado.
     *
     * @return array<int, int> IDs dos períodos fechados nesta execução.
     */
    public function closeFinishedTerms(?Carbon $now = null): array
    {
        $now ??= CalendarWindow::now();
        $closedIds = [];

        $terms = SchoolTerm::where('status', SchoolTermStatus::EmAndamento->value)
            ->whereNotNull('finished_at')
            ->whereDate('finished_at', '<=', $now->toDateString())
            ->orderBy('finished_at')
            ->orderBy('id')
            ->get();

        foreach ($terms as $term) {
            $closed = DB::transaction(function () use ($term) {
                $locked = SchoolTerm::whereKey($term->getKey())->lockForUpdate()->first();

                if ($locked === null || $locked->status_enum !== SchoolTermStatus::EmAndamento) {
                    return false;
                }

                $before = $locked->getAttributes();
                $locked->status = SchoolTermStatus::Encerrado->value;
                $locked->save();

                app(AuditLogger::class)->schoolTermUpdated($locked, $before);

                $selections = Selection::whereHas('schoolclass', function ($query) use ($locked) {
                    $query->whereBelongsTo($locked);
                })
                    ->where('sitatl', SelectionStatus::Ativo->value)
                    ->lockForUpdate()
                    ->get();

                foreach ($selections as $selection) {
                    $selectionBefore = $selection->getAttributes();
                    $selection->sitatl = SelectionStatus::Concluido->value;
                    $selection->save();

                    app(AuditLogger::class)->selectionConcluded($selection, $selectionBefore);
                }

                return true;
            });

            if ($closed) {
                $closedIds[] = (int) $term->getKey();
            }
        }

        return $closedIds;
    }

    /**
     * Alias explícito para execução de catch-up no boot do scheduler.
     *
     * @return array<int, int>
     */
    public function runCatchUp(?Carbon $now = null): array
    {
        return $this->closeFinishedTerms($now);
    }
}
