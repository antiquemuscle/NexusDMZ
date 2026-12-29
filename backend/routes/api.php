<?php

use App\Http\Controllers\Console\AccessController;
use App\Http\Controllers\Console\CertificateController as ConsoleCertificateController;
use App\Http\Controllers\Console\CompanyCodeController;
use App\Http\Controllers\Console\CompanyLinkController;
use App\Http\Controllers\Console\FeedController;
use App\Http\Controllers\Console\HubController;
use App\Http\Controllers\Console\InvitationController;
use App\Http\Controllers\Console\PracticalController as ConsolePracticalController;
use App\Http\Controllers\Console\ReadController;
use App\Http\Controllers\Console\ReportController;
use App\Http\Controllers\Console\ReviewController;
use App\Http\Controllers\Console\SeatController;
use App\Http\Controllers\Console\StudentController as ConsoleStudentController;
use App\Http\Controllers\Enroll\EnrollController;
use App\Http\Controllers\Field\DeskController;
use App\Http\Controllers\Field\SessionController;
use App\Http\Controllers\Intake\BankController;
use App\Http\Controllers\Intake\CertificateFileController;
use App\Http\Controllers\Intake\CompanyController;
use App\Http\Controllers\Intake\EventController;
use App\Http\Controllers\Intake\InboxController;
use App\Http\Controllers\Intake\PracticalController;
use App\Http\Controllers\Intake\StudentController;
use App\Http\Controllers\Intake\SunController;
use App\Http\Controllers\Provision\InstructorController as ProvisionInstructorController;
use App\Http\Middleware\VerifyConsoleSignature;
use App\Http\Middleware\VerifyFieldClient;
use App\Http\Middleware\VerifyFieldSession;
use App\Http\Middleware\VerifyPlatformKey;
use App\Http\Middleware\VerifyProvisioningKey;
use App\Http\Middleware\VerifySchoolSignature;
use App\Http\Middleware\VerifySunSignature;
use Illuminate\Support\Facades\Route;

/*
 * Intake: NexusLMS schools only, every request signed (docs/api/intake.md).
 * Consoles use the read API below (docs/api/console.md).
 */
Route::middleware(['dmz.kind:cluster', VerifySchoolSignature::class])->group(function () {
    Route::get('/ping', fn () => response()->json(['ok' => true, 'school' => request()->attributes->get('dmz_school')->uid]));
    Route::post('/students/register', [StudentController::class, 'register']);
    Route::post('/events', [EventController::class, 'store']);
    Route::put('/bank/questions', [BankController::class, 'upsert']);
    Route::get('/companies', [CompanyController::class, 'index']);
    // Round 3 (Sun): catalog, enrollment inbox and results, profile values.
    Route::put('/catalog', [InboxController::class, 'catalog']);
    Route::get('/inbox', [InboxController::class, 'index']);
    Route::post('/inbox/results', [InboxController::class, 'results']);
    Route::put('/students/profile', [InboxController::class, 'profile']);
    // Instructor DMZ stage 2 (intent/36): practical enrollments and preferences, kept for the instructor DMZ only.
    Route::put('/practical/enrollments', [PracticalController::class, 'enrollments']);
    Route::put('/practical/preferences', [PracticalController::class, 'preferences']);
    // NexusLMS intent/37 R6 (2026-12-15): a certificate's redacted copy, after its notice.
    Route::put('/certificates/{lmsCertificateId}/file', [CertificateFileController::class, 'store'])->whereNumber('lmsCertificateId');
    // Stage 6: results and class notices from the instructor DMZ, collected by NexusLMS; its answers go back down.
    Route::get('/practical/inbox', [PracticalController::class, 'inbox']);
    // Round 10: range hub lists by company code, and RETAIL.
    Route::get('/practical/hubs', [PracticalController::class, 'hubs']);
    Route::post('/practical/inbox/answers', [PracticalController::class, 'answers']);
    Route::get('/practical/files/{fileId}', [PracticalController::class, 'file']);
});

/*
 * The enrollment API on a satellite (round 3 stage 2): platforms sign in
 * with a Bearer platform key (docs/api/enrollments.md, format 1).
 */
Route::prefix('enroll')->middleware(['dmz.kind:cluster', VerifyPlatformKey::class, 'throttle:enroll'])->group(function () {
    Route::get('/ping', [EnrollController::class, 'ping']);
    Route::get('/catalog', [EnrollController::class, 'catalog']);
    Route::post('/orders', [EnrollController::class, 'store']);
    Route::get('/orders/{idempotencyKey}', [EnrollController::class, 'show'])->where('idempotencyKey', '[^/]{1,120}');
    // Round 5: the onboarding site checks an invitation before showing it.
    Route::post('/invitations/verify', [EnrollController::class, 'verify']);
});

/*
 * The console read API: management consoles (LEXaiNOVA first) request what
 * they need; the DMZ never calls out (intent/32 decision 28). Every request
 * signed with a console key (docs/api/console.md).
 */
