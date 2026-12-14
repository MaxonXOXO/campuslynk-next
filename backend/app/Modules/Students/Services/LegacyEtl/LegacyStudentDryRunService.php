<?php

declare(strict_types=1);

namespace App\Modules\Students\Services\LegacyEtl;

use App\Modules\Identity\Contracts\CreatesStudentUserContract;
use App\Modules\Organisation\Contracts\BatchLookupContract;
use App\Modules\Students\Models\BatchEnrollment;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentIdentifierFormatter;
use DateTimeImmutable;
use PDO;

final class LegacyStudentDryRunService
{
    /** @var list<string> */
    private const REQUIRED_BRANCHES = ['ME', 'CE', 'EEE', 'AU', 'CT', 'EL'];

    public function __construct(
        private readonly BatchLookupContract $batchLookup,
        private readonly CreatesStudentUserContract $identityCreator,
        private readonly StudentIdentifierFormatter $formatter,
    ) {}

    /**
     * Run mandatory pre-flight checks and full dry-run analysis without writing to the tenant database.
     *
     * @param  array<string, array{department_code: string, start_year: int, expected_semester: int}>  $classroomMap
     * @return array{
     *     ok: bool,
     *     preflight: array{
     *         ok: bool,
     *         errors: list<string>,
     *         checked_branches: list<string>,
     *         mapped_classrooms: int
     *     },
     *     report: array<string, mixed>|null
     * }
     */
    public function execute(PDO $sourcePdo, array $classroomMap): array
    {
        $plan = $this->buildPlan($sourcePdo, $classroomMap);

        return [
            'ok' => $plan['ok'],
            'preflight' => $plan['preflight'],
            'report' => $plan['report'],
        ];
    }

