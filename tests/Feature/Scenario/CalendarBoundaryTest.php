<?php

namespace Tests\Feature\Scenario;

use App\Models\SchoolTerm;
use App\Support\CalendarWindow;
use Carbon\Carbon;

class CalendarBoundaryTest extends ScenarioTestCase
{
    public function test_avaliacao_aberta_ate_235959_do_ultimo_dia(): void
    {
        $term = $this->createOpenTerm([
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-07-31 23:59:59', 'America/Sao_Paulo'));
        $this->assertSame(1, $term->isInEvaluationPeriod());
        $this->assertSame(1, SchoolTerm::isEvaluationPeriod());

        Carbon::setTestNow(Carbon::parse('2026-08-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, $term->fresh()->isInEvaluationPeriod());
        $this->assertSame(0, SchoolTerm::isEvaluationPeriod());

        Carbon::setTestNow();
    }

    public function test_solicitacao_aberta_ate_235959_do_ultimo_dia(): void
    {
        $this->createOpenTerm([
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-02-28 23:59:59', 'America/Sao_Paulo'));
        $this->assertSame(1, SchoolTerm::isRequisitionPeriod());
        $this->assertNotNull(SchoolTerm::getSchoolTermInRequisitionPeriod());

        Carbon::setTestNow(Carbon::parse('2026-03-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isRequisitionPeriod());

        Carbon::setTestNow();
    }

    public function test_inscricao_aberta_ate_235959_do_ultimo_dia(): void
    {
        $this->createOpenTerm([
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-31 23:59:59', 'America/Sao_Paulo'));
        $this->assertSame(1, SchoolTerm::isEnrollmentPeriod());
        $this->assertNotNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow(Carbon::parse('2026-04-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());

        Carbon::setTestNow();
    }

    public function test_status_encerrado_com_datas_abertas_nao_decide_vigencia(): void
    {
        $this->createClosedTerm([
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-02-15 12:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isRequisitionPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInRequisitionPeriod());

        Carbon::setTestNow(Carbon::parse('2026-03-15 12:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow(Carbon::parse('2026-07-15 12:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isEvaluationPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEvaluationPeriod());

        Carbon::setTestNow();
    }

    public function test_status_em_andamento_com_datas_expiradas_nao_decide_vigencia(): void
    {
        $this->createOpenTerm([
            'start_date_requisitions' => '01/02/2026',
            'end_date_requisitions' => '28/02/2026',
            'start_date_enrollments' => '01/03/2026',
            'end_date_enrollments' => '31/03/2026',
            'start_date_evaluations' => '01/07/2026',
            'end_date_evaluations' => '31/07/2026',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-03-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isRequisitionPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInRequisitionPeriod());

        Carbon::setTestNow(Carbon::parse('2026-04-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isEnrollmentPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEnrollmentPeriod());

        Carbon::setTestNow(Carbon::parse('2026-08-01 00:00:00', 'America/Sao_Paulo'));
        $this->assertSame(0, SchoolTerm::isEvaluationPeriod());
        $this->assertNull(SchoolTerm::getSchoolTermInEvaluationPeriod());

        Carbon::setTestNow();
    }

    public function test_calendar_window_usa_fuso_de_sao_paulo_e_fim_do_dia(): void
    {
        $this->assertSame('America/Sao_Paulo', CalendarWindow::timezone());

        $end = CalendarWindow::endOfDayInclusive('31/07/2026');
        $this->assertSame('2026-07-31 23:59:59', $end->format('Y-m-d H:i:s'));
        $this->assertSame('America/Sao_Paulo', $end->getTimezone()->getName());

        $before = Carbon::parse('2026-07-31 23:59:59', 'America/Sao_Paulo');
        $after = Carbon::parse('2026-08-01 00:00:00', 'America/Sao_Paulo');

        $this->assertTrue(CalendarWindow::isOpen('01/07/2026', '31/07/2026', $before));
        $this->assertFalse(CalendarWindow::isOpen('01/07/2026', '31/07/2026', $after));
    }
}
