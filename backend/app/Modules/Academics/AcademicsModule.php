<?php

declare(strict_types=1);

namespace App\Modules\Academics;

use App\Core\Modules\Contracts\ModuleManifestContract;
use App\Modules\Academics\Contracts\AcademicsDirectoryContract;
use App\Modules\Academics\Services\AcademicsDirectoryService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AcademicsModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'academics';
    }

    public function name(): string
    {
        return 'Academics';
    }

    public function isCore(): bool
    {
        return true;
    }

    public function seeders(): array
    {
        return [];
    }

    public function registerRoutes(): void
    {
        $routesPath = __DIR__.'/Routes/api.php';
        if (file_exists($routesPath)) {
            Route::prefix('api/v1')
                ->middleware('api')
                ->group($routesPath);
        }
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            'academics.courses.view',
            'academics.courses.manage',
            'academics.offerings.view',
            'academics.offerings.manage',
            'academics.assignments.manage',
            'academics.timetable.view',
            'academics.timetable.manage',
            'academics.calendar.view',
            'academics.calendar.manage',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        $all = $this->permissions();
        $readOnly = [
            'academics.courses.view',
            'academics.offerings.view',
            'academics.timetable.view',
            'academics.calendar.view',
        ];

        return [
            'super_admin' => $all,
            'principal' => $all,
            'hod' => $all,
            'academic_coordinator' => $all,
            'gen_dept_coordinator' => $readOnly,
            'tutor' => $readOnly,
            'lecturer' => $readOnly,
            'student' => $readOnly,
        ];
    }

    public function register(): void
    {
        $this->app->singleton(AcademicsDirectoryContract::class, AcademicsDirectoryService::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }
}