    /**
     * Build the full pre-flight, dry-run report, and normalized creatable row list.
     *
     * @param  array<string, array{department_code: string, start_year: int, expected_semester: int}>  $classroomMap
     * @return array{
     *     ok: bool,
     *     preflight: array{
     *         ok: bool,
     *         errors: list<string>,
     *         checked_branches: list<string>,
     *         mapped_classrooms: int
     *     },
     *     report: array<string, mixed>|null,
     *     resolved_classrooms: array<string, array{batch_id: string, department_id: string, department_code: string, start_year: int, current_semester: int}>,
     *     creatable_rows: list<array<string, mixed>>
     * }
     */
    public function buildPlan(PDO $sourcePdo, array $classroomMap): array
    {
        $preflight = $this->runPreflight($sourcePdo, $classroomMap);

        if (! $preflight['ok']) {
            return [
                'ok' => false,
                'preflight' => [
                    'ok' => false,
                    'errors' => $preflight['errors'],
                    'checked_branches' => self::REQUIRED_BRANCHES,
                    'mapped_classrooms' => count($classroomMap),
                ],
                'report' => null,
                'resolved_classrooms' => [],
                'creatable_rows' => [],
            ];
        }

        /** @var array<string, array{batch_id: string, department_id: string, department_code: string, start_year: int, current_semester: int}> $resolvedClassrooms */
        $resolvedClassrooms = $preflight['resolved_classrooms'];

        $sourceRows = $this->fetchSourceStudents($sourcePdo);

        // Pass 1: compute within-dump duplicate sets and global identifier ownership (precedence: adm > reg > sbte > email).
        $admCounts = [];
        $regCounts = [];
        $sbteCounts = [];
        $emailCounts = [];
        $rollCountsByBatch = [];
        $admOwners = [];
        $regOwners = [];
        $sbteOwners = [];

        foreach ($sourceRows as $row) {
            $admRawPass1 = trim((string) ($row['adm_no'] ?? ''));
            $admLabelPass1 = $admRawPass1 !== '' ? $admRawPass1 : '[EMPTY_ADM_NO]';
            $adm = $this->normaliseIdentifier($admRawPass1);
            if ($adm !== '') {
                $admCounts[$adm] = ($admCounts[$adm] ?? 0) + 1;
                $admOwners[$adm] ??= $admLabelPass1;
            }

            $reg = strtoupper(trim((string) ($row['reg_no'] ?? '')));
            if ($reg !== '') {
                $regKey = $this->normaliseIdentifier($reg);
                $regCounts[$regKey] = ($regCounts[$regKey] ?? 0) + 1;
                $regOwners[$regKey] ??= $admLabelPass1;
            }

            $sbte = trim((string) ($row['sbte_reg_no'] ?? ''));
            if ($sbte !== '') {
                $sbteKey = $this->normaliseIdentifier($sbte);
                $sbteCounts[$sbteKey] = ($sbteCounts[$sbteKey] ?? 0) + 1;
                $sbteOwners[$sbteKey] ??= $admLabelPass1;
            }

            $rawEmail = trim((string) ($row['email'] ?? ''));
            if ($rawEmail !== '' && ! $this->formatter->isSyntheticEmail($rawEmail)) {
                $emailKey = $this->normaliseIdentifier($rawEmail);
                $emailCounts[$emailKey] = ($emailCounts[$emailKey] ?? 0) + 1;
            }

            $classroomId = trim((string) ($row['classroom_id'] ?? ''));
            $roll = $this->parsePositiveInt($row['roll_no'] ?? null);
            if ($classroomId !== '' && isset($resolvedClassrooms[$classroomId]) && $roll !== null) {
                $batchId = $resolvedClassrooms[$classroomId]['batch_id'];
                $rollKey = $batchId.'|'.$roll;
                $rollCountsByBatch[$rollKey] = ($rollCountsByBatch[$rollKey] ?? 0) + 1;
            }
        }

        // Collect all candidate identifier values to check against existing tenant DB in one query.
        $candidateValues = [];
        foreach ($sourceRows as $row) {
            foreach (['adm_no', 'reg_no', 'sbte_reg_no'] as $col) {
                $val = trim((string) ($row[$col] ?? ''));
                if ($val !== '') {
                    $candidateValues[] = $this->normaliseIdentifier($val);
                }
            }
            $rawEmail = trim((string) ($row['email'] ?? ''));
            if ($rawEmail !== '' && ! $this->formatter->isSyntheticEmail($rawEmail)) {
                $candidateValues[] = $this->normaliseIdentifier($rawEmail);
            }
        }

        $existingIdentifiers = $candidateValues === []
            ? []
            : array_flip($this->identityCreator->findExistingIdentifierValues(array_values(array_unique($candidateValues))));

        /** @var array<string, int> $existingStudentAdms */
        $existingStudentAdms = [];
        Student::query()
            ->select(['admission_number'])
            ->get()
            ->each(function (Student $student) use (&$existingStudentAdms): void {
                $existingStudentAdms[$this->normaliseIdentifier($student->admission_number)] = 1;
            });

        /** @var array<string, int> $existingRollByBatch */
        $existingRollByBatch = [];
        BatchEnrollment::query()
            ->whereRaw('is_active is true')
            ->whereNotNull('roll_number')
            ->get(['batch_id', 'roll_number'])
            ->each(function (BatchEnrollment $enrollment) use (&$existingRollByBatch): void {
                $existingRollByBatch[$enrollment->batch_id.'|'.$enrollment->roll_number] = 1;
            });

        // Pass 2: classify rows and build sanitized reconciliation report.
        $wouldCreate = 0;
        $wouldSkipExisting = 0;
        $quarantinedRows = [];
        $clearedFieldRows = [];
        $semesterDriftRows = [];
        $creatableRows = [];
        $warningsSummary = [];
        $byBranch = [];
        $byClassroom = [];
        $byBatch = [];
        $byStatus = ['active' => 0, 'suspended' => 0];
        $byAdmissionType = ['regular' => 0, 'let' => 0];
        $identifierCounts = [
            'admission_number' => 0,
            'registration_number' => 0,
            'sbte_number' => 0,
            'email' => 0,
        ];

        $addWarning = static function (string $reason) use (&$warningsSummary): void {
            $warningsSummary[$reason] = ($warningsSummary[$reason] ?? 0) + 1;
        };

        $addCleared = static function (
            string $admNo,
            string $field,
            string $reason,
            ?string $collidingAdmNo = null,
        ) use (&$clearedFieldRows, $addWarning): void {
            $entry = [
                'admission_number' => $admNo,
                'field' => $field,
                'reason_code' => $reason,
            ];
            if ($collidingAdmNo !== null) {
                $entry['colliding_admission_number'] = $collidingAdmNo;
            }
            $clearedFieldRows[] = $entry;
            $addWarning($reason);
        };

        foreach ($sourceRows as $row) {
            $admRaw = trim((string) ($row['adm_no'] ?? ''));
            $admLabel = $admRaw !== '' ? $admRaw : '[EMPTY_ADM_NO]';
            $regRaw = strtoupper(trim((string) ($row['reg_no'] ?? '')));
            $nameRaw = trim((string) ($row['name'] ?? ''));
            $classroomId = trim((string) ($row['classroom_id'] ?? ''));

            if ($admRaw === '') {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'missing_admission_number'];

                continue;
            }
            if ($regRaw === '') {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'missing_registration_number'];

                continue;
            }
            if ($nameRaw === '') {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'missing_name'];

