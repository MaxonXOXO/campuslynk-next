<?php

declare(strict_types=1);

use App\Core\Audit\Middleware\BypassAuditTransaction;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\Route;

uses(TestCase::class);

it('covers every api/v1 mutation route in either audit.wrapped_routes or audit.bypass_routes', function (): void {
    /** @var list<string> $wrapped */
    $wrapped = config('audit.wrapped_routes', []);
    /** @var list<string> $bypass */
    $bypass = config('audit.bypass_routes', []);

    // No overlap between wrapped and bypass lists
    $overlap = array_values(array_intersect($wrapped, $bypass));
    expect($overlap)->toBe([], 'Routes present in both wrapped_routes and bypass_routes: '.implode(', ', $overlap));

    $mutationMethods = ['POST', 'PUT', 'PATCH', 'DELETE'];
    $registeredMutationNames = [];
    $uncovered = [];

    /** @var array<RouteItem> $routes */
    $routes = Route::getRoutes()->getRoutes();

    foreach ($routes as $route) {
        $uri = '/'.ltrim($route->uri(), '/');
        if (! str_starts_with($uri, '/api/v1/')) {
            continue;
        }

        $methods = array_intersect($route->methods(), $mutationMethods);
        if ($methods === []) {
            continue;
        }

        $name = $route->getName();
        if ($name === null || $name === '') {
            $uncovered[] = implode('|', $methods).' '.$uri.' (unnamed)';

            continue;
        }

        $registeredMutationNames[] = $name;

        if (! in_array($name, $wrapped, true) && ! in_array($name, $bypass, true)) {
            $uncovered[] = $name.' ('.$uri.')';
        }

        if (in_array($name, $bypass, true) && $name !== 'api.v1.auth.login') {
            $middleware = $route->gatherMiddleware();
            $hasBypassMiddleware = in_array(BypassAuditTransaction::class, $middleware, true)
                || in_array('audit.bypass_transaction', $middleware, true);
            expect($hasBypassMiddleware)->toBeTrue("Bypass route [{$name}] must attach audit.bypass_transaction middleware.");
        }
    }

    expect($uncovered)->toBe([], 'Uncovered mutation routes: '.implode(', ', $uncovered));

    // No stale route names in config/audit.php
    $configured = array_merge($wrapped, $bypass);
    $stale = array_values(array_diff($configured, $registeredMutationNames));
    expect($stale)->toBe([], 'Stale routes in config/audit.php: '.implode(', ', $stale));
});

it('forbids Mail::, Http::, or synchronous Storage:: calls inside wrapped Actions', function (): void {
    $baseDir = dirname(__DIR__, 2);
    $actionFiles = glob($baseDir.'/app/Modules/*/Actions/*.php') ?: [];
    expect($actionFiles)->not->toBeEmpty();

    // Actions whose routes explicitly bypass the request-wide wrapper or only read/serve
    $bypassOrReadOnlyActions = [
        'UploadMyAvatarAction.php',
        'ServeUserAvatarAction.php',
    ];

    $violations = [];

    foreach ($actionFiles as $file) {
        $basename = basename($file);
        if (in_array($basename, $bypassOrReadOnlyActions, true)) {
            continue;
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            continue;
        }

        if (preg_match('/\b(Mail|Http)::/', $contents) === 1) {
            $violations[] = "{$basename}: contains Mail:: or Http:: call";
        }

        if (preg_match('/\bStorage::/', $contents) === 1 && ! str_contains($contents, 'afterCommit')) {
            $violations[] = "{$basename}: contains Storage:: call without afterCommit";
        }
    }

    expect($violations)->toBe([], 'External I/O violations in wrapped Actions: '.implode('; ', $violations));
});

it('forbids session-level SET or SET LOCAL SQL statements outside set_config(..., true)', function (): void {
    $baseDir = dirname(__DIR__, 2);
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir.'/app', FilesystemIterator::SKIP_DOTS)
    );

    $violations = [];

    /** @var SplFileInfo $file */
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());
        if ($contents === false) {
            continue;
        }

        // Match SQL statements executing SET app.* or SET LOCAL ...
        if (preg_match('/->\s*(statement|unprepared|select|selectOne)\s*\(\s*[\'"`]\s*SET\s+(LOCAL\s+)?[a-zA-Z0-9_.]+/i', $contents) === 1) {
            $violations[] = str_replace($baseDir.'/', '', $file->getPathname());
        }
    }

    expect($violations)->toBe([], 'Session-level SET / SET LOCAL found in: '.implode(', ', $violations));
});
