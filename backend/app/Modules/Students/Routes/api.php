<?php

declare(strict_types=1);

use App\Modules\Identity\Middleware\RequirePermission;
use App\Modules\Students\Http\Controllers\ParentPortalController;
use App\Modules\Students\Http\Controllers\StudentController;
use App\Modules\Students\Http\Controllers\StudentImportController;
use App\Modules\Students\Http\Controllers\StudentPortalController;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:students',
])->group(function (): void {
    Route::get('/students', [StudentController::class, 'index'])
        ->middleware(RequirePermission::class.':students.student.view')
        ->name('api.v1.students.index');
    Route::post('/students', [StudentController::class, 'store'])
        ->middleware(RequirePermission::class.':students.student.create')
        ->name('api.v1.students.store');
    Route::get('/students/parent-overview', [ParentPortalController::class, 'overview'])
        ->middleware(RequirePermission::class.':students.student.view')
        ->name('api.v1.students.parent-overview');
    Route::get('/students/my-overview', [StudentPortalController::class, 'overview'])
        ->middleware(RequirePermission::class.':students.student.view')
        ->name('api.v1.students.my-overview');
    Route::get('/students/{student}', [StudentController::class, 'show'])
        ->middleware(RequirePermission::class.':students.student.view')
        ->name('api.v1.students.show');
    Route::patch('/students/{student}', [StudentController::class, 'update'])
        ->middleware(RequirePermission::class.':students.student.update')
        ->name('api.v1.students.update');
    Route::post('/students/{student}/reset-credentials', [StudentController::class, 'resetCredentials'])
        ->middleware(RequirePermission::class.':students.credentials.issue')
        ->name('api.v1.students.reset-credentials');

    Route::get('/student-imports', [StudentImportController::class, 'index'])
        ->middleware(RequirePermission::class.':students.credentials.issue')
        ->name('api.v1.student-imports.index');
    Route::get('/student-imports/template', [StudentImportController::class, 'template'])
        ->middleware(RequirePermission::class.':students.student.import')
        ->name('api.v1.student-imports.template');
    Route::post('/student-imports/preview', [StudentImportController::class, 'preview'])
        ->middleware([RequirePermission::class.':students.student.import', 'audit.bypass_transaction'])
        ->name('api.v1.student-imports.preview');
    Route::post('/student-imports/{id}/commit', [StudentImportController::class, 'commit'])
        ->middleware(RequirePermission::class.':students.student.import')
        ->name('api.v1.student-imports.commit');
    Route::get('/student-imports/{id}', [StudentImportController::class, 'show'])
        ->middleware(RequirePermission::class.':students.student.import')
        ->name('api.v1.student-imports.show');
    Route::post('/student-imports/{id}/issue-credentials', [StudentImportController::class, 'issueCredentials'])
        ->middleware([RequirePermission::class.':students.credentials.issue', 'audit.bypass_transaction'])
        ->name('api.v1.student-imports.issue-credentials');
});
