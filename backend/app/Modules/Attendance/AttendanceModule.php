<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Core\Modules\Contracts\ModuleManifestContract;
use App\Modules\Attendance\Contracts\AttendanceSummaryContract;
use App\Modules\Attendance\Services\AttendanceSummaryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AttendanceModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'attendance';
    }

    public function name(): string
    {
        return 'Attendance';
    }

    public function isCore(): bool
    {
        return false;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            'attendance.sessions.view',
            'attendance.sessions.mark',
            'attendance.sessions.lock',
            'attendance.special.manage',
            'attendance.reports.view',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        $all = $this->permissions();

        return [
            'super_admin' => $all,
            'principal' => $all,
            'hod' => $all,
            'academic_coordinator' => $all,
            'gen_dept_coordinator' => ['attendance.sessions.view', 'attendance.sessions.mark', 'attendance.reports.view'],
            'tutor' => $all,
            'lecturer' => ['attendance.sessions.view', 'attendance.sessions.mark', 'attendance.reports.view'],
            'student' => ['attendance.sessions.view', 'attendance.reports.view'],
        ];
    }

    /**
     * @return array<string, class-string<Seeder>>
     */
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

    public function register(): void
    {
        $this->app->bind(AttendanceSummaryContract::class, AttendanceSummaryService::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }
}
