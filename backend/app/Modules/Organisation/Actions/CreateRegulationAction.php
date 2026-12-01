<?php

declare(strict_types=1);

namespace App\Modules\Organisation\Actions;

use App\Modules\Organisation\Models\Regulation;

final class CreateRegulationAction
{
    /**
     * @param  array<string, mixed>  $configJson
     */
    public function execute(
        string $code,
        string $name,
        int $effectiveFromYear,
        array $configJson = ['active' => true],
    ): Regulation {
        /** @var Regulation $regulation */
        $regulation = Regulation::create([
            'code' => strtoupper(trim($code)),
            'name' => trim($name),
            'effective_from_year' => $effectiveFromYear,
            'config_json' => $configJson,
        ]);

        return $regulation;
    }
}

