<?php

declare(strict_types=1);

use App\Modules\Communication\Http\Controllers\NoticeController;
use App\Modules\Identity\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'module:communication'])->prefix('communication')->group(function (): void {
    Route::get('/notices', [NoticeController::class, 'index'])
        ->middleware(RequirePermission::class.':communication.notices.view')
        ->name('api.v1.communication.notices.index');

    Route::post('/notices', [NoticeController::class, 'store'])
        ->middleware(RequirePermission::class.':communication.notices.manage')
        ->name('api.v1.communication.notices.store');

    Route::patch('/notices/{id}', [NoticeController::class, 'update'])
        ->middleware(RequirePermission::class.':communication.notices.manage')
        ->name('api.v1.communication.notices.update');

    Route::delete('/notices/{id}', [NoticeController::class, 'destroy'])
        ->middleware(RequirePermission::class.':communication.notices.manage')
        ->name('api.v1.communication.notices.destroy');
});
