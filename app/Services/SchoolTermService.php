<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Models\SchoolTerm;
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
        $status = $this->statusFrom($attributes);

        if ($this->duplicateExists($attributes)) {
            throw ValidationException::withMessages([
                'year' => 'Já existe um período letivo cadastrado para este ano e semestre. Use Editar para alterá-lo.',
            ]);
        }

        $this->assertSingleState($status);

        $attributes['status'] = $status->value;

        return DB::transaction(function () use ($attributes) {
            $schoolTerm = SchoolTerm::create($attributes);
            app(AuditLogger::class)->schoolTermCreated($schoolTerm);

            return $schoolTerm;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(SchoolTerm $schoolTerm, array $attributes): SchoolTerm
    {
        $current = $schoolTerm->status_enum ?? $this->statusFrom(['status' => $schoolTerm->status]);
        $target = $this->statusFrom(['status' => $attributes['status'] ?? $current->value]);
        $justification = trim((string) ($attributes['justificativa'] ?? ''));

        $this->assertTransitionAllowed($current, $target, $justification);
        $this->assertSingleState($target, $schoolTerm->id);

        if ($this->duplicateExists($attributes, $schoolTerm->id)) {
            throw ValidationException::withMessages([
                'year' => 'Já existe outro período letivo cadastrado para este ano e semestre.',
            ]);
        }

        $attributes['status'] = $target->value;

        return DB::transaction(function () use ($schoolTerm, $attributes, $target, $justification) {
            $locked = SchoolTerm::whereKey($schoolTerm->getKey())->lockForUpdate()->firstOrFail();

            // FIS-001: o estado recebido do controlador pode estar obsoleto
            // (TOCTOU entre a carga e a transação). Recalcula o estado corrente
            // a partir da linha bloqueada e revalida as invariantes sob o lock,
            // de modo que as cascatas sejam decididas pelo estado real.
            $lockedCurrent = $locked->status_enum ?? $this->statusFrom(['status' => $locked->status]);

            $this->assertTransitionAllowed($lockedCurrent, $target, $justification);
            $this->assertSingleState($target, $locked->getKey());

            $closure = app(SchoolTermClosureService::class);

            // Reabertura: reconcilia seleções `Ativo` incompatíveis com o
            // estado `Encerrado` antes de gravar o novo estado (INV-002).
            if ($lockedCurrent === SchoolTermStatus::Encerrado && $target !== SchoolTermStatus::Encerrado) {
                $closure->reconcileForReopen($locked);
            }

            $before = $locked->getAttributes();
            $locked->update($attributes);
            app(AuditLogger::class)->schoolTermUpdated($locked, $before);

            // Encerramento manual pela tela executa a mesma cascata
            // transacional do scheduler (RGN-002 / CTN-003).
            if ($target === SchoolTermStatus::Encerrado && $lockedCurrent !== SchoolTermStatus::Encerrado) {
                $closure->concludeActiveSelections($locked);
            }

            return $locked;
        });
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function transition(SchoolTerm $schoolTerm, SchoolTermStatus $target, array $context = []): SchoolTerm
    {
        return $this->update($schoolTerm, array_merge($context, ['status' => $target->value]));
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
