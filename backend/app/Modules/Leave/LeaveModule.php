<?php

declare(strict_types=1);

namespace App\Modules\Leave;

use App\Core\Modules\Contracts\ModuleManifestContract;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class LeaveModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'leave';
    }

    public function name(): string
    {
        return 'Leave';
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
            'leave.student.view',
            'leave.student.apply',
            'leave.student.review',
            'leave.staff.view',
            'leave.staff.apply',
            'leave.staff.approve_hod',
            'leave.staff.approve_final',
            'leave.ccl.manage',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        return [
            'super_admin' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.student.review',
                'leave.staff.view',
                'leave.staff.apply',
                'leave.staff.approve_hod',
                'leave.staff.approve_final',
                'leave.ccl.manage',
            ],
            'principal' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.student.review',
                'leave.staff.view',
                'leave.staff.apply',
                'leave.staff.approve_hod',
                'leave.staff.approve_final',
                'leave.ccl.manage',
            ],
            'hod' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.student.review',
                'leave.staff.view',
                'leave.staff.apply',
                'leave.staff.approve_hod',
                'leave.ccl.manage',
            ],
            'academic_coordinator' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.student.review',
                'leave.staff.view',
                'leave.staff.apply',
                'leave.staff.approve_final',
                'leave.ccl.manage',
            ],
            'tutor' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.student.review',
                'leave.staff.view',
                'leave.staff.apply',
            ],
            'lecturer' => [
                'leave.student.view',
                'leave.student.apply',
                'leave.staff.view',
                'leave.staff.apply',
            ],
            'student' => [
                'leave.student.view',
                'leave.student.apply',
            ],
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

    public function boot(): void
    {
        $this->registerRoutes();
    }
}
