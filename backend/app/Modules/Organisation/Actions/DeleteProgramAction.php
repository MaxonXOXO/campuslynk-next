<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Actions;

use App\Modules\Organisation\Exceptions\ProgramInUseException;
use App\Modules\Organisation\Models\Program;

final class DeleteProgramAction
{
    public function execute(Program $program): void
    {
        if ($program->batches()->exists()) {
            throw new ProgramInUseException('Cannot delete program because one or more batches reference it.');
        }

        $program->delete();
    }
}

