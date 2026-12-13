<?php

declare(strict_types=1);

use App\Core\Modules\Contracts\ModuleManifestContract;
use App\Modules\Students\StudentsModule;

it('implements ModuleManifestContract and returns expected manifest attributes', function () {
    $module = new StudentsModule(app());

    expect($module)->toBeInstanceOf(ModuleManifestContract::class)
        ->and($module->slug())->toBe('students')
        ->and($module->name())->toBe('Students')
        ->and($module->isCore())->toBe(false)
        ->and($module->permissions())->toBeArray();
});
