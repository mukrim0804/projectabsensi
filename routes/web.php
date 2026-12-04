<?php

use App\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;

Route::get('/', [AttendanceController::class, 'index'])->name('attendance.index');
Route::get('/lang/{locale}', [AttendanceController::class, 'switchLocale'])
    ->whereIn('locale', ['id', 'en'])
    ->name('attendance.locale');

Route::prefix('api/attendance')->name('attendance.')->group(function (): void {
    Route::get('/state', [AttendanceController::class, 'state'])->name('state');
    Route::get('/server-time', [AttendanceController::class, 'serverTime'])->name('server-time');
    Route::post('/office/sync', [AttendanceController::class, 'syncOffice'])
        ->middleware('throttle:attendance-write')
        ->name('office.sync');
    Route::post('/check-in', [AttendanceController::class, 'checkIn'])
        ->middleware('throttle:attendance-write')
        ->name('check-in');
    Route::get('/{attendance}/encrypted-blob', [AttendanceController::class, 'encryptedBlob'])
        ->name('encrypted-blob');
    Route::post('/purge-now', [AttendanceController::class, 'purgeNow'])
        ->middleware('throttle:attendance-reset')
        ->name('purge-now');
    Route::post('/reset', [AttendanceController::class, 'reset'])
        ->middleware('throttle:attendance-reset')
        ->name('reset');
});
