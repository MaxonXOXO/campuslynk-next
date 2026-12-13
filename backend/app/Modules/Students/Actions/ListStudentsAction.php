<?php

declare(strict_types=1);

namespace App\Modules\Students\Actions;

use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentScopeAuthorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class ListStudentsAction
{
    public function __construct(
        private readonly StudentScopeAuthorizer $authorizer,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Student>
     */
    public function execute(
        Authenticatable $actor,
        string $batchId,
        ?string $search = null,
        int $perPage = 25,
    ): LengthAwarePaginator {
        $this->authorizer->authorizeBatch($actor, $batchId, 'students.student.view');

        $query = Student::query()
            ->with('activeEnrollment')
            ->whereHas('activeEnrollment', static function ($q) use ($batchId): void {
                $q->where('batch_id', $batchId);
            });

        if ($search !== null && trim($search) !== '') {
            $term = '%'.strtolower(trim($search)).'%';
            $query->where(static function ($q) use ($term): void {
                $q->whereRaw('LOWER(admission_number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(registration_number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(COALESCE(sbte_number, \'\')) LIKE ?', [$term]);
            });
        }

        return $query->orderBy('admission_number')->paginate($perPage);
    }
}
