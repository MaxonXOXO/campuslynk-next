<?php

declare(strict_types=1);

use App\Modules\Identity\Middleware\RequirePermission;
use App\Modules\Office\Http\Controllers\OfficeRequestController;
use App\Modules\Office\Http\Controllers\OfficeSettingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'module:office'])->group(function () {
    Route::get('/office/requests', [OfficeRequestController::class, 'index'])
        ->middleware(RequirePermission::class.':office.requests.view')
        ->name('api.v1.office.requests.index');

    Route::post('/office/requests', [OfficeRequestController::class, 'store'])
        ->middleware(RequirePermission::class.':office.requests.create')
        ->name('api.v1.office.requests.store');

    Route::patch('/office/requests/{id}/review', [OfficeRequestController::class, 'review'])
        ->middleware(RequirePermission::class.':office.requests.manage')
        ->name('api.v1.office.requests.review');

    Route::get('/office/settings', [OfficeSettingController::class, 'index'])
        ->middleware(RequirePermission::class.':office.sf_settings.manage')
        ->name('api.v1.office.settings.index');

    Route::patch('/office/settings', [OfficeSettingController::class, 'update'])
        ->middleware(RequirePermission::class.':office.sf_settings.manage')
        ->name('api.v1.office.settings.update');
});
