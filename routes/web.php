<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\UserController;
use App\Http\Controllers\SchoolTermController;
use App\Http\Controllers\SchoolClassController;
use App\Http\Controllers\InstructorController;
use App\Http\Controllers\RequisitionController;
use App\Http\Controllers\MainController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\EnrollmentController;
use App\Http\Controllers\SchoolRecordController;
use App\Http\Controllers\SelectionController;
use App\Http\Controllers\MonitorController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\FrequencyController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TutorController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\MailTemplateController;
use App\Http\Controllers\MailOutboxController;
use App\Http\Controllers\SelfEvaluationController;
use App\Http\Controllers\InstructorEvaluationController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PersonalDataController;
use App\Http\Controllers\AuditLogController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Rotas públicas: home, edital, relatório externo por token e links
| assinados de frequência/autoavaliação/avaliação. Todas as demais rotas
| exigem autenticação; as permissões de papel continuam nos controllers.
|
*/

// Público
Route::get('/', [MainController::class, 'index'])->name('home');
Route::view('/privacidade', 'privacy')->name('privacy');

// Readiness (banco e fila). `/up` continua sendo apenas liveness do framework.
Route::get('/ready', HealthController::class)->name('health.ready');
Route::post('/csp-report', CspReportController::class)->name('csp.report')->middleware('throttle:30,1');
Route::get('/schoolterms/{schoolterm}/edital', [SchoolTermController::class, 'publicNotice'])->name('schoolterms.publicNotice');
// Relatório externo versionado (DOS-020/DTC-009). A rota sem versão continua
// aceita durante a janela de depreciação e responde com `Sunset`.
Route::get('/v1/reports/external', [ReportController::class, 'external'])->name('reports.external.v1')->middleware('throttle:20,1');
Route::get('/reports/external', [ReportController::class, 'external'])->name('reports.external')->middleware('throttle:20,1');
Route::get('/frequencies/{schoolclass}/{tutor}', [FrequencyController::class, 'show'])->name('frequencies.show')->middleware('throttle:public-frequency');
Route::get('frequencies/{frequency}', [FrequencyController::class, 'confirm'])->name('frequencies.confirm')->middleware('throttle:public-frequency');
Route::patch('frequencies/{frequency}', [FrequencyController::class, 'update'])->name('frequencies.update')->middleware('throttle:public-frequency');

Route::get('/selfevaluations/create', [SelfEvaluationController::class, 'create'])->name('selfevaluations.create')->middleware('throttle:public-evaluation');
Route::post('/selfevaluations', [SelfEvaluationController::class, 'store'])->name('selfevaluations.store')->middleware('throttle:public-evaluation');
Route::get('/instructorevaluations/create', [InstructorEvaluationController::class, 'create'])->name('instructorevaluations.create')->middleware('throttle:public-evaluation');
Route::post('/instructorevaluations', [InstructorEvaluationController::class, 'store'])->name('instructorevaluations.store')->middleware('throttle:public-evaluation');