                continue;
            }
            if ($classroomId === '' || ! isset($resolvedClassrooms[$classroomId])) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'missing_or_unmapped_classroom'];

                continue;
            }

            $admNorm = $this->normaliseIdentifier($admRaw);
            $regNorm = $this->normaliseIdentifier($regRaw);

            if (($admCounts[$admNorm] ?? 0) > 1) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'duplicate_admission_number_in_source'];

                continue;
            }
            if (($regCounts[$regNorm] ?? 0) > 1) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'duplicate_registration_number_in_source'];

                continue;
            }
            if (isset($admOwners[$regNorm])) {
                $quarantinedRows[] = [
                    'admission_number' => $admLabel,
                    'reason_code' => 'registration_number_cross_kind_conflict',
                    'colliding_admission_number' => $admOwners[$regNorm],
                ];

                continue;
            }

            $admissionTypeRaw = strtolower(trim((string) ($row['admission_type'] ?? '')));
            $admissionType = match ($admissionTypeRaw) {
                'regular' => 'regular',
                'let' => 'let',
                default => null,
            };
            if ($admissionType === null) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'invalid_admission_type'];

                continue;
            }

            $statusRaw = strtolower(trim((string) ($row['status'] ?? '')));
            $mappedStatus = match ($statusRaw) {
                'approved' => 'active',
                'suspended', 'pending' => 'suspended',
                default => null,
            };
            if ($mappedStatus === null) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'invalid_status'];

                continue;
            }

            if (isset($existingStudentAdms[$admNorm]) || isset($existingIdentifiers[$admNorm])) {
                $wouldSkipExisting++;

                continue;
            }

            if (isset($existingIdentifiers[$regNorm])) {
                $quarantinedRows[] = ['admission_number' => $admLabel, 'reason_code' => 'registration_number_conflict_in_tenant'];

                continue;
            }

            // Field-level sanitization & conflict resolution (row stays importable).
            $sbteRaw = trim((string) ($row['sbte_reg_no'] ?? ''));
            $resolvedSbte = null;
            $hasSbte = false;
            if ($sbteRaw !== '') {
                $sbteNorm = $this->normaliseIdentifier($sbteRaw);
                if (isset($admOwners[$sbteNorm]) || isset($regOwners[$sbteNorm])) {
                    $collidingAdm = $admOwners[$sbteNorm] ?? $regOwners[$sbteNorm];
                    $addCleared($admLabel, 'sbte_number', 'SBTE_CROSS_KIND_COLLISION_CLEARED', $collidingAdm);
                } elseif (($sbteCounts[$sbteNorm] ?? 0) > 1) {
                    $addCleared($admLabel, 'sbte_number', 'sbte_duplicate_in_source_cleared');
                } elseif (isset($existingIdentifiers[$sbteNorm])) {
                    $addCleared($admLabel, 'sbte_number', 'sbte_duplicate_in_tenant_cleared');
                } else {
                    $hasSbte = true;
                    $resolvedSbte = $sbteRaw;
                }
            }

            $emailRaw = trim((string) ($row['email'] ?? ''));
            $resolvedEmail = null;
            $hasEmail = false;
            if ($emailRaw !== '') {
                if ($this->formatter->isSyntheticEmail($emailRaw)) {
                    $addWarning('synthetic_email_dropped');
                } else {
                    $emailNorm = $this->normaliseIdentifier($emailRaw);
                    $survivingSbteCollision = isset($sbteOwners[$emailNorm])
                        && ! isset($admOwners[$emailNorm])
                        && ! isset($regOwners[$emailNorm])
                        && ($sbteCounts[$emailNorm] ?? 0) === 1
                        && ! isset($existingIdentifiers[$emailNorm]);

                    if (isset($admOwners[$emailNorm]) || isset($regOwners[$emailNorm]) || $survivingSbteCollision) {
                        $collidingAdm = $admOwners[$emailNorm] ?? $regOwners[$emailNorm] ?? $sbteOwners[$emailNorm];
                        $addCleared($admLabel, 'email', 'EMAIL_CROSS_KIND_COLLISION_CLEARED', $collidingAdm);
                    } elseif (($emailCounts[$emailNorm] ?? 0) > 1) {
                        $addCleared($admLabel, 'email', 'email_collision_in_source_cleared');
                    } elseif (isset($existingIdentifiers[$emailNorm])) {
                        $addCleared($admLabel, 'email', 'email_collision_in_tenant_cleared');
                    } else {
                        $hasEmail = true;
                        $resolvedEmail = $emailRaw;
                    }
                }
            }

            $batchMeta = $resolvedClassrooms[$classroomId];
            $roll = $this->parsePositiveInt($row['roll_no'] ?? null);
            $resolvedRoll = $roll;
            if ($roll !== null) {
                $rollKey = $batchMeta['batch_id'].'|'.$roll;
                if (($rollCountsByBatch[$rollKey] ?? 0) > 1) {
                    $addCleared($admLabel, 'roll_number', 'roll_number_collision_in_source_cleared');
                    $resolvedRoll = null;
                } elseif (isset($existingRollByBatch[$rollKey])) {
                    $addCleared($admLabel, 'roll_number', 'roll_number_collision_in_tenant_cleared');
                    $resolvedRoll = null;
                }
            }

            $phoneRes = $this->formatter->normalisePhone(
                isset($row['phone']) ? (string) $row['phone'] : null,
                'phone',
            );
            if ($phoneRes['warning'] !== null) {
                if ($phoneRes['value'] === null) {
                    $addCleared($admLabel, 'phone', 'phone_malformed_cleared');
                } else {
                    $addWarning('phone_normalised');
                }
            }

            $guardianPhoneRes = $this->formatter->normalisePhone(
                isset($row['guardian_mobile']) ? (string) $row['guardian_mobile'] : null,
                'guardian_mobile',
            );
            if ($guardianPhoneRes['warning'] !== null) {
                if ($guardianPhoneRes['value'] === null) {
                    $addCleared($admLabel, 'guardian_mobile', 'guardian_mobile_malformed_cleared');
                } else {
                    $addWarning('guardian_mobile_normalised');
                }
            }

            $dobInvalid = $this->hasInvalidDate($row['date_of_birth'] ?? null);
            if ($dobInvalid) {
                $addCleared($admLabel, 'date_of_birth', 'invalid_date_of_birth_cleared');
            }
            $dojInvalid = $this->hasInvalidDate($row['date_of_joining'] ?? null);
            if ($dojInvalid) {
                $addCleared($admLabel, 'date_of_joining', 'invalid_date_of_joining_cleared');
            }

            $rowSemester = $this->parsePositiveInt($row['semester'] ?? null);
            if ($rowSemester !== null && $rowSemester !== $batchMeta['current_semester']) {
                $semesterDriftRows[] = [
                    'admission_number' => $admLabel,
                    'reason_code' => 'SEMESTER_DRIFT',
                ];
                $addWarning('SEMESTER_DRIFT');
            }

            $statusReason = null;
            if ($statusRaw === 'pending') {
                $addWarning('legacy_pending_mapped_to_suspended');
                $statusReason = 'Legacy status Pending';
            } elseif ($statusRaw === 'suspended') {
                $statusReason = 'Legacy status Suspended';
            }

            $wouldCreate++;
            $branch = $batchMeta['department_code'];
            $byBranch[$branch] = ($byBranch[$branch] ?? 0) + 1;
            $byClassroom[$classroomId] = ($byClassroom[$classroomId] ?? 0) + 1;
            $byBatch[$batchMeta['batch_id']] = ($byBatch[$batchMeta['batch_id']] ?? 0) + 1;
            $byStatus[$mappedStatus]++;
            $byAdmissionType[$admissionType]++;

            $identifierCounts['admission_number']++;
            $identifierCounts['registration_number']++;
            if ($hasSbte) {
                $identifierCounts['sbte_number']++;
            }
            if ($hasEmail) {
                $identifierCounts['email']++;
            }

            $quotaRaw = trim((string) ($row['quota'] ?? ''));
            $guardianNameRaw = trim((string) ($row['guardian_name'] ?? ''));
            $guardianRelRaw = trim((string) ($row['guardian_relationship'] ?? ''));
            $admYear = $this->parsePositiveInt($row['admission_year'] ?? null) ?? $batchMeta['start_year'];

            $creatableRows[] = [
                'classroom_id' => $classroomId,
                'batch_id' => $batchMeta['batch_id'],
                'department_id' => $batchMeta['department_id'],
                'department_code' => $branch,
                'name' => $nameRaw,
                'email' => $resolvedEmail,
                'admission_number' => $admRaw,
                'registration_number' => $regRaw,
                'sbte_number' => $resolvedSbte,
                'admission_year' => $admYear,
                'admission_type' => $admissionType,
                'quota' => $quotaRaw !== '' ? $quotaRaw : null,
                'roll_number' => $resolvedRoll,
                'phone' => $phoneRes['value'],
                'date_of_birth' => $dobInvalid ? null : $this->normaliseDate($row['date_of_birth'] ?? null),
                'date_of_joining' => $dojInvalid ? null : $this->normaliseDate($row['date_of_joining'] ?? null),
                'guardian_name' => $guardianNameRaw !== '' ? mb_substr($guardianNameRaw, 0, 120) : null,
                'guardian_relationship' => $guardianRelRaw !== '' ? mb_substr($guardianRelRaw, 0, 50) : null,
                'guardian_mobile' => $guardianPhoneRes['value'],
                'status' => $mappedStatus,
                'status_reason' => $statusReason,
            ];
        }

        ksort($byBranch);
        ksort($byClassroom);
        ksort($byBatch);
        ksort($warningsSummary);

        return [
            'ok' => true,
            'preflight' => [
                'ok' => true,
                'errors' => [],
                'checked_branches' => self::REQUIRED_BRANCHES,
                'mapped_classrooms' => count($classroomMap),
            ],
            'report' => [
                'mode' => 'dry_run',
                'summary' => [
                    'total_source_rows' => count($sourceRows),
                    'would_create' => $wouldCreate,
                    'would_skip_existing' => $wouldSkipExisting,
                    'quarantined' => count($quarantinedRows),
                    'warnings_count' => array_sum($warningsSummary),
                    'cleared_fields_count' => count($clearedFieldRows),
                ],
                'by_branch' => $byBranch,
                'by_classroom' => $byClassroom,
                'by_batch' => $byBatch,
                'by_status' => $byStatus,
                'by_admission_type' => $byAdmissionType,
                'identifiers' => $identifierCounts,
                'warnings_summary' => $warningsSummary,
                'semester_drift_rows' => $semesterDriftRows,
                'quarantined_rows' => $quarantinedRows,
                'cleared_field_rows' => $clearedFieldRows,
            ],
            'resolved_classrooms' => $resolvedClassrooms,
            'creatable_rows' => $creatableRows,
        ];
    }

    /**
     * @param  array<string, array{department_code: string, start_year: int, expected_semester: int}>  $classroomMap
     * @return array{
     *     ok: bool,
     *     errors: list<string>,
     *     resolved_classrooms: array<string, array{batch_id: string, department_code: string, start_year: int, current_semester: int}>
     * }
     */
    private function runPreflight(PDO $sourcePdo, array $classroomMap): array
    {
        $errors = [];

        $existingDepartments = array_flip($this->batchLookup->listDepartmentCodes());
        foreach (self::REQUIRED_BRANCHES as $branchCode) {
            if (! isset($existingDepartments[$branchCode])) {
                $errors[] = sprintf('Missing required department code [%s] in target tenant.', $branchCode);
            }
        }

        $sourceClassrooms = $this->fetchDistinctSourceClassrooms($sourcePdo);
        foreach ($sourceClassrooms as $classroomId) {
            if (! isset($classroomMap[$classroomId])) {
                $errors[] = sprintf('Unmapped legacy classroom_id [%s] present in source students table.', $classroomId);
            }
        }

        $legacyClassSemesters = $this->fetchLegacyClassroomSemesters($sourcePdo);
        $resolvedClassrooms = [];

        foreach ($classroomMap as $classroomId => $spec) {
            $deptCode = strtoupper(trim($spec['department_code']));
            $startYear = (int) $spec['start_year'];
            $expectedSemester = (int) $spec['expected_semester'];

            if (isset($legacyClassSemesters[$classroomId]) && $legacyClassSemesters[$classroomId] !== $expectedSemester) {
                $errors[] = sprintf(
                    'Legacy classroom [%s] has current_semester=%d in source table, expected %d.',
                    $classroomId,
                    $legacyClassSemesters[$classroomId],
                    $expectedSemester,
                );
            }

            $matches = $this->batchLookup->findBatchesByDepartmentAndStartYear($deptCode, $startYear);
            if ($matches === []) {
                if (in_array($classroomId, $sourceClassrooms, true)) {
                    $errors[] = sprintf(
                        'No active tenant batch found for classroom [%s] (%s %d).',
                        $classroomId,
                        $deptCode,
                        $startYear,
                    );
                }

                continue;
            }

            if (count($matches) > 1) {
                $errors[] = sprintf(
                    'Ambiguous tenant batch match (%d batches) for classroom [%s] (%s %d).',
                    count($matches),
                    $classroomId,
                    $deptCode,
                    $startYear,
                );

                continue;
            }

            $batch = $matches[0];
            if ($batch['current_semester'] !== $expectedSemester) {
                $errors[] = sprintf(
                    'Semester mismatch for classroom [%s]: tenant batch [%s] is at semester %d, expected %d.',
                    $classroomId,
                    $batch['id'],
                    $batch['current_semester'],
                    $expectedSemester,
                );

                continue;
            }

            $resolvedClassrooms[$classroomId] = [
                'batch_id' => $batch['id'],
                'department_id' => $batch['department_id'],
                'department_code' => $batch['department_code'],
                'start_year' => $batch['start_year'],
                'current_semester' => $batch['current_semester'],
            ];
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'resolved_classrooms' => $resolvedClassrooms,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSourceStudents(PDO $sourcePdo): array
    {
        $stmt = $sourcePdo->query(
            'SELECT reg_no, adm_no, name, email, phone, branch, admission_year, date_of_joining, '
            .'admission_type, quota, roll_no, date_of_birth, classroom_id, semester, status, sbte_reg_no, '
            .'guardian_name, guardian_address, guardian_relationship, guardian_mobile '
            .'FROM students ORDER BY adm_no ASC, reg_no ASC'
        );

        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function fetchDistinctSourceClassrooms(PDO $sourcePdo): array
    {
        $stmt = $sourcePdo->query(
            "SELECT DISTINCT classroom_id FROM students WHERE classroom_id IS NOT NULL AND TRIM(classroom_id) <> '' ORDER BY classroom_id ASC"
        );

        if ($stmt === false) {
            return [];
        }

        /** @var list<string> $values */
        $values = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn (string $v): string => trim($v), $values);
    }

    /**
     * @return array<string, int>
     */
    private function fetchLegacyClassroomSemesters(PDO $sourcePdo): array
    {
        $semesters = [];

        foreach (['class_management', 'r26_class_management'] as $table) {
            $existsStmt = $sourcePdo->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            if ($existsStmt === false || ! $existsStmt->execute([$table])) {
                continue;
            }
            if ((int) $existsStmt->fetchColumn() === 0) {
                continue;
            }

            $stmt = $sourcePdo->query("SELECT classroom_id, current_semester FROM `{$table}`");
            if ($stmt === false) {
                continue;
            }
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = trim((string) ($row['classroom_id'] ?? ''));
                if ($id !== '') {
                    $semesters[$id] = (int) ($row['current_semester'] ?? 0);
                }
            }
        }

        return $semesters;
    }

    private function normaliseIdentifier(string $value): string
    {
        return strtolower(trim($value));
    }

    private function parsePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $int = filter_var($value, FILTER_VALIDATE_INT);
        if ($int === false || $int <= 0) {
            return null;
        }

        return $int;
    }

    private function hasInvalidDate(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        $raw = trim((string) $value);
        if ($raw === '' || $raw === '0000-00-00') {
            return false;
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        return $dt === false || $dt->format('Y-m-d') !== $raw;
    }

    private function normaliseDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $raw = trim((string) $value);
        if ($raw === '' || $raw === '0000-00-00') {
            return null;
        }

        return $raw;
    }
}
