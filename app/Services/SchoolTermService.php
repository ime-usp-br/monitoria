<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Models\SchoolTerm;
use App\Support\CalendarWindow;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SchoolTermService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): SchoolTerm
    {
        $status = $this->validateCreate($attributes);

        $attributes['status'] = $status->value;

        return DB::transaction(function () use ($attributes) {
            $schoolTerm = SchoolTerm::create($attributes);
            app(AuditLogger::class)->schoolTermCreated($schoolTerm);

            return $schoolTerm;
        });
    }

    /**
     * Pré-validação de criação usada pelo controlador para apresentar a
     * mensagem de unicidade/estado como aviso, sem reimplementar a regra.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function validateCreate(array $attributes): SchoolTermStatus
    {
        $status = $this->statusFrom($attributes);

        if ($this->duplicateExists($attributes)) {
            throw ValidationException::withMessages([
                'year' => 'Já existe um período letivo cadastrado para este ano e semestre. Use Editar para alterá-lo.',
            ]);
        }

        $this->assertSingleState($status);

        return $status;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(SchoolTerm $schoolTerm, array $attributes): SchoolTerm
    {
        $current = $schoolTerm->status_enum ?? $this->statusFrom(['status' => $schoolTerm->status]);
        $target = $this->validateUpdate($schoolTerm, $attributes);
        $justification = trim((string) ($attributes['justificativa'] ?? ''));

        $this->assertTransitionAllowed($current, $target, $justification);

        $attributes['status'] = $target->value;

        return DB::transaction(function () use ($schoolTerm, $attributes, $target, $justification) {
            $locked = SchoolTerm::whereKey($schoolTerm->getKey())->lockForUpdate()->firstOrFail();

            // FIS-001: o estado recebido do controlador pode estar obsoleto
            // (TOCTOU entre a carga e a transação). Recalcula o estado corrente
            // a partir da linha bloqueada e revalida as invariantes sob o lock,
            // de modo que as cascatas sejam decididas pelo estado real.
            $lockedCurrent = $locked->status_enum ?? $this->statusFrom(['status' => $locked->status]);

            $this->assertSingleState($target, $locked->getKey());
            $this->assertTransitionAllowed($lockedCurrent, $target, $justification);

            $selections = app(SelectionManagementService::class);

            // Reabertura: reconcilia seleções `Ativo` incompatíveis com o
            // estado `Encerrado` antes de gravar o novo estado (INV-002).
            if ($lockedCurrent === SchoolTermStatus::Encerrado && $target !== SchoolTermStatus::Encerrado) {
                $selections->concludeActiveSelections($locked);
            }

            $before = $locked->getAttributes();
            $locked->update($attributes);
            app(AuditLogger::class)->schoolTermUpdated($locked, $before);

            // Encerramento manual pela tela executa a mesma cascata
            // transacional do scheduler (RGN-002 / CTN-003).
            if ($target === SchoolTermStatus::Encerrado && $lockedCurrent !== SchoolTermStatus::Encerrado) {
                $selections->concludeActiveSelections($locked);
            }

            return $locked;
        });
    }

    /**
     * Fecha períodos vencidos, inclusive os que venceram enquanto o serviço
     * esteve indisponível (catch-up). É idempotente: um período já
     * `Encerrado` não é reprocessado.
     *
     * O último dia do período é inclusivo: só fecha quando o instante atual
     * ultrapassa 23:59:59 do dia de `finished_at` (RGN-001 / CTN-001).
     *
     * FIS-003: dono único de escrita de `school_terms`. O scheduler e o
     * `SchoolTermClosureService` delegam a este método, e a cascata de
     * seleções é delegada a `SelectionManagementService`.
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

                $this->closeLockedTerm($locked);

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
     * Deve ser chamado dentro de uma transação do chamador para que status e
     * seleções sejam atômicos (RGN-002 / CTN-002 / CTN-003).
     *
     * @return int quantidade de seleções concluídas
     */
    public function closeLockedTerm(SchoolTerm $term): int
    {
        $before = $term->getAttributes();
        $term->status = SchoolTermStatus::Encerrado->value;
        $term->save();

        app(AuditLogger::class)->schoolTermUpdated($term, $before);

        return $this->concludeActiveSelections($term);
    }

    /**
     * Delega a conclusão das seleções `Ativo` ao dono único de `selections`.
     *
     * @return int quantidade de seleções concluídas
     */
    public function concludeActiveSelections(SchoolTerm $term): int
    {
        return app(SelectionManagementService::class)->concludeActiveSelections($term);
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
     * Pré-validação de atualização (unicidade e estado único) usada pelo
     * controlador; transições inválidas continuam como erro de validação.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function validateUpdate(SchoolTerm $schoolTerm, array $attributes): SchoolTermStatus
    {
        $current = $schoolTerm->status_enum ?? $this->statusFrom(['status' => $schoolTerm->status]);
        $target = $this->statusFrom(['status' => $attributes['status'] ?? $current->value]);

        $this->assertSingleState($target, $schoolTerm->id);

        if ($this->duplicateExists($attributes, $schoolTerm->id)) {
            throw ValidationException::withMessages([
                'year' => 'Já existe outro período letivo cadastrado para este ano e semestre.',
            ]);
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function transition(SchoolTerm $schoolTerm, SchoolTermStatus $target, array $context = []): SchoolTerm
    {
        return $this->update($schoolTerm, array_merge($context, ['status' => $target->value]));
    }

    /**
     * Dono único de escrita de `school_terms`: a exclusão de período vazio
     * também passa pelo serviço, com auditoria na mesma transação.
     */
    public function delete(SchoolTerm $schoolTerm): void
    {
        DB::transaction(function () use ($schoolTerm) {
            app(AuditLogger::class)->emptyRecordDeleted($schoolTerm);
            $schoolTerm->delete();
        });
    }

    /**
     * Garante no máximo 1 "Em Preparação" e 1 "Em Andamento".
     */
    public function assertSingleState(SchoolTermStatus $status, ?int $exceptId = null): void
    {
        if ($status === SchoolTermStatus::Encerrado) {
            return;
        }

        $query = SchoolTerm::where('status', $status->value);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'status' => "O sistema permite apenas um período letivo com estado {$status->value} por vez.",
            ]);
        }
    }

    private function assertTransitionAllowed(SchoolTermStatus $current, SchoolTermStatus $target, string $justification): void
    {
        if ($current === $target) {
            return;
        }

        $allowed = [
            SchoolTermStatus::EmPreparacao->value => SchoolTermStatus::EmAndamento->value,
            SchoolTermStatus::EmAndamento->value => SchoolTermStatus::Encerrado->value,
        ];

        if (($allowed[$current->value] ?? null) === $target->value) {
            return;
        }

        $isAdmin = Auth::user()?->hasRole('Administrador') === true;

        if (! $isAdmin || $justification === '') {
            throw ValidationException::withMessages([
                'status' => 'Transição de período não permitida. Reabertura/ajuste exige Administrador e justificativa.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function duplicateExists(array $attributes, ?int $exceptId = null): bool
    {
        if (! isset($attributes['year'], $attributes['period'])) {
            return false;
        }

        $query = SchoolTerm::where('year', $attributes['year'])
            ->where('period', $attributes['period']);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function statusFrom(array $attributes): SchoolTermStatus
    {
        $status = SchoolTermStatus::fromLegacy($attributes['status'] ?? null);

        if ($status === null) {
            throw ValidationException::withMessages([
                'status' => 'Estado do período letivo inválido.',
            ]);
        }

        return $status;
    }
}
