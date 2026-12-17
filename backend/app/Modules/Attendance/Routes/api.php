<?php

declare(strict_types=1);

use App\Modules\Attendance\Http\Controllers\AttendanceSessionController;
use App\Modules\Attendance\Http\Controllers\AttendanceSummaryController;
use App\Modules\Attendance\Http\Controllers\SpecialAttendanceController;
use App\Modules\Identity\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:attendance',
])->group(function (): void {
    Route::get('/attendance/sessions', [AttendanceSessionController::class, 'index'])
        ->middleware(RequirePermission::class.':attendance.sessions.view')
        ->name('api.v1.attendance.sessions.index');

    Route::post('/attendance/sessions', [AttendanceSessionController::class, 'store'])
        ->middleware(RequirePermission::class.':attendance.sessions.mark')
        ->name('api.v1.attendance.sessions.store');

    Route::get('/attendance/sessions/{id}', [AttendanceSessionController::class, 'show'])
        ->middleware(RequirePermission::class.':attendance.sessions.view')
        ->name('api.v1.attendance.sessions.show');

    Route::post('/attendance/sessions/{id}/lock', [AttendanceSessionController::class, 'lock'])
        ->middleware(RequirePermission::class.':attendance.sessions.lock')
        ->name('api.v1.attendance.sessions.lock');

    Route::get('/attendance/summary', [AttendanceSummaryController::class, 'index'])
        ->middleware(RequirePermission::class.':attendance.reports.view')
        ->name('api.v1.attendance.summary.index');

    Route::get('/attendance/special', [SpecialAttendanceController::class, 'index'])
        ->middleware(RequirePermission::class.':attendance.special.manage')
        ->name('api.v1.attendance.special.index');

    Route::post('/attendance/special', [SpecialAttendanceController::class, 'store'])
        ->middleware(RequirePermission::class.':attendance.special.manage')
        ->name('api.v1.attendance.special.store');

    Route::delete('/attendance/special/{id}', [SpecialAttendanceController::class, 'destroy'])
        ->middleware(RequirePermission::class.':attendance.special.manage')
        ->name('api.v1.attendance.special.destroy');
});
