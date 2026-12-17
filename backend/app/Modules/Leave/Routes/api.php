<?php

declare(strict_types=1);

use App\Modules\Identity\Middleware\RequirePermission;
use App\Modules\Leave\Http\Controllers\StaffCclController;
use App\Modules\Leave\Http\Controllers\StaffLeaveController;
use App\Modules\Leave\Http\Controllers\StudentLeaveController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:leave',
])->group(function (): void {
    // Student Leave Routes
    Route::get('/leave/student', [StudentLeaveController::class, 'index'])
        ->middleware(RequirePermission::class.':leave.student.view')
        ->name('api.v1.leave.student.index');

    Route::post('/leave/student', [StudentLeaveController::class, 'store'])
        ->middleware(RequirePermission::class.':leave.student.apply')
        ->name('api.v1.leave.student.store');

    Route::patch('/leave/student/{id}/review', [StudentLeaveController::class, 'review'])
        ->middleware(RequirePermission::class.':leave.student.review')
        ->name('api.v1.leave.student.review');

    // Staff Leave Routes
    Route::get('/leave/staff', [StaffLeaveController::class, 'index'])
        ->middleware(RequirePermission::class.':leave.staff.view')
        ->name('api.v1.leave.staff.index');

    Route::post('/leave/staff', [StaffLeaveController::class, 'store'])
        ->middleware(RequirePermission::class.':leave.staff.apply')
        ->name('api.v1.leave.staff.store');

    Route::post('/leave/staff/{id}/approve', [StaffLeaveController::class, 'approve'])
        ->middleware(RequirePermission::class.':leave.staff.approve_hod')
        ->name('api.v1.leave.staff.approve');

    // CCL Credits Routes
    Route::get('/leave/ccl', [StaffCclController::class, 'index'])
        ->middleware(RequirePermission::class.':leave.ccl.manage')
        ->name('api.v1.leave.ccl.index');

    Route::post('/leave/ccl', [StaffCclController::class, 'store'])
        ->middleware(RequirePermission::class.':leave.ccl.manage')
        ->name('api.v1.leave.ccl.store');
});
