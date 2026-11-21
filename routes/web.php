<?php

use App\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;

Route::get('/', [AttendanceController::class, 'index'])->name('attendance.index');

Route::prefix('api/attendance')->name('attendance.')->group(function (): void {
    Route::get('/state', [AttendanceController::class, 'state'])->name('state');
    Route::get('/server-time', [AttendanceController::class, 'serverTime'])->name('server-time');
    Route::post('/office/sync', [AttendanceController::class, 'syncOffice'])->name('office.sync');
    Route::post('/check-in', [AttendanceController::class, 'checkIn'])->name('check-in');
    Route::get('/{attendance}/encrypted-blob', [AttendanceController::class, 'encryptedBlob'])->name('encrypted-blob');
    Route::post('/purge-now', [AttendanceController::class, 'purgeNow'])->name('purge-now');
    Route::post('/reset', [AttendanceController::class, 'reset'])->name('reset');
});
