<?php

declare(strict_types=1);

namespace App\Modules\Office\Actions;

use App\Modules\Office\Models\OfficeSetting;
use Carbon\Carbon;

final class UpdateOfficeSettingsAction
{
    /**
     * @param  array<string, string|null>  $settings
     */
    public function execute(array $settings, string $userId): void
    {
        $now = Carbon::now();

        foreach ($settings as $key => $value) {
            OfficeSetting::updateOrCreate(
                ['key' => $key],
                [
                    'value' => $value,
                    'updated_by_user_id' => $userId,
                    'updated_at' => $now,
                ]
            );
        }
    }
}
