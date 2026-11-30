<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Enums\SelectionStatus;
use App\Models\Frequency;
use App\Models\Instructor;
use App\Models\SchoolTerm;
use App\Models\Selection;
use App\Models\User;
use App\Support\CalendarWindow;
use Illuminate\Validation\ValidationException;

class FrequencyService
{
    /**
     * Meses letivos oficiais do semestre (março-junho ou agosto-novembro).
     *
     * @return array<int, int>
     */
    public function monthsForTerm(?SchoolTerm $term): array
    {
        if ($term === null) {
            return [];
        }

        return $term->period === '2° Semestre' ? [8, 9, 10, 11] : [3, 4, 5, 6];
    }

    /**
     * Valida se a frequência pode ser registrada/retificada.
     *
     * A retificação retroativa é permitida enquanto o semestre estiver
     * "Em Andamento"; meses futuros e o mês corrente antes do dia 20 ficam
     * bloqueados. A decisão não depende do usuário (a autorização é feita pelo
     * controller), mas o parâmetro mantém o contrato documentado.
     *
     * @throws ValidationException
     */
    public function assertEditable(Frequency $frequency, ?User $user = null): void
    {
        $selection = $this->selectionFor($frequency);

        if ($selection === null) {
            throw ValidationException::withMessages([
                'frequency' => 'Monitoria não encontrada para esta frequência.',
            ]);
        }

        if ($selection->status_enum !== SelectionStatus::Ativo) {
            throw ValidationException::withMessages([
                'frequency' => 'Esta monitoria encontra-se com status '.$selection->sitatl.'.',
            ]);
        }

        $term = $frequency->schoolclass?->schoolterm;

        if ($term === null) {
            throw ValidationException::withMessages([
                'frequency' => 'A turma desta frequência não possui período letivo.',
            ]);
        }

        if ($term->status_enum !== SchoolTermStatus::EmAndamento) {
            throw ValidationException::withMessages([
                'frequency' => 'A frequência só pode ser registrada enquanto o período letivo estiver Em Andamento.',
            ]);
        }

        $this->assertMonthReleased((int) $frequency->month);

        $months = $this->monthsForTerm($term);

        if (! in_array((int) $frequency->month, $months, true)) {
            throw ValidationException::withMessages([
                'frequency' => 'Mês inválido para o semestre: use março a junho ou agosto a novembro.',
            ]);
        }
    }

    /**
     * Identifica o autor do registro de frequência (RGN-005 / CTN-007).
     *
     * Usuário autenticado (docente, Secretaria ou Administrador) tem
     * precedência. No link assinado sem sessão, a autoria é o docente
     * responsável pela turma (solicitação de referência) ou, na ausência
     * dela, o primeiro docente vinculado à turma. Sem docente identificável o
     * fluxo falha fechado, pois não é permitido gravar presença sem autoria.
     *
     * @return array{actor_user_id: int|null, actor_codpes: string, actor_name: string, actor_role: string}
     *
     * @throws ValidationException
     */
    public function resolveActor(Frequency $frequency, ?User $user = null): array
    {
        if ($user !== null) {
            $codpes = (string) $user->codpes;

            return [
                'actor_user_id' => (int) $user->getKey(),
                'actor_codpes' => $codpes,
                'actor_name' => $this->actorName($codpes, $user->nome_exibicao),
                'actor_role' => $this->actorRole($user),
            ];
        }

        $instructor = $this->responsibleInstructor($frequency);

        if ($instructor === null) {
            throw ValidationException::withMessages([
                'frequency' => 'Não foi possível identificar o docente responsável por esta turma.',
            ]);
        }

        return [
            'actor_user_id' => null,
            'actor_codpes' => (string) $instructor->codpes,
            'actor_name' => (string) $instructor->getNomeExibicaoAttribute(),
            'actor_role' => 'Docente',
        ];
    }

    /**
     * Docente responsável pelo monitor: o da solicitação de referência do
     * vínculo e, como fallback, o primeiro docente da turma.
     */
    private function responsibleInstructor(Frequency $frequency): ?Instructor
    {
        $selection = $this->selectionFor($frequency);
        $instructor = $selection?->requisition?->instructor;

        if ($instructor !== null) {
            return $instructor;
        }

        return $frequency->schoolclass?->instructors()->orderBy('instructors.id')->first();
    }

    private function actorRole(User $user): string
    {
        if ($user->hasRole('Secretaria')) {
            return 'Secretaria';
        }

        if ($user->hasRole('Administrador')) {
            return 'Administrador';
        }

        if ($user->hasRole('Docente')) {
            return 'Docente';
        }

        return (string) ($user->getRoleNames()->first() ?? 'Usuário');
    }

    private function actorName(string $codpes, ?string $fallback): string
    {
        $instructor = Instructor::query()->where('codpes', $codpes)->first();

        if ($instructor !== null) {
            return (string) $instructor->getNomeExibicaoAttribute();
        }

        return (string) ($fallback ?: $codpes);
    }

    /**
     * Motivo de bloqueio exibido na tela de confirmação (ou null se liberado).
     */
    public function blockedReason(Frequency $frequency): ?string
    {
        try {
            $this->assertEditable($frequency);
        } catch (ValidationException $exception) {
            return $exception->errors()['frequency'][0] ?? 'Frequência bloqueada.';
        }

        return null;
    }

    public function selectionFor(Frequency $frequency): ?Selection
    {
        if ($frequency->selection_id) {
            return Selection::find($frequency->selection_id);
        }

        // Legado sem vínculo explícito: resolve apenas entre seleções eleitas,
        // preferindo a vigente e, em seguida, a mais recente.
        return Selection::whereBelongsTo($frequency->schoolclass)
            ->whereBelongsTo($frequency->student)
            ->whereIn('sitatl', [
                SelectionStatus::Ativo->value,
                SelectionStatus::Concluido->value,
                'Concluido',
            ])
            ->orderByRaw(
                "CASE WHEN sitatl = ? THEN 0 ELSE 1 END",
                [SelectionStatus::Ativo->value]
            )
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @throws ValidationException
     */
    private function assertMonthReleased(int $month): void
    {
        $now = CalendarWindow::now();

        if ($month > (int) $now->month || ($month === (int) $now->month && (int) $now->day < 20)) {
            $meses = $this->monthNames();

            throw ValidationException::withMessages([
                'frequency' => 'A frequência de '.$meses[$month].' só será liberada a partir do dia 20/'.$month.'.',
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function monthNames(): array
    {
        return [
            1 => 'janeiro',
            2 => 'fevereiro',
            3 => 'março',
            4 => 'abril',
            5 => 'maio',
            6 => 'junho',
            7 => 'julho',
            8 => 'agosto',
            9 => 'setembro',
            10 => 'outubro',
            11 => 'novembro',
            12 => 'dezembro',
        ];
    }
}
