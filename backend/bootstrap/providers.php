<?php

use App\Core\Modules\ModulesServiceProvider;
use App\Core\Tenancy\TenancyServiceProvider;
use App\Modules\Academics\AcademicsModule;
use App\Modules\Identity\IdentityModule;
use App\Modules\Organisation\OrganisationModule;
use App\Modules\Students\StudentsModule;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    ModulesServiceProvider::class,
    IdentityModule::class,
    OrganisationModule::class,
    StudentsModule::class,
    AcademicsModule::class,
];
