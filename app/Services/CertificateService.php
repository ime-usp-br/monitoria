<?php

namespace App\Services;

use App\Enums\SelectionStatus;
use App\Mail\NotifyCertificateRequest;
use App\Models\CertificateRequest;
use App\Models\Frequency;
use App\Models\MailTemplate;
use App\Models\Selection;
use App\Models\User;
use App\Rules\SafeLatexValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CertificateService
{
    /**
     * Valida se a seleção pode gerar/solicitar Atestado de Monitoria.
     *
     * @throws ValidationException
     */
    public function assertEligible(Selection $selection): SelectionStatus
    {
        $status = $selection->status_enum ?? SelectionStatus::fromLegacy($selection->sitatl);

        if (! in_array($status, [SelectionStatus::Ativo, SelectionStatus::Concluido], true)) {
            throw ValidationException::withMessages([
                'certificate' => 'Não é possível emitir Atestado de Monitoria para monitoria com status '.$selection->sitatl.'.',
            ]);
        }

        // Nenhum documento oficial novo sem docente responsável identificado
        // (RGN-008 / INV-008).
        $this->assertResponsibleInstructor($selection);

        if ($status === SelectionStatus::Ativo) {
            $this->assertSafeMetadata($selection);

            return $status;
        }

        $minimum = max(1, (int) config('certificate.min_frequencies', 1));
        $registered = Frequency::where('selection_id', $selection->getKey())
            ->where('student_id', $selection->student_id)
            ->where('school_class_id', $selection->school_class_id)
            ->where('registered', true)
            ->count();

        if ($registered < $minimum) {
            throw ValidationException::withMessages([
                'certificate' => "O Atestado de Conclusão exige ao menos {$minimum} frequência(s) registrada(s); esta monitoria possui {$registered}.",
            ]);
        }

        $this->assertSafeMetadata($selection);

        return $status;
    }

    /**
     * Registra a solicitação, o protocolo e o envio à Secretaria.
     *
     * @throws ValidationException
     */
    public function request(Selection $selection, User $actor): CertificateRequest
    {
        $this->assertEligible($selection);

        $secretariaEmail = trim((string) config('certificate.secretaria_email'));

        if ($secretariaEmail === '') {
            throw ValidationException::withMessages([
                'certificate' => 'CERTIFICATE_SECRETARIA_EMAIL não está configurado; a solicitação não pode ser registrada sem um destinatário válido.',
            ]);
        }

        $mailtemplate = MailTemplate::where('mail_class', 'NotifyCertificateRequest')
            ->where('active', true)
            ->where('sending_frequency', 'Manual')
            ->first();

        if (! $mailtemplate) {
            throw ValidationException::withMessages([
                'certificate' => 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar a Secretaria sobre a solicitação de Atestado de Monitoria.',
            ]);
        }

        $snapshot = $selection->responsibleInstructorSnapshot();

        $certificateRequest = DB::transaction(function () use ($selection, $actor, $snapshot) {
            $previous = CertificateRequest::where('selection_id', $selection->id)
                ->latest('id')
                ->first();

            if ($previous !== null && ! $previous->allowsNewRequest()) {
                throw ValidationException::withMessages([
                    'certificate' => 'Já existe um pedido de Atestado de Monitoria com status '.$previous->status
                        .'. Um novo pedido só é permitido após erro ou cancelamento do anterior.',
                ]);
            }

            $certificateRequest = CertificateRequest::create(array_merge($snapshot, [
                'selection_id' => $selection->id,
                'requested_by_user_id' => $actor->id,
                'requested_codpes' => (string) $actor->codpes,
                'school_term_id' => $selection->school_term_id,
                'requested_at' => now(),
                'status' => CertificateRequest::STATUS_PENDENTE,
                'protocol' => $this->newProtocol(),
                'reissued_from_id' => $previous?->id,
            ]));

            app(AuditLogger::class)->certificateRequested($certificateRequest, $actor);

            return $certificateRequest;
        });

        try {
            app(MailOutboxService::class)->queue(
                new NotifyCertificateRequest($selection, $mailtemplate),
                $secretariaEmail,
                $certificateRequest->id
            );
        } catch (Throwable $exception) {
            $certificateRequest->status = CertificateRequest::STATUS_ERRO;
            $certificateRequest->save();

            throw $exception;
        }

        return $certificateRequest;
    }

    public function templateFor(Selection $selection): string
    {
        return $this->assertEligible($selection) === SelectionStatus::Concluido
            ? 'certificates.completed'
            : 'certificates.ongoing';
    }

    public function filenameFor(Selection $selection): string
    {
        return 'atestado_'.$selection->student->codpes.'.pdf';
    }

    private function newProtocol(): string
    {
        do {
            $protocol = now()->format('Ymd').'-'.strtoupper(Str::random(10));
        } while (CertificateRequest::where('protocol', $protocol)->exists());

        return $protocol;
    }

    /**
     * @throws ValidationException
     */
    private function assertResponsibleInstructor(Selection $selection): void
    {
        if (! $selection->responsibleInstructorSnapshot()['instructor_id']) {
            throw ValidationException::withMessages([
                'certificate' => 'Não há docente responsável identificado para esta monitoria; o atestado não pode ser emitido.',
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertSafeMetadata(Selection $selection): void
    {
        Validator::make([
            'coddis' => $selection->schoolclass?->coddis,
            'nomdis' => $selection->schoolclass?->nomdis,
        ], [
            'coddis' => [new SafeLatexValue()],
            'nomdis' => [new SafeLatexValue()],
        ])->validate();
    }
}
