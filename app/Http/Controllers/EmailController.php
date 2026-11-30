<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Http\Requests\TriggerSelectionsRequest;
use App\Http\Requests\TriggerSelectionConfirmationsRequest;
use App\Http\Requests\TriggerAttendanceRecordsRequest;
use App\Http\Requests\TriggerSelfEvaluationsRequest;
use App\Http\Requests\TriggerInstructorEvaluationsRequest;
use App\Http\Requests\IndexAttendanceRecordsRequest;
use App\Mail\NotifySelectStudent;
use App\Mail\NotifyInstructorAboutSelectAssistant;
use App\Mail\NotifyInstructorAboutAttendanceRecord;
use App\Mail\NotifyStudentAboutSelfEvaluation;
use App\Mail\NotifyInstructorAboutEvaluation;
use App\Services\MailOutboxService;
use Illuminate\Support\Facades\Gate;
use \Illuminate\Support\Facades\URL;
use App\Models\SchoolClass;
use App\Models\MailTemplate;
use App\Models\SchoolTerm;
use App\Models\Frequency;
use App\Models\Selection;
use App\Models\Student;
use App\Enums\SelectionStatus;
use App\Services\SchoolTermLocator;
use App\Services\SelectionConfirmationService;
use App\Support\PublicLink;
use Illuminate\Validation\ValidationException;
use Session;

