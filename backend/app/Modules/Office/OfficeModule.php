<?php

declare(strict_types=1);

namespace App\Modules\Office;

use App\Core\Modules\Contracts\ModuleManifestContract;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class OfficeModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'office';
    }

    public function name(): string
    {
        return 'Office';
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
            'office.requests.view',
            'office.requests.create',
            'office.requests.manage',
            'office.sf_settings.manage',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        return [
            'principal' => [
                'office.requests.view',
                'office.requests.create',
                'office.requests.manage',
                'office.sf_settings.manage',
            ],
            'sf_office' => [
                'office.requests.view',
                'office.requests.create',
                'office.requests.manage',
                'office.sf_settings.manage',
            ],
            'academic_coordinator' => [
                'office.requests.view',
                'office.requests.create',
                'office.requests.manage',
                'office.sf_settings.manage',
            ],
            'hod' => [
                'office.requests.view',
                'office.requests.create',
                'office.requests.manage',
                'office.sf_settings.manage',
            ],
            'tutor' => [
                'office.requests.view',
                'office.requests.create',
            ],
            'lecturer' => [
                'office.requests.view',
                'office.requests.create',
            ],
            'student' => [
                'office.requests.view',
                'office.requests.create',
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
