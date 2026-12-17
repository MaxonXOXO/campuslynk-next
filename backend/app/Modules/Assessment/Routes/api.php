<?php

declare(strict_types=1);

use App\Modules\Assessment\Http\Controllers\AssessmentItemController;
use App\Modules\Assessment\Http\Controllers\AssessmentSchemeController;
use App\Modules\Assessment\Http\Controllers\AssessmentScoreController;
use App\Modules\Assessment\Http\Controllers\CiaController;
use App\Modules\Identity\Middleware\RequirePermission;
use Illuminate\Support\Facades\Route;

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.schemes.view',
])->group(function () {
    Route::get('/assessment/schemes', [AssessmentSchemeController::class, 'index'])
        ->name('api.v1.assessment.schemes.index');
});

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.scores.view',
])->group(function () {
    Route::get('/assessment/items', [AssessmentItemController::class, 'index'])
        ->name('api.v1.assessment.items.index');

    Route::get('/assessment/scores', [AssessmentScoreController::class, 'index'])
        ->name('api.v1.assessment.scores.index');

    Route::get('/assessment/cia', [CiaController::class, 'index'])
        ->name('api.v1.assessment.cia.index');
});

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.items.manage',
])->group(function () {
    Route::post('/assessment/items', [AssessmentItemController::class, 'store'])
        ->name('api.v1.assessment.items.store');

    Route::patch('/assessment/items/{id}', [AssessmentItemController::class, 'update'])
        ->name('api.v1.assessment.items.update');

    Route::delete('/assessment/items/{id}', [AssessmentItemController::class, 'destroy'])
        ->name('api.v1.assessment.items.destroy');
});

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.scores.enter',
])->group(function () {
    Route::post('/assessment/scores/bulk', [AssessmentScoreController::class, 'bulkStore'])
        ->name('api.v1.assessment.scores.bulk');
});

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.cia.calculate',
])->group(function () {
    Route::post('/assessment/cia/calculate', [CiaController::class, 'calculate'])
        ->name('api.v1.assessment.cia.calculate');
});

Route::middleware([
    'auth:sanctum',
    'module:assessment',
    RequirePermission::class.':assessment.cia.submit',
])->group(function () {
    Route::post('/assessment/cia/approval', [CiaController::class, 'approval'])
        ->name('api.v1.assessment.cia.approval');
});