class EmailController extends Controller
{
    public function index()
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        return view('emails.index');
    }

    public function indexSelections(Request $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        $turmas = SchoolClass::whereBelongsTo($schoolterm)
            ->whereHas('selections')
            ->when($search, function($query) use ($search){
                $query->where(function($query) use ($search){
                    $query->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            })
            ->with(['department', 'instructors', 'selections.student'])
            ->orderBy('coddis')
            ->paginate(20)
            ->withQueryString();

        return view('emails.indexSelections', compact(["turmas", "schoolterm"]));
    }

    public function indexSelectionConfirmations(Request $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('selecao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        $query = Selection::where('sitatl', SelectionStatus::AguardandoConfirmacao->value)
            ->whereHas('schoolclass', function($query) use ($schoolterm){
                $query->whereBelongsTo($schoolterm);
            });

        $this->applySelectionSearch($query, $search);

        $selections = $query
            ->orderBy(Student::select('nompes')->whereColumn('students.id', 'selections.student_id'))
            ->paginate(20)
            ->withQueryString();

        return view('emails.indexSelectionConfirmations', compact(['selections', 'schoolterm']));
    }

    public function triggerSelectionConfirmations(TriggerSelectionConfirmationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();
        $selections = Selection::whereIn('id', $validated['selections_id'])->get();

        try {
            $sent = app(SelectionConfirmationService::class)->sendBatch($selections, request()->user());
        } catch (ValidationException $e) {
            Session::flash('alert-warning', collect($e->errors())->flatten()->first());
            return back();
        }

        Session::flash('alert-info', $sent.' convocação(ões) adicionada(s) à fila de envio.');
        return back();
    }
    
    public function indexAttendanceRecords(IndexAttendanceRecordsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('frequencia');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $months = $schoolterm->period == "1° Semestre" ? [3,4,5,6] : [8,9,10,11];

        $validated = $request->validated();

        if(isset($validated['month'])){
            if(in_array($validated['month'], $months)){
                $month = $validated["month"];
            }else{
                Session::flash('alert-warning', 'Mês inválido para o '.$schoolterm->period.'.');
                return back();
            }
        }else{
            $month = date("d") >= 20 ? date("m") : ((int)date("m"))-1; 
            if(!in_array($month, $months)){
                $month_for_comparison_str = str_pad((int)$month, 2, '0', STR_PAD_LEFT);
                $current_year_for_comparison = date("Y");
                if ((int)$month == 0 && (int)date("m") == 1 && (int)date("d") < 20) {
                    $current_year_for_comparison = (int)date("Y") - 1;
                    $month_for_comparison_str = "12";
                }


                if($current_year_for_comparison."-".$month_for_comparison_str < $schoolterm->year."-".str_pad($months[0], 2, '0', STR_PAD_LEFT)){
                    $month = $months[0];
                }elseif($current_year_for_comparison."-".$month_for_comparison_str > $schoolterm->year."-".str_pad($months[3], 2, '0', STR_PAD_LEFT)){
                    $month = $months[3];
                }
            }
        }

        $month = (int)$month;
        $search = $validated['search'] ?? null;

        $query = Frequency::where('month', $month)
        ->where('registered', false)
        ->whereHas('schoolclass.schoolterm', function ($query) use ($schoolterm) {
            $query->where('id', $schoolterm->id);
        })
        ->whereHas('student.selections', function ($query) {
            $query->where('sitatl', 'Ativo')
                  ->whereColumn('selections.school_class_id', 'frequencies.school_class_id');
        });

        if($search){
            $query->where(function($query) use ($search){
                $query->whereHas('student', function($student) use ($search){
                    $student->where('nompes', 'like', '%'.$search.'%')
                        ->orWhere('nome_social', 'like', '%'.$search.'%')
                        ->orWhere('codpes', 'like', $search.'%')
                        ->orWhere('codema', 'like', '%'.$search.'%');
                })->orWhereHas('schoolclass', function($schoolclass) use ($search){
                    $schoolclass->where('coddis', 'like', '%'.$search.'%')
                        ->orWhere('codtur', 'like', '%'.$search.'%')
                        ->orWhere('nomdis', 'like', '%'.$search.'%');
                });
            });
        }

        $frequencies = $query
            ->orderBy(Student::select('nompes')->whereColumn('students.id', 'frequencies.student_id'))
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return view('emails.indexAttendanceRecords', compact(["schoolterm","frequencies", "month"]));
    }

    public function indexSelfEvaluations(Request $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('avaliacao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        $query = Selection::whereHas("schoolclass", function($query)use($schoolterm){
            $query->whereBelongsTo($schoolterm);
        })->whereIn("sitatl", [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->doesntHave("selfevaluation");

        $this->applySelectionSearch($query, $search);

        $selections = $query
            ->orderBy(Student::select('nompes')->whereColumn('students.id', 'selections.student_id'))
            ->paginate(20)
            ->withQueryString();

        return view('emails.indexSelfEvaluations', compact(["schoolterm", "selections"]));
    }

    public function indexInstructorEvaluations(Request $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $schoolterm = app(SchoolTermLocator::class)->forStage('avaliacao');

        if(!$schoolterm){
            Session::flash('alert-warning', 'Não foi encontrado um periodo letivo.');
            return back();
        }

        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;

        $query = Selection::whereHas("schoolclass", function($query)use($schoolterm){
            $query->whereBelongsTo($schoolterm);
        })->whereIn("sitatl", [SelectionStatus::Ativo->value, SelectionStatus::Concluido->value])->doesntHave("instructorevaluation");

        $this->applySelectionSearch($query, $search);

        $selections = $query
            ->orderBy(Student::select('nompes')->whereColumn('students.id', 'selections.student_id'))
            ->paginate(20)
            ->withQueryString();

        return view('emails.indexInstructorEvaluations', compact(["schoolterm", "selections"]));
    }

    public function triggerSelections(TriggerSelectionsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();
        
        $mailtemplate_instructor = MailTemplate::where("mail_class", "NotifyInstructorAboutSelectAssistant")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate_instructor){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre o resultado da seleção.');
            return back();
        }
        
        $mailtemplate_tutor = MailTemplate::where("mail_class", "NotifySelectStudent")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate_tutor){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os monitores sobre o resultado da seleção.');
            return back();
        }

        if (! $this->withinBatchCap($validated['school_classes_id'])) {
            return back();
        }

        $outbox = app(MailOutboxService::class);
        $ids = array_values(array_unique($validated['school_classes_id']));
        $stats = $this->newDispatchStats();
        $cap = $this->batchCap();

        $enqueue = function ($mailable, string $recipient, string $mailClass, string $scope) use ($outbox, &$stats, $cap): bool {
            if ($stats['created'] >= $cap) {
                $stats['capped'] = true;
                return false;
            }

            $row = $outbox->queue($mailable, $recipient, null, $this->idempotencyKey($mailClass, $recipient, $scope));
            $row->wasRecentlyCreated ? $stats['created']++ : $stats['reused']++;

            return true;
        };

        SchoolClass::whereIn('id', $ids)->chunkById($this->batchChunkSize(), function ($turmas) use ($enqueue, $mailtemplate_instructor, $mailtemplate_tutor) {
            foreach($turmas as $turma){
                foreach($turma->instructors as $docente){
                    if(empty($docente->codema)){
                        continue;
                    }

                    $queued = $enqueue(
                        new NotifyInstructorAboutSelectAssistant($turma, $mailtemplate_instructor),
                        $docente->codema,
                        NotifyInstructorAboutSelectAssistant::class,
                        'class:'.$turma->getKey().':instructor:'.$docente->codpes.':template:'.$mailtemplate_instructor->getKey()
                    );

                    if (! $queued) {
                        return false;
                    }
                }

                foreach($turma->selections as $selecao){
                    if(empty($selecao->student->codema)){
                        continue;
                    }

                    $queued = $enqueue(
                        new NotifySelectStudent($selecao->student, $turma, $mailtemplate_tutor),
                        $selecao->student->codema,
                        NotifySelectStudent::class,
                        'selection:'.$selecao->getKey().':template:'.$mailtemplate_tutor->getKey()
                    );

                    if (! $queued) {
                        return false;
                    }
                }
            }

            return true;
        });

        $this->flashDispatchResult($stats);
        return back();
    }

    public function triggerAttendanceRecords(TriggerAttendanceRecordsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyInstructorAboutAttendanceRecord")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre a frequência dos monitores.');
            return back();
        }

        if (! $this->withinBatchCap($validated["frequencies_id"])) {
            return back();
        }

        $outbox = app(MailOutboxService::class);
        $ids = array_values(array_unique($validated["frequencies_id"]));
        $stats = $this->newDispatchStats();
        $cap = $this->batchCap();

        $enqueue = function ($mailable, string $recipient, string $mailClass, string $scope) use ($outbox, &$stats, $cap): bool {
            if ($stats['created'] >= $cap) {
                $stats['capped'] = true;
                return false;
            }

            $row = $outbox->queue($mailable, $recipient, null, $this->idempotencyKey($mailClass, $recipient, $scope));
            $row->wasRecentlyCreated ? $stats['created']++ : $stats['reused']++;

            return true;
        };

        Frequency::whereIn('id', $ids)->chunkById($this->batchChunkSize(), function ($frequencies) use ($enqueue, $mailtemplate) {
            foreach($frequencies as $frequency){
                $ativa = $frequency->schoolclass?->selections()
                    ->where('student_id', $frequency->student_id)
                    ->where('sitatl', 'Ativo')
                    ->exists();

                if(!$ativa){
                    continue;
                }

                $link = PublicLink::frequencyShow($frequency->schoolclass, $frequency->student->id);

                foreach($frequency->schoolclass->instructors as $docente){
                    if(empty($docente->codema)){
                        continue;
                    }

                    $queued = $enqueue(
                        new NotifyInstructorAboutAttendanceRecord($frequency, $link, $mailtemplate, $docente),
                        $docente->codema,
                        NotifyInstructorAboutAttendanceRecord::class,
                        'frequency:'.$frequency->getKey().':instructor:'.$docente->codpes.':template:'.$mailtemplate->getKey()
                    );

                    if (! $queued) {
                        return false;
                    }
                }
            }

            return true;
        });

        $this->flashDispatchResult($stats);
        return back();
    }

    public function triggerSelfEvaluations(TriggerSelfEvaluationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyStudentAboutSelfEvaluation")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os monitores sobre a auto avaliação.');
            return back();
        }

        if (! $this->withinBatchCap($validated["selections_id"])) {
            return back();
        }

        $outbox = app(MailOutboxService::class);
        $ids = array_values(array_unique($validated["selections_id"]));
        $stats = $this->newDispatchStats();
        $cap = $this->batchCap();

        $enqueue = function ($mailable, string $recipient, string $mailClass, string $scope) use ($outbox, &$stats, $cap): bool {
            if ($stats['created'] >= $cap) {
                $stats['capped'] = true;
                return false;
            }

            $row = $outbox->queue($mailable, $recipient, null, $this->idempotencyKey($mailClass, $recipient, $scope));
            $row->wasRecentlyCreated ? $stats['created']++ : $stats['reused']++;

            return true;
        };

        Selection::whereIn('id', $ids)->chunkById($this->batchChunkSize(), function ($selections) use ($enqueue, $mailtemplate) {
            foreach($selections as $selection){
                if(empty($selection->student->codema)){
                    continue;
                }

                $queued = $enqueue(
                    new NotifyStudentAboutSelfEvaluation(
                        $selection,
                        PublicLink::selfEvaluationCreate($selection),
                        $mailtemplate
                    ),
                    $selection->student->codema,
                    NotifyStudentAboutSelfEvaluation::class,
                    'selection:'.$selection->getKey().':template:'.$mailtemplate->getKey()
                );

                if (! $queued) {
                    return false;
                }
            }

            return true;
        });

        $this->flashDispatchResult($stats);
        return back();
    }

    public function triggerInstructorEvaluations(TriggerInstructorEvaluationsRequest $request)
    {
        if(!Gate::allows('Disparar emails')){
            abort(403);
        }

        $validated = $request->validated();

        $mailtemplate = MailTemplate::where("mail_class", "NotifyInstructorAboutEvaluation")->where("active", true)->where("sending_frequency", "Manual")->first();

        if(!$mailtemplate){
            Session::flash('alert-warning', 'Não foi encontrado nenhum modelo de e-mail ativo com frequência manual para notificar os docentes sobre a avaliação.');
            return back();
        }

        if (! $this->withinBatchCap($validated["selections_id"])) {
            return back();
        }

        $outbox = app(MailOutboxService::class);
        $ids = array_values(array_unique($validated["selections_id"]));
        $stats = $this->newDispatchStats();
        $cap = $this->batchCap();

        $enqueue = function ($mailable, string $recipient, string $mailClass, string $scope) use ($outbox, &$stats, $cap): bool {
            if ($stats['created'] >= $cap) {
                $stats['capped'] = true;
                return false;
            }

            $row = $outbox->queue($mailable, $recipient, null, $this->idempotencyKey($mailClass, $recipient, $scope));
            $row->wasRecentlyCreated ? $stats['created']++ : $stats['reused']++;

            return true;
        };

        Selection::whereIn('id', $ids)->chunkById($this->batchChunkSize(), function ($selections) use ($enqueue, $mailtemplate) {
            foreach($selections as $selection){
                if($selection->sitatl !== 'Ativo'){
                    continue;
                }

                $link = PublicLink::instructorEvaluationCreate($selection);

                foreach($selection->schoolclass->instructors as $docente){
                    if(empty($docente->codema)){
                        continue;
                    }

                    $queued = $enqueue(
                        new NotifyInstructorAboutEvaluation($selection, $link, $mailtemplate, $docente),
                        $docente->codema,
                        NotifyInstructorAboutEvaluation::class,
                        'selection:'.$selection->getKey().':instructor:'.$docente->codpes.':template:'.$mailtemplate->getKey()
                    );

                    if (! $queued) {
                        return false;
                    }
                }
            }

            return true;
        });

        $this->flashDispatchResult($stats);
        return back();
    }

    private function batchChunkSize(): int
    {
        return max(1, (int) config('queue.batch.chunk_size', 100));
    }

    private function batchCap(): int
    {
        return max(1, (int) config('queue.batch.max_per_dispatch', 500));
    }

    /**
     * @return array{created: int, reused: int, capped: bool}
     */
    private function newDispatchStats(): array
    {
        return ['created' => 0, 'reused' => 0, 'capped' => false];
    }

    /**
     * Guarda de entrada: recusa o disparo quando a quantidade de registros
     * enviados pelo usuário já excede o teto. O teto de destinatários
     * enfileirados é aplicado separadamente em cada `$enqueue`, então uma
     * única turma com vários docentes/alunos também respeita o limite
     * (DTC-006 / FIS-003).
     */
    private function withinBatchCap(array $ids): bool
    {
        $cap = $this->batchCap();

        if (count(array_unique($ids)) > $cap) {
            Session::flash('alert-warning', 'Selecione no máximo '.$cap.' registros por disparo.');
            return false;
        }

        return true;
    }

    /**
     * @param array{created: int, reused: int, capped: bool} $stats
     */
    private function flashDispatchResult(array $stats): void
    {
        if ($stats['created'] > 0) {
            $message = $stats['created'].' e-mail(s) adicionado(s) à fila de envio.';

            if ($stats['reused'] > 0) {
                $message .= ' '.$stats['reused'].' já estavam na fila e foram reaproveitados.';
            }

            if ($stats['capped']) {
                $message .= ' O teto de destinatários deste disparo foi atingido; reexecute para continuar os restantes.';
            }

            Session::flash('alert-info', $message);
            return;
        }

        Session::flash('alert-warning', 'Nenhum envio novo: todos os destinatários deste disparo já estavam na fila.');
    }

    private function idempotencyKey(string $mailClass, string $recipient, string $scope): string
    {
        // A janela diária preserva a idempotência da reexecução imediata do
        // mesmo lote (CTN-038), mas libera um novo disparo manual legítimo em
        // outro dia. Sem janela, a retenção de 365 dias da outbox bloquearia
        // reenvios legítimos com flash de sucesso enganoso (FIS-001).
        $window = now()->format('Y-m-d');

        return 'trigger:'.hash('sha256', implode('|', [$mailClass, $recipient, $scope, $window]));
    }

    /**
     * Busca server-side comum às listas de seleções (aluno, disciplina/turma
     * e docente solicitante), preservando o escopo já aplicado pela query.
     */
    private function applySelectionSearch($query, ?string $search)
    {
        if (! $search) {
            return $query;
        }

        $query->where(function($query) use ($search){
            $query->whereHas('student', function($student) use ($search){
                $student->where('nompes', 'like', '%'.$search.'%')
                    ->orWhere('nome_social', 'like', '%'.$search.'%')
                    ->orWhere('codpes', 'like', $search.'%')
                    ->orWhere('codema', 'like', '%'.$search.'%');
            })->orWhereHas('schoolclass', function($schoolclass) use ($search){
                $schoolclass->where('coddis', 'like', '%'.$search.'%')
                    ->orWhere('codtur', 'like', '%'.$search.'%')
                    ->orWhere('nomdis', 'like', '%'.$search.'%');
            })->orWhereHas('requisition.instructor', function($instructor) use ($search){
                $instructor->where('nompes', 'like', '%'.$search.'%')
                    ->orWhere('codpes', 'like', $search.'%');
            });
        });

        return $query;
    }
}