// Autenticado
Route::middleware(['auth', 'throttle:authenticated'])->group(function () {
    Route::get('/meus-dados', [PersonalDataController::class, 'show'])->name('personal-data.show');
    Route::post('/meus-dados/exportacao', [PersonalDataController::class, 'export'])->name('personal-data.export');

    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit.index');

    Route::get('/users/loginas', [UserController::class, 'loginas'])->name('users.loginas');
    Route::get('/users/search', [UserController::class, 'search'])->name('users.search');
    Route::resource('users', UserController::class)->only(['index', 'edit', 'update']);

    Route::resource('schoolterms', SchoolTermController::class)->except(['show']);

    Route::get('/schoolclasses/{schoolclass}/enrollments', [SchoolClassController::class, 'enrollments'])->name('schoolclasses.enrollments');
    Route::get('/schoolclasses/search', [SchoolClassController::class, 'search'])->name('schoolclasses.search');
    Route::patch('/schoolclasses/import', [SchoolClassController::class, 'import'])->name('schoolclasses.import');
    Route::get('/schoolclasses/{schoolclass}/electedTutors', [SchoolClassController::class, 'electedTutors'])->name('schoolclasses.electedTutors');
    Route::resource('schoolclasses', SchoolClassController::class);

    Route::get('/instructors/evaluations', [InstructorEvaluationController::class, 'instructorIndex'])->name('instructorevaluations.instructorIndex');
    Route::get('/instructors/{instructor}/requisitions', [InstructorController::class, 'requisitions'])->name('instructors.requisitions');
    Route::get('/instructors/search', [InstructorController::class, 'search'])->name('instructors.search');
    Route::resource('instructors', InstructorController::class)->only(['index', 'destroy']);

    Route::patch('/requisitions/{requisition}/transfer', [RequisitionController::class, 'transfer'])->name('requisitions.transfer');
    Route::resource('requisitions', RequisitionController::class);

    Route::get('/students/selfevaluations', [SelfEvaluationController::class, 'studentIndex'])->name('selfevaluations.studentIndex');
    Route::resource('students', StudentController::class)->only(['index', 'destroy'])->middleware('throttle:30,1');

    Route::get('/enrollments/showAll', [EnrollmentController::class, 'showAll'])->name('enrollments.showAll');
    Route::resource('enrollments', EnrollmentController::class);

    Route::post('/schoolrecords/download', [SchoolRecordController::class, 'download'])->name('schoolrecords.download');
    Route::resource('schoolRecords', SchoolRecordController::class)->only(['create', 'store', 'update']);

    Route::post('/selections/selectunenrolled', [SelectionController::class, 'selectUnenrolled'])->name('selections.selectunenrolled');
    Route::get('/selections/{selection}/confirm', [SelectionController::class, 'confirmShow'])->name('selections.confirm');
    Route::post('/selections/{selection}/confirm', [SelectionController::class, 'confirmStore'])->name('selections.confirmStore');
    Route::post('/selections/{selection}/decline', [SelectionController::class, 'decline'])->name('selections.decline');
    Route::get('/selections/{schoolclass}/enrollments', [SelectionController::class, 'enrollments'])->name('selections.enrollments');
    Route::resource('selections', SelectionController::class)->except(['update']);

    Route::get('/monitor/getimportschoolclassesjob', [MonitorController::class, 'getImportSchoolClassesJob']);

    Route::get('/emails', [EmailController::class, 'index'])->name('emails.index');
    Route::get('/emails/selections', [EmailController::class, 'indexSelections'])->name('emails.indexSelections');
    Route::get('/emails/selectionConfirmations', [EmailController::class, 'indexSelectionConfirmations'])->name('emails.indexSelectionConfirmations');
    Route::get('/emails/attendanceRecords', [EmailController::class, 'indexAttendanceRecords'])->name('emails.indexAttendanceRecords');
    Route::get('/emails/selfEvaluations', [EmailController::class, 'indexSelfEvaluations'])->name('emails.indexSelfEvaluations');
    Route::get('/emails/instructorEvaluations', [EmailController::class, 'indexInstructorEvaluations'])->name('emails.indexInstructorEvaluations');
    Route::post('/emails/triggerSelections', [EmailController::class, 'triggerSelections'])->name('emails.triggerSelections');
    Route::post('/emails/triggerSelectionConfirmations', [EmailController::class, 'triggerSelectionConfirmations'])->name('emails.triggerSelectionConfirmations');
    Route::post('/emails/triggerAttendanceRecords', [EmailController::class, 'triggerAttendanceRecords'])->name('emails.triggerAttendanceRecords');
    Route::post('/emails/triggerSelfEvaluations', [EmailController::class, 'triggerSelfEvaluations'])->name('emails.triggerSelfEvaluations');
    Route::post('/emails/triggerInstructorEvaluations', [EmailController::class, 'triggerInstructorEvaluations'])->name('emails.triggerInstructorEvaluations');

    Route::get('frequencies', [FrequencyController::class, 'index'])->name('frequencies.index');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('/reports/make', [ReportController::class, 'make'])->name('reports.make');
    Route::get('/reports/generation/{generation}', [ReportController::class, 'generation'])->name('reports.generation');
    Route::get('/reports/download/{generation}', [ReportController::class, 'download'])->name('reports.download');

    Route::patch('/tutors/turnintovolunteer/{selection}', [TutorController::class, 'turnIntoVolunteer'])->name('tutors.turnintovolunteer');
    Route::patch('/tutors/turnintononvolunteer/{selection}', [TutorController::class, 'turnIntoNonVolunteer'])->name('tutors.turnintononvolunteer');
    Route::patch('/tutors/revoke/{selection}', [TutorController::class, 'revoke'])->name('tutors.revoke');
    Route::get('/tutors', [TutorController::class, 'index'])->name('tutors.index');

    Route::get('/certificates', [CertificateController::class, 'index'])->name('certificates.index');
    Route::post('/certificates/{selection}/request', [CertificateController::class, 'request'])->name('certificates.request');
    Route::post('/certificates/{selection}/generate', [CertificateController::class, 'generate'])->name('certificates.generate');
    Route::get('/certificates/generation/{generation}', [CertificateController::class, 'generation'])->name('certificates.generation');
    Route::get('/certificates/download/{generation}', [CertificateController::class, 'download'])->name('certificates.download');

    Route::get('/mailoutbox', [MailOutboxController::class, 'index'])->name('mailoutbox.index');
    Route::post('/mailoutbox/retry-failed', [MailOutboxController::class, 'retryFailed'])->name('mailoutbox.retryFailed');
    Route::patch('/mailoutbox/{mailoutbox}/retry', [MailOutboxController::class, 'retry'])->name('mailoutbox.retry');
    Route::post('/mailtemplates/test', [MailTemplateController::class, 'test'])->name('mailtemplates.test')->middleware('throttle:10,1');
    Route::patch('/mailtemplates/activate/{mailtemplate}', [MailTemplateController::class, 'activate'])->name('mailtemplates.activate');
    Route::patch('/mailtemplates/deactivate/{mailtemplate}', [MailTemplateController::class, 'deactivate'])->name('mailtemplates.deactivate');
    Route::resource('mailtemplates', MailTemplateController::class);

    Route::resource('selfevaluations', SelfEvaluationController::class)->except(['create', 'store', 'destroy']);
    Route::resource('instructorevaluations', InstructorEvaluationController::class)->except(['create', 'store', 'destroy']);
});
