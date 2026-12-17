<?php

declare(strict_types=1);

namespace App\Modules\Assessment;

use App\Core\Modules\Contracts\ModuleManifestContract;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AssessmentModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'assessment';
    }

    public function name(): string
    {
        return 'Assessment';
    }

    public function isCore(): bool
    {
        return false;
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
            'assessment.schemes.view',
            'assessment.schemes.manage',
            'assessment.items.manage',
            'assessment.scores.view',
            'assessment.scores.enter',
            'assessment.cia.calculate',
            'assessment.cia.submit',
            'assessment.cia.lock',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        $all = $this->permissions();
        $lecturerPerms = [
            'assessment.schemes.view',
            'assessment.items.manage',
            'assessment.scores.view',
            'assessment.scores.enter',
            'assessment.cia.calculate',
        ];
        $studentPerms = [
            'assessment.schemes.view',
            'assessment.scores.view',
        ];

        return [
            'super_admin' => $all,
            'principal' => $all,
            'hod' => $all,
            'academic_coordinator' => $all,
            'gen_dept_coordinator' => $lecturerPerms,
            'tutor' => $lecturerPerms,
            'lecturer' => $lecturerPerms,
            'student' => $studentPerms,
        ];
    }

    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }
}
