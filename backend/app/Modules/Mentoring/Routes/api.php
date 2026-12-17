<?php

declare(strict_types=1);

use App\Modules\Identity\Middleware\RequirePermission;
use App\Modules\Mentoring\Http\Controllers\MentoringDiaryController;
use App\Modules\Mentoring\Http\Controllers\MentoringInterventionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'module:mentoring'])->prefix('mentoring')->group(function (): void {
    // Diaries
    Route::get('/diaries', [MentoringDiaryController::class, 'index'])
        ->middleware(RequirePermission::class.':mentoring.diaries.view')
        ->name('api.v1.mentoring.diaries.index');

    Route::post('/diaries', [MentoringDiaryController::class, 'store'])
        ->middleware(RequirePermission::class.':mentoring.diaries.manage')
        ->name('api.v1.mentoring.diaries.store');

    Route::patch('/diaries/{id}/approval', [MentoringDiaryController::class, 'approve'])
        ->middleware(RequirePermission::class.':mentoring.diaries.manage')
        ->name('api.v1.mentoring.diaries.approve');

    Route::delete('/diaries/{id}', [MentoringDiaryController::class, 'destroy'])
        ->middleware(RequirePermission::class.':mentoring.diaries.manage')
        ->name('api.v1.mentoring.diaries.destroy');

    // Interventions
    Route::get('/interventions', [MentoringInterventionController::class, 'index'])
        ->middleware(RequirePermission::class.':mentoring.diaries.view')
        ->name('api.v1.mentoring.interventions.index');

    Route::post('/interventions', [MentoringInterventionController::class, 'store'])
        ->middleware(RequirePermission::class.':mentoring.interventions.manage')
        ->name('api.v1.mentoring.interventions.store');

    Route::patch('/interventions/{id}', [MentoringInterventionController::class, 'update'])
        ->middleware(RequirePermission::class.':mentoring.interventions.manage')
        ->name('api.v1.mentoring.interventions.update');
});
