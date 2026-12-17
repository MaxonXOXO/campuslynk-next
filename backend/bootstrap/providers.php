<?php

use App\Core\Modules\ModulesServiceProvider;
use App\Core\Tenancy\TenancyServiceProvider;
use App\Modules\Academics\AcademicsModule;
use App\Modules\Assessment\AssessmentModule;
use App\Modules\Attendance\AttendanceModule;
use App\Modules\Communication\CommunicationModule;
use App\Modules\Identity\IdentityModule;
use App\Modules\Leave\LeaveModule;
use App\Modules\Mentoring\MentoringModule;
use App\Modules\Office\OfficeModule;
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
    AttendanceModule::class,
    MentoringModule::class,
    CommunicationModule::class,
    LeaveModule::class,
    AssessmentModule::class,
    OfficeModule::class,
];
