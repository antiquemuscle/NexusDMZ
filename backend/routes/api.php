<?php

use App\Http\Controllers\Intake\BankController;
use App\Http\Controllers\Intake\CompanyController;
use App\Http\Controllers\Intake\EventController;
use App\Http\Controllers\Intake\StudentController;
use App\Http\Controllers\Intake\SunController;
use App\Http\Controllers\Console\AccessController;
use App\Http\Controllers\Console\FeedController;
use App\Http\Controllers\Console\ReadController;
use App\Http\Middleware\VerifyConsoleSignature;
use App\Http\Middleware\VerifySchoolSignature;
use App\Http\Middleware\VerifySunSignature;
use Illuminate\Support\Facades\Route;

/*
 * Intake: NexusLMS schools only, every request signed (docs/api/intake.md).
 * Consoles use the read API below (docs/api/console.md).
 */
Route::middleware(VerifySchoolSignature::class)->group(function () {
    Route::get('/ping', fn () => response()->json(['ok' => true, 'school' => request()->attributes->get('dmz_school')->uid]));
    Route::post('/students/register', [StudentController::class, 'register']);
    Route::post('/events', [EventController::class, 'store']);
    Route::put('/bank/questions', [BankController::class, 'upsert']);
    Route::get('/companies', [CompanyController::class, 'index']);
});

/*
 * The console read API: management consoles (LEXaiNOVA first) request what
 * they need; the DMZ never calls out (intent/32 decision 28). Every request
 * signed with a console key (docs/api/console.md).
 */
Route::prefix('console')->middleware([VerifyConsoleSignature::class, 'throttle:console'])->group(function () {
    Route::get('/ping', [ReadController::class, 'ping']);
    Route::get('/feed', [FeedController::class, 'index']);
    Route::get('/schools', [ReadController::class, 'schools']);
    Route::get('/companies', [ReadController::class, 'companies']);
    Route::get('/groups', [ReadController::class, 'groups']);
    Route::get('/students', [ReadController::class, 'students']);
    Route::get('/students/{dmzId}', [ReadController::class, 'student']);
    Route::get('/enrollments', [ReadController::class, 'enrollments']);
    Route::get('/answers', [ReadController::class, 'answers']);
    Route::get('/questions', [ReadController::class, 'questions']);
    Route::get('/access', [AccessController::class, 'index']);
    Route::put('/access/{user}', [AccessController::class, 'update']);
    Route::delete('/access/{user}', [AccessController::class, 'destroy']);
});

/*
 * A satellite DMZ receiving from its Sun (intent/32 decisions 39-51): the
 * Sun pushes, signed with the key this satellite issued (dmz:sun:key:issue).
 */
Route::prefix('sun')->middleware(VerifySunSignature::class)->group(function () {
    Route::get('/ping', fn () => response()->json(['ok' => true, 'role' => 'satellite']));
    Route::post('/batch', [SunController::class, 'batch']);
});
