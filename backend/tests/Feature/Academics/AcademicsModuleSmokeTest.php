<?php

declare(strict_types=1);

use App\Core\Modules\Contracts\ModuleManifestContract;
use App\Modules\Academics\AcademicsModule;

it('implements ModuleManifestContract and returns expected manifest attributes', function () {
    $module = new AcademicsModule(app());

    expect($module)->toBeInstanceOf(ModuleManifestContract::class)
        ->and($module->slug())->toBe('academics')
        ->and($module->name())->toBe('Academics')
        ->and($module->isCore())->toBe(true)
        ->and($module->permissions())->toBeArray();
});
