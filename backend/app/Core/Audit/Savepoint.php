<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Support\Facades\DB;
use Throwable;

final class Savepoint
{
    /**
     * Execute a callback inside a tenant savepoint (nested transaction) and return
     * the fallback value on failure so PostgreSQL does not enter 25P02 aborted state.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T|(callable(Throwable): T)  $fallback
     * @return T
     */
    public static function attempt(callable $callback, mixed $fallback = null): mixed
    {
        try {
            return DB::connection('tenant')->transaction(static fn (): mixed => $callback());
        } catch (Throwable $e) {
            return is_callable($fallback) ? $fallback($e) : $fallback;
        }
    }
}
