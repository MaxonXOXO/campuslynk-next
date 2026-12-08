<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Scheduled console tasks for Academic Suite.
Schedule::command('impersonation:prune-expired')->everyFiveMinutes();
