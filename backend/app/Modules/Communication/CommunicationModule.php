<?php

declare(strict_types=1);

namespace App\Modules\Communication;

use App\Core\Modules\Contracts\ModuleManifestContract;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CommunicationModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'communication';
    }

    public function name(): string
    {
        return 'Communication';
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
            'communication.notices.view',
            'communication.notices.manage',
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
            'tutor' => ['communication.notices.view'],
            'mentor' => ['communication.notices.view'],
            'lecturer' => ['communication.notices.view'],
            'student' => ['communication.notices.view'],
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
