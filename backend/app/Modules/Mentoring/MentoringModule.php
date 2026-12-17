<?php

declare(strict_types=1);

namespace App\Modules\Mentoring;

use App\Core\Modules\Contracts\ModuleManifestContract;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class MentoringModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'mentoring';
    }

    public function name(): string
    {
        return 'Mentoring';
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
            'mentoring.diaries.view',
            'mentoring.diaries.manage',
            'mentoring.interventions.manage',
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
            'tutor' => $all,
            'mentor' => $all,
            'lecturer' => ['mentoring.diaries.view'],
            'student' => ['mentoring.diaries.view'],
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
        //
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }
}
