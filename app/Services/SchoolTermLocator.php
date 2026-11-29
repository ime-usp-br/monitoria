<?php

namespace App\Services;

use App\Enums\SchoolTermStatus;
use App\Models\SchoolTerm;
use App\Support\CalendarWindow;
use Carbon\Carbon;

class SchoolTermLocator
{
    /**
     * Etapas explícitas e os estados aceitos, em ordem de preferência.
     *
     * @var array<string, array<int, SchoolTermStatus>>
     */
    private const STAGES = [
        'preparacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'turmas' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'solicitacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'inscricao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'selecao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'confirmacao' => [SchoolTermStatus::EmPreparacao, SchoolTermStatus::EmAndamento],
        'andamento' => [SchoolTermStatus::EmAndamento],
        'frequencia' => [SchoolTermStatus::EmAndamento],
        'desligamento' => [SchoolTermStatus::EmAndamento],
        'avaliacao' => [SchoolTermStatus::EmAndamento],
        'encerrado' => [SchoolTermStatus::Encerrado],
        'atestado' => [SchoolTermStatus::Encerrado],
        'relatorio' => [SchoolTermStatus::Encerrado],
    ];

    /**
     * Janela civil correspondente a cada etapa que possui prazo próprio.
     *
     * @var array<string, array<int, string>>
     */
    private const WINDOWS = [
        'solicitacao' => ['start_date_requisitions', 'end_date_requisitions'],
        'inscricao' => ['start_date_enrollments', 'end_date_enrollments'],
        'avaliacao' => ['start_date_evaluations', 'end_date_evaluations'],
    ];

    /** @var array<string, SchoolTerm|null> */
    private array $memo = [];

    public function currentFor(SchoolTermStatus $status): ?SchoolTerm
    {
        $key = 'status:'.$status->value;

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = SchoolTerm::where('status', $status->value)
                ->orderByDesc('year')
                ->orderByDesc('period')
                ->first();
        }

        return $this->memo[$key];
    }

    public function forPeriodoId(?int $periodoId): ?SchoolTerm
    {
        if ($periodoId === null) {
            return null;
        }

        $key = 'periodo:'.$periodoId;

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = SchoolTerm::find($periodoId);
        }

        return $this->memo[$key];
    }

    /**
     * Resolve o período cuja etapa está vigente reconciliando o status
     * canônico com a janela civil correspondente. A janela é inclusiva até
     * 23:59:59 do último dia.
     */
    public function activeWindowFor(string $stage, ?Carbon $moment = null): ?SchoolTerm
    {
        $window = self::WINDOWS[$stage] ?? null;
        $statuses = self::STAGES[$stage] ?? null;

        if ($window === null || $statuses === null) {
            return null;
        }

        $moment ??= CalendarWindow::now();

        $key = 'window:'.$stage.':'.$moment->format('Y-m-d H:i:s');

        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $statusValues = array_map(
            static fn (SchoolTermStatus $status): string => $status->value,
            $statuses
        );

        $term = SchoolTerm::query()
            ->whereIn('status', $statusValues)
            ->whereDate($window[0], '<=', $moment->toDateString())
            ->whereDate($window[1], '>=', $moment->toDateString())
            ->orderByDesc('year')
            ->orderByDesc('period')
            ->get()
            ->first(static fn (SchoolTerm $candidate): bool => CalendarWindow::isOpen(
                $candidate->{$window[0]},
                $candidate->{$window[1]},
                $moment
            ));

        return $this->memo[$key] = $term;
    }

    public function isWindowOpen(string $stage, ?Carbon $moment = null): bool
    {
        return $this->activeWindowFor($stage, $moment) !== null;
    }

    /**
     * Resolve o período da etapa solicitada, sem singleton implícito.
     */
    public function forStage(string $stage, ?int $periodoId = null): ?SchoolTerm
    {
        if ($periodoId !== null) {
            return $this->forPeriodoId($periodoId);
        }

        $statuses = self::STAGES[$stage] ?? null;

        if ($statuses === null) {
            return null;
        }

        foreach ($statuses as $status) {
            $term = $this->currentFor($status);

            if ($term !== null) {
                return $term;
            }
        }

        return null;
    }
}
