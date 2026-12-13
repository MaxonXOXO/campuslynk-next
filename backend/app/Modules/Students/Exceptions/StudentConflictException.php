<?php

declare(strict_types=1);

namespace App\Modules\Students\Exceptions;

use RuntimeException;

final class StudentConflictException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $slug = 'student-conflict',
        public readonly int $status = 422,
    ) {
        parent::__construct($message);
    }
}
