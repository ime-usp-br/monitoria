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
     * O último dia do período é inclusivo: só fecha quando o instante atual
     * ultrapassa 23:59:59 do dia de `finished_at` (RGN-001 / CTN-001).
     *
     * @return array<int, int> IDs dos períodos fechados nesta execução.
     */
    public function closeFinishedTerms(?Carbon $now = null): array
    {
        $now ??= CalendarWindow::now();
        $closedIds = [];

        $terms = SchoolTerm::where('status', SchoolTermStatus::EmAndamento->value)
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $now)
            ->orderBy('finished_at')
            ->orderBy('id')
            ->get();

        foreach ($terms as $term) {
            $closed = DB::transaction(function () use ($term) {
                $locked = SchoolTerm::whereKey($term->getKey())->lockForUpdate()->first();

                if ($locked === null || $locked->status_enum !== SchoolTermStatus::EmAndamento) {
                    return false;
                }

                $this->closeTerm($locked);

                return true;
            });

            if ($closed) {
                $closedIds[] = (int) $term->getKey();
            }
        }

        return $closedIds;
    }

    /**
     * Executa a cascata de encerramento sobre um período previamente
     * bloqueado: grava `Encerrado`, audita e conclui as seleções `Ativo`.
     *
     * Deve ser chamado dentro de uma transação do chamador para que status e
     * seleções sejam atômicos (RGN-002 / CTN-002 / CTN-003).
     *
     * @return int quantidade de seleções concluídas
     */
    public function closeTerm(SchoolTerm $term): int
    {
        $before = $term->getAttributes();
        $term->status = SchoolTermStatus::Encerrado->value;
        $term->save();

        app(AuditLogger::class)->schoolTermUpdated($term, $before);

        return $this->concludeActiveSelections($term);
    }

    /**
     * Converte todas as seleções `Ativo` do período em `Concluído`, com
     * auditoria por seleção. Deve ser executado na mesma transação da
     * mudança de estado do período.
     *
     * @return int quantidade de seleções concluídas
     */
    public function concludeActiveSelections(SchoolTerm $term): int
    {
        $selections = Selection::whereHas('schoolclass', function ($query) use ($term) {
            $query->whereBelongsTo($term);
        })
            ->where('sitatl', SelectionStatus::Ativo->value)
            ->lockForUpdate()
            ->get();

        $concluded = 0;

        foreach ($selections as $selection) {
            $before = $selection->getAttributes();
            $selection->sitatl = SelectionStatus::Concluido->value;
            $selection->save();

            app(AuditLogger::class)->selectionConcluded($selection, $before);

            $concluded++;
        }

        return $concluded;
    }

    /**
     * Reconciliação de reabertura: qualquer seleção que tenha permanecido
     * `Ativo` em período `Encerrado` (estado incompatível segundo INV-002) é
     * concluída antes de o período voltar a `Em Andamento`.
     *
     * @return int quantidade de seleções concluídas
     */
    public function reconcileForReopen(SchoolTerm $term): int
    {
        return $this->concludeActiveSelections($term);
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