Route::prefix('console')->middleware(['dmz.kind:cluster', VerifyConsoleSignature::class, 'throttle:console'])->group(function () {
    Route::get('/ping', [ReadController::class, 'ping']);
    Route::get('/feed', [FeedController::class, 'index']);
    Route::get('/schools', [ReadController::class, 'schools']);
    Route::get('/companies', [ReadController::class, 'companies']);
    Route::get('/groups', [ReadController::class, 'groups']);
    Route::get('/students', [ReadController::class, 'students']);
    Route::get('/students/{dmzId}', [ReadController::class, 'student']);
    // Round 11 (NexusLMS intent/32 decisions 141-150): revoke enrollments, switch a student off or on.
    Route::post('/students/{dmzId}/revoke', [ConsoleStudentController::class, 'revoke']);
    Route::post('/students/{dmzId}/activate', [ConsoleStudentController::class, 'activate']);
    // 2026-12-18: change orders (CCO) add courses under the student's EAN.
    Route::post('/students/{dmzId}/enroll', [ConsoleStudentController::class, 'enroll']);
    // Duplicate resolution (2026-12-22): preview, resolve, roll back.
    Route::get('/students/{dmzId}/duplicates/{retireId}', [ConsoleStudentController::class, 'duplicatePreview']);
    Route::post('/students/{dmzId}/duplicates/{retireId}/resolve', [ConsoleStudentController::class, 'duplicateResolve']);
    Route::post('/duplicate-resolutions/{receipt}/rollback', [ConsoleStudentController::class, 'duplicateRollback'])->where('receipt', 'enr_[0-9a-z]{26}');
    // NexusLMS intent/50 (2026-12-23): a certificate the instructor issued in the Command Center.
    Route::post('/enrollments/{lmsEnrollmentId}/certificates', [ConsoleStudentController::class, 'certificate'])->whereNumber('lmsEnrollmentId');
    Route::get('/student-requests/{receipt}', [ConsoleStudentController::class, 'show'])->where('receipt', '(enr|cf)_[0-9a-z]{26}');
    // Certificate fields and profile corrections (Henry's request, user 2026-12-26).
    Route::post('/enrollments/{lmsEnrollmentId}/certificate-fields', [ConsoleStudentController::class, 'certificateFields'])->whereNumber('lmsEnrollmentId');
    Route::get('/certificate-fields/{receipt}', [ConsoleStudentController::class, 'certificateFieldsPickup'])->where('receipt', 'cf_[0-9a-z]{26}');
    Route::post('/students/{dmzId}/request-profile-correction', [ConsoleStudentController::class, 'profileCorrection']);
    // 2026-12-19: order review, lines held at this DMZ for Command Center to correct and resubmit, or reject.
    Route::get('/reviews', [ReviewController::class, 'index']);
    Route::get('/reviews/{uid}', [ReviewController::class, 'show'])->where('uid', 'rvw_[0-9a-z]{26}');
    Route::post('/reviews/{uid}/resubmit', [ReviewController::class, 'resubmit'])->where('uid', 'rvw_[0-9a-z]{26}');
    Route::post('/reviews/{uid}/reject', [ReviewController::class, 'reject'])->where('uid', 'rvw_[0-9a-z]{26}');
    Route::get('/enrollments', [ReadController::class, 'enrollments']);
    Route::get('/answers', [ReadController::class, 'answers']);
    Route::get('/questions', [ReadController::class, 'questions']);
    Route::get('/access', [AccessController::class, 'index']);
    Route::put('/access/{user}', [AccessController::class, 'update']);
    Route::delete('/access/{user}', [AccessController::class, 'destroy']);
    // Round 3 stage 7: the reporting channel.
    Route::get('/reports', [ReportController::class, 'index']);
    Route::get('/reports/{uid}', [ReportController::class, 'show']);
    Route::post('/reports/{uid}/notes', [ReportController::class, 'note']);
    Route::post('/reports/{uid}/resolve', [ReportController::class, 'resolve']);
    // Round 5: invitations (decisions 97-103).
    Route::get('/invitations', [InvitationController::class, 'index']);
    Route::post('/invitations', [InvitationController::class, 'store']);
    Route::get('/invitations/{uid}', [InvitationController::class, 'show'])->where('uid', '[A-Za-z0-9._-]{1,120}');
    Route::patch('/invitations/{uid}', [InvitationController::class, 'update'])->where('uid', '[A-Za-z0-9._-]{1,120}');
    Route::post('/invitations/{uid}/revoke', [InvitationController::class, 'revoke'])->where('uid', '[A-Za-z0-9._-]{1,120}');
    // Round 6: seats (decisions 81-91, 104-110) and company links (106).
    Route::get('/seats', [SeatController::class, 'index']);
    Route::post('/seats', [SeatController::class, 'store']);
    Route::get('/seats/{uid}', [SeatController::class, 'show'])->where('uid', 'seat_[0-9a-z]{26}');
    Route::post('/seats/{uid}/revoke', [SeatController::class, 'revoke'])->where('uid', 'seat_[0-9a-z]{26}');
    // Round 10: range hubs, kept per company code in its satellite (intent/32 decisions 126-140).
    Route::get('/hubs', [HubController::class, 'index']);
    Route::post('/hubs', [HubController::class, 'store']);
    Route::get('/hubs/{hubId}', [HubController::class, 'show'])->where('hubId', 'hub_[0-9a-z]{26}');
    Route::patch('/hubs/{hubId}', [HubController::class, 'update'])->where('hubId', 'hub_[0-9a-z]{26}');
    Route::post('/hubs/{hubId}/remove', [HubController::class, 'remove'])->where('hubId', 'hub_[0-9a-z]{26}');
    Route::get('/company-links', [CompanyLinkController::class, 'index']);
    Route::post('/company-links', [CompanyLinkController::class, 'store']);
    Route::post('/company-links/{uid}/remove', [CompanyLinkController::class, 'remove'])->where('uid', 'lnk_[0-9a-z]{26}');
    // Round 8: company codes, the first 3 letters of an EAN (intent/32 decisions 116-120), at the Sun.
    Route::get('/company-codes', [CompanyCodeController::class, 'index']);
    Route::post('/company-codes', [CompanyCodeController::class, 'store']);
    Route::post('/company-codes/{code}/remove', [CompanyCodeController::class, 'remove'])->where('code', '[A-Za-z]{3}');
    // 2026-12-13: practical results with their files (the TR-001 PDF) and timeline.
    Route::get('/practical-results', [ConsolePracticalController::class, 'index']);
    Route::get('/practical-results/{resultId}', [ConsolePracticalController::class, 'show'])->whereUuid('resultId');
    Route::get('/practical-results/{resultId}/files/{fileId}', [ConsolePracticalController::class, 'file'])->whereUuid('resultId')->where('fileId', '[A-Za-z0-9_]{1,40}');
    // NexusLMS intent/37 R7 (2026-12-15): a certificate's redacted copy.
    Route::get('/certificates/{schoolUid}/{lmsCertificateId}/file', [ConsoleCertificateController::class, 'file'])->where('schoolUid', '[0-9A-Za-z]{26}')->whereNumber('lmsCertificateId');
});

