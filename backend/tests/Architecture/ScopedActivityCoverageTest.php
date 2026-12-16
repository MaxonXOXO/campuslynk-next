<?php

declare(strict_types=1);

test('covered modules write activity entries exclusively through ScopedActivity::log', function () {
    $coveredModules = ['Identity', 'Organisation', 'Students'];
    $violations = [];

    foreach ($coveredModules as $module) {
        $moduleDir = realpath(__DIR__."/../../app/Modules/{$module}");
        expect($moduleDir)->not->toBeFalse();

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator((string) $moduleDir, FilesystemIterator::SKIP_DOTS)
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());
            if (preg_match('/(?<![a-zA-Z0-9_>])activity\s*\(/', $content) === 1) {
                $violations[] = $file->getPathname().' calls activity() directly instead of App\Core\Audit\ScopedActivity::log().';
            }
        }
    }

    expect($violations)->toBeEmpty(implode(PHP_EOL, $violations));
});
