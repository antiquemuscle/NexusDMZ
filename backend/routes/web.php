<?php

use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\CompanyCodeController;
use App\Http\Controllers\Admin\ConsoleController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DispatchController;
use App\Http\Controllers\Admin\EnrollmentController;
use App\Http\Controllers\Admin\FieldClientController;
use App\Http\Controllers\Admin\HubController;
use App\Http\Controllers\Admin\InstructorController;
use App\Http\Controllers\Admin\LevelController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\OrderReviewController;
use App\Http\Controllers\Admin\OversightController;
use App\Http\Controllers\Admin\PasswordController;
use App\Http\Controllers\Admin\PeopleController;
use App\Http\Controllers\Admin\PracticalController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SatelliteController;
use App\Http\Controllers\Admin\SchoolController;
use App\Http\Controllers\Instructor\PortalController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

/*
 * The instructor DMZ's pages for field instructors (intent/36, stage 1).
 * Only on the instructor DMZ (DMZ_KIND=instructor).
 */
Route::prefix('instructor')->middleware('dmz.kind:instructor')->group(function () {
    Route::get('/login', [PortalController::class, 'showLogin'])->name('instructor.login');
    Route::post('/login', [PortalController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/logout', [PortalController::class, 'logout']);
    Route::get('/setup/{token}', [PortalController::class, 'showSetup']);
    Route::post('/setup/{token}', [PortalController::class, 'setPassword'])->middleware('throttle:10,1');
    Route::get('/setup/{token}/authenticator', [PortalController::class, 'showAuthenticator']);
    Route::post('/setup/{token}/authenticator', [PortalController::class, 'confirmAuthenticator'])->middleware('throttle:10,1');
    Route::middleware('auth:instructor')->group(function () {
        Route::get('/', [App\Http\Controllers\Instructor\DashboardController::class, 'home'])->name('instructor.home');
        Route::post('/offers/{offerId}/claim', [App\Http\Controllers\Instructor\DashboardController::class, 'claimOffer']);
        Route::get('/classes/{uid}', [App\Http\Controllers\Instructor\DashboardController::class, 'showClass']);
        Route::post('/classes/{uid}/release', [App\Http\Controllers\Instructor\DashboardController::class, 'releaseClass']);
        Route::get('/classes/{uid}/audit-pack', [App\Http\Controllers\Instructor\DashboardController::class, 'auditPack']);
        Route::post('/claims/{uid}/release', [App\Http\Controllers\Instructor\DashboardController::class, 'releaseClaim']);
    });
});

// The DMZ admin pages (intent/32 part 4, first slice): server-rendered.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    // A one-use "set your password" link from dmz:admin:invite (7 days).
    Route::get('/set-password/{token}', [PasswordController::class, 'showSet'])->name('password.set');
    Route::post('/set-password/{token}', [PasswordController::class, 'set'])->middleware('throttle:10,1');

    // auth.session: a password change ends the admin's other sign-ins.
    // admin.level: each page needs a task of the admin's level; a read-only level changes nothing (user, 2026-12-10).
    Route::middleware(['auth', 'auth.session', 'admin.level'])->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/reports', [ReportController::class, 'index'])->name('reports');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('/exports', [ReportController::class, 'exports'])->name('exports');
        Route::get('/oversight', [OversightController::class, 'index'])->name('oversight');
        Route::get('/schools', [SchoolController::class, 'index'])->name('schools');
        Route::post('/schools', [SchoolController::class, 'store']);
        Route::get('/schools/{school}', [SchoolController::class, 'show'])->name('schools.show');
        Route::post('/schools/{school}/keys', [SchoolController::class, 'issueKey']);
        Route::post('/schools/{school}/keys/{key}/revoke', [SchoolController::class, 'revokeKey']);
        Route::post('/schools/{school}/status', [SchoolController::class, 'status']);
        Route::get('/consoles', [ConsoleController::class, 'index'])->name('consoles');
        Route::post('/consoles', [ConsoleController::class, 'store']);
        Route::get('/consoles/{console}', [ConsoleController::class, 'show'])->name('consoles.show');
        Route::post('/consoles/{console}', [ConsoleController::class, 'update']);
        Route::post('/consoles/{console}/keys', [ConsoleController::class, 'issueKey']);
        Route::post('/consoles/{console}/keys/{key}/revoke', [ConsoleController::class, 'revokeKey']);
        Route::post('/consoles/{console}/scopes', [ConsoleController::class, 'addScope']);
        Route::post('/consoles/{console}/scopes/{scope}/remove', [ConsoleController::class, 'removeScope']);
        Route::get('/satellites', [SatelliteController::class, 'index'])->name('satellites');
        Route::get('/enrollments', [EnrollmentController::class, 'index'])->name('enrollments');
        Route::get('/reviews', [EnrollmentController::class, 'reviews'])->name('reviews');
        // 2026-12-19: order lines held at this DMZ, worked here until Command Center has its own screen.
        Route::get('/order-reviews', [OrderReviewController::class, 'index'])->name('order-reviews');
        Route::get('/order-reviews/{uid}', [OrderReviewController::class, 'show'])->where('uid', 'rvw_[0-9a-z]{26}')->name('order-reviews.show');
        Route::post('/order-reviews/{uid}/resubmit', [OrderReviewController::class, 'resubmit'])->where('uid', 'rvw_[0-9a-z]{26}')->name('order-reviews.resubmit');
        Route::post('/order-reviews/{uid}/reject', [OrderReviewController::class, 'reject'])->where('uid', 'rvw_[0-9a-z]{26}')->name('order-reviews.reject');
        Route::get('/invitations', [EnrollmentController::class, 'invitations'])->name('invitations');
        // Round 8: company codes, the first 3 letters of an EAN (intent/32 decisions 116-120).
        Route::get('/companies', [CompanyCodeController::class, 'index'])->name('companies');
        Route::post('/companies', [CompanyCodeController::class, 'store']);
        Route::post('/companies/{code}/remove', [CompanyCodeController::class, 'remove'])->where('code', '[A-Za-z]{3}');
        // Round 10: range hubs by company code (intent/32 decisions 126-140).
        Route::get('/hubs', [HubController::class, 'index'])->name('hubs');
        Route::post('/hubs', [HubController::class, 'store']);
        Route::post('/hubs/{uid}', [HubController::class, 'update'])->where('uid', 'hub_[0-9a-z]{26}');
        Route::post('/hubs/{uid}/remove', [HubController::class, 'remove'])->where('uid', 'hub_[0-9a-z]{26}');
        Route::get('/alerts', [AlertController::class, 'index'])->name('alerts');
        Route::get('/alerts/{uid}', [AlertController::class, 'show'])->name('alerts.show');
        Route::post('/alerts/{uid}', [AlertController::class, 'answer']);
        Route::get('/people', [PeopleController::class, 'index'])->name('people');
        Route::get('/people/{dmzId}', [PeopleController::class, 'show'])->name('people.show');
        Route::post('/people/{dmzId}/purge', [PeopleController::class, 'purge']);
        Route::get('/audit', [AuditController::class, 'index'])->name('audit');
        Route::get('/levels', [LevelController::class, 'index'])->name('levels');
        Route::post('/levels', [LevelController::class, 'save']);
        Route::post('/levels/add', [LevelController::class, 'store']);
        // Instructor DMZ only (AdminLevel turns these away elsewhere).
        Route::get('/instructors', [InstructorController::class, 'index'])->name('instructors');
        Route::post('/instructors', [InstructorController::class, 'store']);
        Route::post('/instructors/{instructor}', [InstructorController::class, 'update'])->name('instructors.update');
        Route::get('/practicals', [PracticalController::class, 'index'])->name('practicals');
        Route::get('/dispatch', [DispatchController::class, 'index'])->name('dispatch');
        Route::post('/dispatch/group', [DispatchController::class, 'group'])->name('dispatch.group');
        Route::post('/dispatch/offers/{offer}/cancel', [DispatchController::class, 'cancel'])->name('dispatch.cancel');
        Route::get('/locations', [DispatchController::class, 'locations'])->name('locations');
        Route::post('/locations', [DispatchController::class, 'addLocation']);
        Route::post('/locations/{location}', [DispatchController::class, 'updateLocation'])->name('locations.update');
        Route::post('/instructors/{instructor}/locations', [DispatchController::class, 'assign'])->name('instructors.locations');
        Route::get('/practicals/{practical}', [PracticalController::class, 'show'])->name('practicals.show');
        Route::get('/clients', [FieldClientController::class, 'index'])->name('clients');
        Route::post('/clients', [FieldClientController::class, 'store']);
        Route::post('/clients/{key}/revoke', [FieldClientController::class, 'revoke'])->name('clients.revoke');
        Route::get('/password', [PasswordController::class, 'showChange'])->name('password');
        Route::post('/password', [PasswordController::class, 'change'])->middleware('throttle:10,1')->name('password.change');
    });
});
