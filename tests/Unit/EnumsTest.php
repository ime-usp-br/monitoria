<?php

namespace Tests\Unit;

use App\Enums\MailSendingFrequency;
use App\Enums\RequisitionPriority;
use App\Enums\SchoolTermStatus;
use App\Enums\SelectionOrigin;
use App\Enums\SelectionStatus;
use App\Support\SelectionStatusMachine;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EnumsTest extends TestCase
{
    public function test_school_term_status_values_labels_and_legacy_mapping(): void
    {
        $this->assertSame(
            ['Em Preparação', 'Em Andamento', 'Encerrado'],
            SchoolTermStatus::values()
        );
        $this->assertSame('Em Andamento', SchoolTermStatus::EmAndamento->label());
        $this->assertSame(SchoolTermStatus::EmAndamento, SchoolTermStatus::fromLegacy('Aberto'));
        $this->assertSame(SchoolTermStatus::Encerrado, SchoolTermStatus::fromLegacy('Fechado'));
        $this->assertSame(SchoolTermStatus::EmPreparacao, SchoolTermStatus::fromLegacy('Em Preparação'));
        $this->assertNull(SchoolTermStatus::fromLegacy('Semi-aberto'));
    }

    public function test_selection_status_values_labels_vigencia_and_legacy_mapping(): void
    {
        $this->assertSame(
            ['Aguardando Confirmação', 'Recusado', 'Ativo', 'Concluído', 'Desligado'],
            SelectionStatus::values()
        );
        $this->assertSame(SelectionStatus::AguardandoConfirmacao, SelectionStatus::fromLegacy('Selecionado'));
        $this->assertSame(SelectionStatus::Concluido, SelectionStatus::fromLegacy('Concluido'));
        $this->assertSame(SelectionStatus::Ativo, SelectionStatus::fromLegacy('Ativo'));
        $this->assertNull(SelectionStatus::fromLegacy('Inexistente'));

        $this->assertTrue(SelectionStatus::AguardandoConfirmacao->isVigente());
        $this->assertTrue(SelectionStatus::Ativo->isVigente());
        $this->assertFalse(SelectionStatus::Recusado->isVigente());
        $this->assertTrue(SelectionStatus::Recusado->isFinal());
        $this->assertTrue(SelectionStatus::Concluido->isFinal());
        $this->assertTrue(SelectionStatus::Desligado->isFinal());
        $this->assertFalse(SelectionStatus::Ativo->isFinal());

        $this->assertSame(['Aguardando Confirmação', 'Ativo'], SelectionStatus::activeValues());
    }

    public function test_mail_sending_frequency_legacy_mapping(): void
    {
        $this->assertSame([ 'Única', 'Mensal', 'Inicio do período de avaliação', 'Final do período de avaliação', 'Manual' ], MailSendingFrequency::values());
        $this->assertSame(MailSendingFrequency::Unica, MailSendingFrequency::fromLegacy('Única'));
        $this->assertSame(MailSendingFrequency::InicioAvaliacao, MailSendingFrequency::fromLegacy('Início do período de avaliação'));
        $this->assertSame(MailSendingFrequency::FinalAvaliacao, MailSendingFrequency::fromLegacy('Fim do período de avaliação'));
        $this->assertSame(MailSendingFrequency::Manual, MailSendingFrequency::fromLegacy('Manual'));
        $this->assertNull(MailSendingFrequency::fromLegacy('Outro'));
    }

    public function test_requisition_priority_and_selection_origin(): void
    {
        $this->assertSame([1, 2, 3], RequisitionPriority::values());
        $this->assertSame(RequisitionPriority::Imprescindivel, RequisitionPriority::fromLegacy('3'));
        $this->assertSame(RequisitionPriority::ExtremamenteNecessario, RequisitionPriority::fromLegacy(2));
        $this->assertSame('Imprescindivel', RequisitionPriority::Imprescindivel->label());

        $this->assertSame(['inscricao', 'eleicao_nao_inscrito', 'importacao_legada'], SelectionOrigin::values());
        $this->assertSame('Eleição de aluno não inscrito', SelectionOrigin::EleicaoNaoInscrito->label());
    }

    public function test_selection_status_machine_transitions(): void
    {
        $this->assertTrue(SelectionStatusMachine::canTransition(SelectionStatus::AguardandoConfirmacao, SelectionStatus::Ativo));
        $this->assertTrue(SelectionStatusMachine::canTransition(SelectionStatus::AguardandoConfirmacao, SelectionStatus::Recusado));
        $this->assertTrue(SelectionStatusMachine::canTransition(SelectionStatus::Ativo, SelectionStatus::Desligado));
        $this->assertTrue(SelectionStatusMachine::canTransition(SelectionStatus::Ativo, SelectionStatus::Concluido));

        $this->assertFalse(SelectionStatusMachine::canTransition(SelectionStatus::Ativo, SelectionStatus::Recusado));
        $this->assertFalse(SelectionStatusMachine::canTransition(SelectionStatus::Concluido, SelectionStatus::Ativo));
        $this->assertFalse(SelectionStatusMachine::canTransition(SelectionStatus::Desligado, SelectionStatus::Ativo));

        $this->assertTrue(SelectionStatusMachine::canPreterir(SelectionStatus::AguardandoConfirmacao));
        $this->assertFalse(SelectionStatusMachine::canPreterir(SelectionStatus::Ativo));
        $this->assertTrue(SelectionStatusMachine::canDesligar(SelectionStatus::Ativo));
        $this->assertFalse(SelectionStatusMachine::canDesligar(SelectionStatus::AguardandoConfirmacao));
        $this->assertTrue(SelectionStatusMachine::canReeleger(SelectionStatus::Recusado));
        $this->assertTrue(SelectionStatusMachine::canReeleger(SelectionStatus::Desligado));
        $this->assertFalse(SelectionStatusMachine::canReeleger(SelectionStatus::Ativo));
    }

    public function test_selection_status_machine_rejects_invalid_transition(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SelectionStatusMachine::assertTransition(SelectionStatus::Ativo, SelectionStatus::Recusado);
    }

    public function test_database_domains_are_derived_from_the_canonical_enums(): void
    {
        $this->assertSame(
            ['Aguardando Confirmação', 'Recusado', 'Ativo', 'Concluído', 'Desligado', 'Selecionado', 'Concluido'],
            SelectionStatus::databaseValues()
        );
        $this->assertSame(
            ['Em Preparação', 'Em Andamento', 'Encerrado', 'Aberto', 'Fechado'],
            SchoolTermStatus::databaseValues()
        );
        $this->assertSame(['1', '2', '3'], RequisitionPriority::databaseValues());
    }
}