/*
 * A satellite DMZ receiving from its Sun (intent/32 decisions 39-51): the
 * Sun pushes, signed with the key this satellite issued (dmz:sun:key:issue).
 */
Route::prefix('sun')->middleware(VerifySunSignature::class)->group(function () {
    Route::get('/ping', fn () => response()->json(['ok' => true, 'role' => 'satellite']));
    Route::post('/batch', [SunController::class, 'batch']);
    Route::get('/files/{fileId}', [SunController::class, 'file'])->middleware('dmz.kind:instructor');
});

/*
 * The instructor DMZ's field API (docs/api/instructor.md, format 1): a
 * client key for the app, then the instructor's session. Stage 1: sign-in.
 */
Route::prefix('field')->middleware(['dmz.kind:instructor', VerifyFieldClient::class, 'throttle:field'])->group(function () {
    Route::post('/session', [SessionController::class, 'store'])->middleware('throttle:field-signin');
    Route::post('/session/delegated', [SessionController::class, 'delegated'])->middleware('throttle:field-signin');
    Route::middleware(VerifyFieldSession::class)->group(function () {
        Route::delete('/session', [SessionController::class, 'destroy']);
        Route::get('/me', [SessionController::class, 'me']);
        // Stage 3: lookup, claims, classes, results and files (API 4.2-4.7).
        Route::post('/enrollments/lookup', [DeskController::class, 'lookup']);
        Route::post('/claims', [DeskController::class, 'claim']);
        Route::get('/claims', [DeskController::class, 'claims']);
        Route::get('/claims/{claimId}/package', [DeskController::class, 'package']);
        Route::delete('/claims/{claimId}', [DeskController::class, 'release']);
        Route::post('/sessions', [DeskController::class, 'openSession']);
        Route::get('/sessions/{sessionId}/package', [DeskController::class, 'sessionPackage']);
        Route::delete('/sessions/{sessionId}', [DeskController::class, 'closeSession']);
        Route::post('/results', [DeskController::class, 'sendResults']);
        Route::get('/results/{resultId}', [DeskController::class, 'result']);
        Route::put('/files/{fileId}', [DeskController::class, 'upload']);
        // Stage 4: dispatch (API 4.8).
        Route::get('/offers', [DeskController::class, 'offers']);
        Route::post('/offers/{offerId}/claim', [DeskController::class, 'claimOffer']);
    });
});

/*
 * The provisioning API (docs/api/provisioning.md, user 2026-12-29): the
 * governance suite's Kiosk dashboard creates and updates instructor
 * accounts here, with its own key (dmz:provision:key).
 */
Route::prefix('provision')->middleware(['dmz.kind:instructor', VerifyProvisioningKey::class, 'throttle:provision'])->group(function () {
    Route::get('/instructors', [ProvisionInstructorController::class, 'index']);
    Route::put('/instructors/{ref}', [ProvisionInstructorController::class, 'upsert'])->where('ref', ProvisionInstructorController::refPattern());
});
