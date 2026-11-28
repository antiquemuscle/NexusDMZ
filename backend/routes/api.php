<?php

use App\Http\Controllers\Intake\BankController;
use App\Http\Controllers\Intake\CompanyController;
use App\Http\Controllers\Intake\EventController;
use App\Http\Controllers\Intake\StudentController;
use App\Http\Middleware\VerifySchoolSignature;
use Illuminate\Support\Facades\Route;

/*
 * Intake: NexusLMS schools only, every request signed (docs/api/intake.md).
 * The console read API comes in a later round.
 */
Route::middleware(VerifySchoolSignature::class)->group(function () {
    Route::get('/ping', fn () => response()->json(['ok' => true, 'school' => request()->attributes->get('dmz_school')->uid]));
    Route::post('/students/register', [StudentController::class, 'register']);
    Route::post('/events', [EventController::class, 'store']);
    Route::put('/bank/questions', [BankController::class, 'upsert']);
    Route::get('/companies', [CompanyController::class, 'index']);
});
