<?php

declare(strict_types=1);

namespace App\Modules\Students;

use App\Core\Modules\Contracts\ModuleManifestContract;
use App\Modules\Organisation\Contracts\BatchStudentCountContract;
use App\Modules\Students\Console\Commands\EtlStudentsCommand;
use App\Modules\Students\Console\Commands\EtlStudentsRollbackCommand;
use App\Modules\Students\Services\BatchStudentCountService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class StudentsModule extends ServiceProvider implements ModuleManifestContract
{
    public function slug(): string
    {
        return 'students';
    }

    public function name(): string
    {
        return 'Students';
    }

    public function isCore(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return [
            'students.student.view',
            'students.self.view',
            'students.student.create',
            'students.student.update',
            'students.student.import',
            'students.credentials.issue',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public function rolePermissions(): array
    {
        return [
            'super_admin' => [
                'students.student.view',
                'students.self.view',
                'students.student.create',
                'students.student.update',
                'students.student.import',
                'students.credentials.issue',
            ],
            'principal' => [
                'students.student.view',
                'students.self.view',
                'students.student.create',
                'students.student.update',
                'students.student.import',
                'students.credentials.issue',
            ],
            'hod' => [
                'students.student.view',
                'students.self.view',
                'students.student.create',
                'students.student.update',
                'students.student.import',
                'students.credentials.issue',
            ],
            'gen_dept_coordinator' => [
                'students.student.view',
                'students.self.view',
                'students.student.create',
                'students.student.update',
                'students.student.import',
                'students.credentials.issue',
            ],
            'tutor' => [
                'students.student.view',
                'students.self.view',
                'students.student.create',
                'students.student.update',
                'students.student.import',
                'students.credentials.issue',
            ],
            'student' => [
                'students.self.view',
            ],
            'parent' => [
                'students.self.view',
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

    public function register(): void
    {
        $this->app->bind(BatchStudentCountContract::class, BatchStudentCountService::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ($this->app->runningInConsole()) {
            $this->commands([
                EtlStudentsCommand::class,
                EtlStudentsRollbackCommand::class,
            ]);
        }
    }
}
