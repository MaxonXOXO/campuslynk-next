<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Support\ActivityLogger;

final class ScopedActivity
{
    /**
     * Create a Spatie ActivityLogger that stamps immutable write-time scope tags
     * onto the activity_log row (ADR-0017 §6).
     */
    public static function log(
        string $logName,
        ?string $departmentScopeLabel = null,
        ?string $batchScopeLabel = null,
        ?string $subjectUserId = null,
    ): ActivityLogger {
        return activity($logName)->tap(
            static function (Model $activity) use ($departmentScopeLabel, $batchScopeLabel, $subjectUserId): void {
                $activity->setAttribute('department_scope_label', $departmentScopeLabel);
                $activity->setAttribute('batch_scope_label', $batchScopeLabel);
                $activity->setAttribute('subject_user_id', $subjectUserId);
            }
        );
    }
}
