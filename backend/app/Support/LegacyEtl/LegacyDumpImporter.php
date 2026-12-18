<?php

declare(strict_types=1);

namespace App\Support\LegacyEtl;

use App\Core\Audit\AuditContext;
use App\Core\Audit\Savepoint;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Config-driven, idempotent 3-wave ETL importer for legacy MariaDB `.sql` dumps.
 *
 * Works against any tenant hierarchy configured via a Mapping Profile JSON
 * (no institution names, branch codes, or Carmel-specific rules hardcoded).
 */
final class LegacyDumpImporter
{
    private const int QUARANTINE_SAMPLE_LIMIT = 50;

    /** @var array<string, string> */
    private array $idMap = [];

    /** @var array<string, array{source_rows: int, created: int, skipped_existing: int, quarantined: int}> */
    private array $stats = [];

    /** @var array<string, list<array{legacy_key: string, reason: string}>> */
    private array $quarantineSamples = [];

    /** @var array<string, object{id: string, scope_label: string, stream_scope_label: string, stream_code: string}> */
    private array $departmentsByCode = [];

    /** @var array<string, string> */
    private array $departmentPrimaryProgramId = [];

    /** @var array<string, string> */
    private array $programScopeLabels = [];

    /** @var array<string, array<int, string>> */
    private array $governanceByHomeDept = [];

    /** @var array<string, string> */
    private array $regulationsByCode = [];

    /** @var array<string, string> */
    private array $academicYearsByLabel = [];

    /** @var array<string, object{id: string, is_singleton: bool, scope_type: string}> */
    private array $rolesByKey = [];

    /** @var array<string, string> */
    private array $staffUserIdByMobile = [];

    /** @var array<string, string> */
    private array $studentIdByRegNo = [];

    /** @var array<string, string> */
    private array $studentBatchByStudentId = [];

    /** @var array<string, array{batch_id: string, course_id: string, regulation_id: string}> */
    private array $offeringMetaById = [];

    /** @var array<string, string> */
    private array $offeringByBatchCode = [];

    /** @var array<string, string> */
    private array $schemeByRegAndType = [];

    /** @var array<string, string> */
    private array $componentBySchemeId = [];

    /** @var array<string, string> */
    private array $assessmentItemByOfferingCategory = [];

    /** @var array<string, string> */
    private array $sessionByOfferingDate = [];

    /** @var array<string, int> */
    private array $batchSemesterByBatchId = [];

    /** @var array<string, bool> */
    private array $seenAttendanceRecordKeys = [];

    /** @var array<string, bool> */
    private array $seenScoreKeys = [];

    /** @var array<string, bool> */
    private array $seenCiaKeys = [];

    private string $institutionScopeLabel = 'i_tenant';

    private ?string $defaultAcademicYearId = null;

    private ?string $defaultRegulationId = null;

    private ?string $defaultDepartmentCode = null;

    private ?string $fallbackActorUserId = null;

    private ?string $fallbackComponentId = null;

    private ?string $activeRunId = null;

    private string $lastRowError = '';

    /** @var array<string, mixed> */
    private array $mapping = [];

    private bool $commit = false;

    public function __construct(
        private readonly SqlDumpReader $reader,
        private readonly AuditContext $auditContext,
    ) {}

    /**
     * Execute pre-flight checks and either dry-run or commit the ETL import.
     *
     * @param  array<string, mixed>  $mapping
     * @param  list<string>  $waves
     * @return array{
     *     ok: bool,
     *     errors: list<string>,
     *     mode: string,
     *     etl_run_id: string|null,
     *     stats: array<string, array{source_rows: int, created: int, skipped_existing: int, quarantined: int}>,
     *     quarantine_samples: array<string, list<array{legacy_key: string, reason: string}>>
     * }
     */
    public function execute(
        string $filePath,
        array $mapping,
        bool $commit = false,
        array $waves = ['wave1', 'wave2', 'wave3'],
    ): array {
        $this->resetState();
        $this->mapping = $mapping;
        $this->commit = $commit;

        $preflightErrors = $this->preflight($filePath);
        if ($preflightErrors !== []) {
            return [
                'ok' => false,
                'errors' => $preflightErrors,
                'mode' => $commit ? 'commit' : 'dry_run',
                'etl_run_id' => null,
                'stats' => [],
                'quarantine_samples' => [],
            ];
        }

        $this->loadExistingMappings();

        $tables = $this->reader->listTables($filePath);
        $hasWave1 = in_array('wave1', $waves, true);
        $hasWave2 = in_array('wave2', $waves, true);
        $hasWave3 = in_array('wave3', $waves, true);

        if ($this->commit) {
            $runId = (string) Str::ulid();
            $this->activeRunId = $runId;
            $this->auditContext->populate(
                actorUserId: null,
                impersonatorUserId: null,
                requestId: $runId,
                source: 'console:etl:legacy-import',
            );

            DB::connection('tenant')->transaction(function () use ($runId): void {
                DB::connection('tenant')->table('etl_runs')->insert([
                    'id' => $runId,
                    'kind' => 'legacy_full',
                    'source_tag' => 'console:etl:legacy-import',
                    'status' => 'running',
                    'total_source_rows' => 0,
                    'created_count' => 0,
                    'skipped_existing_count' => 0,
                    'quarantined_count' => 0,
                    'failed_count' => 0,
                    'cleared_fields_count' => 0,
                    'started_at' => Carbon::now(),
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
            });
        }

        try {
            if ($hasWave1) {
                $this->importBatches($filePath, $tables);
                $this->importStaff($filePath, $tables);
                $this->importStudents($filePath, $tables);
            }

            if ($hasWave2) {
                $this->importCourses($filePath, $tables);
                $this->importCourseOfferings($filePath, $tables);
                $this->importCourseAssignments($filePath, $tables);
            }

            if ($hasWave3) {
                $this->importAttendanceSessions($filePath, $tables);
                $this->importAttendanceRecords($filePath, $tables);
                $this->importSpecialAttendances($filePath, $tables);
                $this->importAcademicMarks($filePath, $tables);
                $this->importR26TheoryEvaluations($filePath, $tables);
                $this->importR26PracticumSeries($filePath, $tables);
                $this->importMentoringDiaries($filePath, $tables);
                $this->importStaffLeaveRequests($filePath, $tables);
                $this->importSystemSettings($filePath, $tables);
            }

            if ($this->commit && $this->activeRunId !== null) {
                $totals = $this->computeAggregateTotals();
                $summaryJson = json_encode([
                    'stats' => $this->stats,
                    'quarantine_samples' => $this->quarantineSamples,
                ]);
                DB::connection('tenant')->transaction(function () use ($totals, $summaryJson): void {
                    DB::connection('tenant')->table('etl_runs')
                        ->where('id', $this->activeRunId)
                        ->update([
                            'status' => 'completed',
                            'total_source_rows' => $totals['source_rows'],
                            'created_count' => $totals['created'],
                            'skipped_existing_count' => $totals['skipped_existing'],
                            'quarantined_count' => $totals['quarantined'],
                            'summary' => $summaryJson,
                            'completed_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                });
            }
        } catch (Throwable $e) {
            if ($this->commit && $this->activeRunId !== null) {
                try {
                    DB::connection('tenant')->transaction(function () use ($e): void {
                        DB::connection('tenant')->table('etl_runs')
                            ->where('id', $this->activeRunId)
                            ->update([
                                'status' => 'failed',
                                'summary' => json_encode(['error' => $e->getMessage()]),
                                'completed_at' => Carbon::now(),
                                'updated_at' => Carbon::now(),
                            ]);
                    });
                } catch (Throwable) {
                    // Preserve original exception below.
                }
            }

            throw $e;
        } finally {
            if ($this->commit) {
                $this->auditContext->forget();
            }
        }

        return [
            'ok' => true,
            'errors' => [],
            'mode' => $commit ? 'commit' : 'dry_run',
            'etl_run_id' => $this->activeRunId,
            'stats' => $this->stats,
            'quarantine_samples' => $this->quarantineSamples,
        ];
    }

    /**
     * Restore original legacy bcrypt passwords from the SQL dump for imported users.
     *
     * @return array{ok: bool, errors: list<string>, updated_staff: int, updated_students: int, skipped: int}
     */
    public function syncPasswords(string $filePath): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return [
                'ok' => false,
                'errors' => [sprintf('SQL dump file [%s] not found or unreadable.', $filePath)],
                'updated_staff' => 0,
                'updated_students' => 0,
                'skipped' => 0,
            ];
        }

        $schema = Schema::connection('tenant');
        if (! $schema->hasTable('users') || ! $schema->hasTable('etl_id_mappings')) {
            return [
                'ok' => false,
                'errors' => ['Tenant database is missing users or etl_id_mappings table.'],
                'updated_staff' => 0,
                'updated_students' => 0,
                'skipped' => 0,
            ];
        }

        $runId = (string) Str::ulid();
        $this->auditContext->populate(
            actorUserId: null,
            impersonatorUserId: null,
            requestId: $runId,
            source: 'console:etl:legacy-sync-passwords',
        );

        $updatedStaff = 0;
        $updatedStudents = 0;
        $skipped = 0;

        try {
            $tables = $this->reader->listTables($filePath);
            $db = DB::connection('tenant');

            $staffMap = [];
            foreach ($db->table('etl_id_mappings')->where('entity_type', 'staff')->select('legacy_key', 'target_ulid')->get() as $m) {
                $staffMap[(string) $m->legacy_key] = (string) $m->target_ulid;
            }
            $mobileToUser = [];
            foreach ($db->table('users')->where('type', 'staff')->whereNotNull('mobile')->select('id', 'mobile')->get() as $u) {
                $mobileToUser[(string) $u->mobile] = (string) $u->id;
            }

            /** @var list<array{id: string, password: string}> $updates */
            $updates = [];

            if (isset($tables['staff_profiles'])) {
                foreach ($this->reader->streamTable($filePath, 'staff_profiles') as $row) {
                    $rawPassword = $this->cleanString($row['password'] ?? null);
                    if ($rawPassword === null || ! str_starts_with($rawPassword, '$2')) {
                        $skipped++;

                        continue;
                    }

                    $mobile = $this->normalizeMobile($row['mobile_no'] ?? null);
                    $email = $this->cleanLower($row['email'] ?? null);
                    $legacyKey = $mobile ?? $email ?? '';
                    $userId = ($legacyKey !== '' ? ($staffMap[$legacyKey] ?? null) : null)
                        ?? ($mobile !== null ? ($mobileToUser[$mobile] ?? null) : null)
                        ?? $this->findExistingUserId($email, $mobile, null);

                    if ($userId === null) {
                        $skipped++;

                        continue;
                    }

                    $updates[] = ['id' => $userId, 'password' => $rawPassword];
                    $updatedStaff++;

                    if (count($updates) >= 200) {
                        $this->flushPasswordUpdates($updates);
                        $updates = [];
                    }
                }
            }

            if ($updates !== []) {
                $this->flushPasswordUpdates($updates);
                $updates = [];
            }

            $studentRegToUser = [];
            if ($schema->hasTable('students')) {
                foreach ($db->table('students')->select('registration_number', 'user_id')->get() as $st) {
                    $studentRegToUser[strtoupper((string) $st->registration_number)] = (string) $st->user_id;
                }
            }

            if (isset($tables['students'])) {
                foreach ($this->reader->streamTable($filePath, 'students') as $row) {
                    $rawPassword = $this->cleanString($row['password'] ?? null);
                    if ($rawPassword === null || ! str_starts_with($rawPassword, '$2')) {
                        $skipped++;

                        continue;
                    }

                    $regNo = $this->cleanString($row['reg_no'] ?? null) ?? $this->cleanString($row['adm_no'] ?? null);
                    $userId = $regNo !== null ? ($studentRegToUser[strtoupper($regNo)] ?? null) : null;
                    if ($userId === null) {
                        $skipped++;

                        continue;
                    }

                    $updates[] = ['id' => $userId, 'password' => $rawPassword];
                    $updatedStudents++;

                    if (count($updates) >= 200) {
                        $this->flushPasswordUpdates($updates);
                        $updates = [];
                    }
                }
            }

            if ($updates !== []) {
                $this->flushPasswordUpdates($updates);
            }
        } finally {
            $this->auditContext->forget();
        }

        return [
            'ok' => true,
            'errors' => [],
            'updated_staff' => $updatedStaff,
            'updated_students' => $updatedStudents,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  list<array{id: string, password: string}>  $updates
     */
    private function flushPasswordUpdates(array $updates): void
    {
        $db = DB::connection('tenant');
        $now = Carbon::now();
        $db->transaction(function () use ($db, $updates, $now): void {
            foreach ($updates as $item) {
                $db->table('users')
                    ->where('id', $item['id'])
                    ->update([
                        'password' => $item['password'],
                        'must_change_password' => $db->raw('false'),
                        'updated_at' => $now,
                    ]);
            }
        });
    }

    private function resetState(): void
    {
        $this->idMap = [];
        $this->stats = [];
        $this->quarantineSamples = [];
        $this->departmentsByCode = [];
        $this->departmentPrimaryProgramId = [];
        $this->programScopeLabels = [];
        $this->governanceByHomeDept = [];
        $this->regulationsByCode = [];
        $this->academicYearsByLabel = [];
        $this->rolesByKey = [];
        $this->staffUserIdByMobile = [];
        $this->studentIdByRegNo = [];
        $this->studentBatchByStudentId = [];
        $this->offeringMetaById = [];
        $this->offeringByBatchCode = [];
        $this->schemeByRegAndType = [];
        $this->componentBySchemeId = [];
        $this->assessmentItemByOfferingCategory = [];
        $this->sessionByOfferingDate = [];
        $this->batchSemesterByBatchId = [];
        $this->seenAttendanceRecordKeys = [];
        $this->seenScoreKeys = [];
        $this->seenCiaKeys = [];
        $this->defaultAcademicYearId = null;
        $this->defaultRegulationId = null;
        $this->defaultDepartmentCode = null;
        $this->fallbackActorUserId = null;
        $this->fallbackComponentId = null;
        $this->activeRunId = null;
        $this->lastRowError = '';
    }

    /**
     * @return list<string>
     */
    private function preflight(string $filePath): array
    {
        $errors = [];

        if (! is_file($filePath) || ! is_readable($filePath)) {
            $errors[] = sprintf('SQL dump file [%s] not found or unreadable.', $filePath);

            return $errors;
        }

        $schema = Schema::connection('tenant');
        if (! $schema->hasTable('etl_id_mappings') || ! $schema->hasTable('etl_runs')) {
            $errors[] = 'Tenant database is missing etl_runs or etl_id_mappings table. Run tenant migrations first.';

            return $errors;
        }

        $db = DB::connection('tenant');

        $inst = $db->table('institution')->first();
        if ($inst === null) {
            $errors[] = 'Target tenant has no institution root row.';

            return $errors;
        }
        $this->institutionScopeLabel = (string) $inst->scope_label;

        $depts = $db->table('departments')
            ->join('streams', 'departments.stream_id', '=', 'streams.id')
            ->select(
                'departments.id',
                'departments.code',
                'departments.scope_label',
                'streams.scope_label as stream_scope_label',
                'streams.code as stream_code'
            )
            ->get();

        foreach ($depts as $dept) {
            $code = strtoupper((string) $dept->code);
            $this->departmentsByCode[$code] = (object) [
                'id' => (string) $dept->id,
                'scope_label' => (string) $dept->scope_label,
                'stream_scope_label' => (string) $dept->stream_scope_label,
                'stream_code' => strtoupper((string) $dept->stream_code),
            ];
        }

        if ($this->departmentsByCode === []) {
            $errors[] = 'Target tenant has zero departments.';
        }

        $programs = $db->table('programs')->select('id', 'department_id', 'scope_label')->get();
        foreach ($programs as $prog) {
            $deptId = (string) $prog->department_id;
            $progId = (string) $prog->id;
            $this->programScopeLabels[$progId] = (string) $prog->scope_label;
            if (! isset($this->departmentPrimaryProgramId[$deptId])) {
                $this->departmentPrimaryProgramId[$deptId] = $progId;
            }
        }

        $govRows = $db->table('department_semester_governance')->get();
        foreach ($govRows as $gov) {
            $homeId = (string) $gov->home_department_id;
            $manId = (string) $gov->managing_department_id;
            for ($sem = (int) $gov->semester_from; $sem <= (int) $gov->semester_to; $sem++) {
                $this->governanceByHomeDept[$homeId][$sem] = $manId;
            }
        }

        $regs = $db->table('regulations')->select('id', 'code')->get();
        foreach ($regs as $reg) {
            $code = strtoupper((string) $reg->code);
            $this->regulationsByCode[$code] = (string) $reg->id;
            if ($this->defaultRegulationId === null) {
                $this->defaultRegulationId = (string) $reg->id;
            }
        }
        if ($this->defaultRegulationId === null) {
            $errors[] = 'Target tenant has zero regulations.';
        }

        $ays = $db->table('academic_years')->select('id', 'label', 'is_current')->orderByDesc('start_date')->get();
        $defaultAyLabel = $this->cleanString($this->mapping['options']['default_academic_year_label'] ?? null);
        foreach ($ays as $ay) {
            $label = (string) $ay->label;
            $this->academicYearsByLabel[$label] = (string) $ay->id;
            if ($defaultAyLabel !== null && $label === $defaultAyLabel) {
                $this->defaultAcademicYearId = (string) $ay->id;
            } elseif ($this->defaultAcademicYearId === null && (bool) $ay->is_current) {
                $this->defaultAcademicYearId = (string) $ay->id;
            }
        }
        if ($this->defaultAcademicYearId === null) {
            $firstAy = $ays->first();
            if ($firstAy !== null) {
                $this->defaultAcademicYearId = (string) $firstAy->id;
            }
        }
        if ($this->defaultAcademicYearId === null) {
            $errors[] = 'Target tenant has zero academic_years.';
        }

        $roles = $db->table('roles')->select('id', 'key', 'is_singleton', 'scope_type')->get();
        foreach ($roles as $role) {
            $this->rolesByKey[(string) $role->key] = (object) [
                'id' => (string) $role->id,
                'is_singleton' => (bool) $role->is_singleton,
                'scope_type' => (string) $role->scope_type,
            ];
        }
        if ($this->rolesByKey === []) {
            $errors[] = 'Target tenant has zero roles (seed RbacBaselineSeeder first).';
        }

        $rawDefaultDept = $this->cleanString($this->mapping['options']['default_department_code'] ?? null);
        if ($rawDefaultDept !== null && isset($this->departmentsByCode[strtoupper($rawDefaultDept)])) {
            $this->defaultDepartmentCode = strtoupper($rawDefaultDept);
        }

        if ($schema->hasTable('assessment_schemes')) {
            $schemes = $db->table('assessment_schemes')->select('id', 'regulation_id', 'course_type')->get();
            foreach ($schemes as $s) {
                $this->schemeByRegAndType[$s->regulation_id.'|'.$s->course_type] = (string) $s->id;
            }
        }

        if ($schema->hasTable('assessment_components')) {
            $comps = $db->table('assessment_components')->select('id', 'assessment_scheme_id')->orderBy('sort_order')->get();
            foreach ($comps as $c) {
                if (! isset($this->componentBySchemeId[(string) $c->assessment_scheme_id])) {
                    $this->componentBySchemeId[(string) $c->assessment_scheme_id] = (string) $c->id;
                }
                if ($this->fallbackComponentId === null) {
                    $this->fallbackComponentId = (string) $c->id;
                }
            }
        }

        $existingUser = $db->table('users')->where('type', 'staff')->value('id');
        if (is_string($existingUser)) {
            $this->fallbackActorUserId = $existingUser;
        }

        // Preload existing users/students lookups for Wave 2 & Wave 3 even if Wave 1 is skipped.
        $staffRows = $db->table('users')->where('type', 'staff')->whereNotNull('mobile')->select('id', 'mobile')->get();
        foreach ($staffRows as $sr) {
            $this->staffUserIdByMobile[(string) $sr->mobile] = (string) $sr->id;
        }

        if ($schema->hasTable('students')) {
            $studentRows = $db->table('students')->select('id', 'registration_number')->get();
            foreach ($studentRows as $st) {
                $this->studentIdByRegNo[strtoupper((string) $st->registration_number)] = (string) $st->id;
            }
        }

        if ($schema->hasTable('batch_enrollments')) {
            $enrollments = $db->table('batch_enrollments')
                ->whereRaw('is_active IS TRUE')
                ->select('student_id', 'batch_id')
                ->get();
            foreach ($enrollments as $enr) {
                $this->studentBatchByStudentId[(string) $enr->student_id] = (string) $enr->batch_id;
            }
        }

        if ($schema->hasTable('batches')) {
            $batches = $db->table('batches')->select('id', 'current_semester')->get();
            foreach ($batches as $b) {
                $this->batchSemesterByBatchId[(string) $b->id] = max(1, min(6, (int) $b->current_semester));
            }
        }

        if ($schema->hasTable('attendance_records')) {
            $attRows = $db->table('attendance_records')->select('attendance_session_id', 'student_id')->get();
            foreach ($attRows as $ar) {
                $this->seenAttendanceRecordKeys[$ar->attendance_session_id.'|'.$ar->student_id] = true;
            }
        }

        if ($schema->hasTable('assessment_scores')) {
            $scoreRows = $db->table('assessment_scores')->select('assessment_item_id', 'student_id')->get();
            foreach ($scoreRows as $sr) {
                $this->seenScoreKeys[$sr->assessment_item_id.'|'.$sr->student_id] = true;
            }
        }

        if ($schema->hasTable('cia_summaries')) {
            $ciaRows = $db->table('cia_summaries')->select('course_offering_id', 'student_id')->get();
            foreach ($ciaRows as $cr) {
                $this->seenCiaKeys[$cr->course_offering_id.'|'.$cr->student_id] = true;
            }
        }

        if ($schema->hasTable('assessment_items')) {
            $itemRows = $db->table('assessment_items')->select('id', 'course_offering_id', 'title')->get();
            foreach ($itemRows as $ir) {
                $this->assessmentItemByOfferingCategory[$ir->course_offering_id.'|'.$ir->title] = (string) $ir->id;
            }
        }

        if ($schema->hasTable('course_offerings') && $schema->hasTable('courses')) {
            $offeringRows = $db->table('course_offerings')
                ->join('courses', 'course_offerings.course_id', '=', 'courses.id')
                ->select(
                    'course_offerings.id',
                    'course_offerings.batch_id',
                    'course_offerings.course_id',
                    'courses.regulation_id',
                    'courses.code'
                )
                ->get();
            foreach ($offeringRows as $or) {
                $oid = (string) $or->id;
                $this->offeringMetaById[$oid] = [
                    'batch_id' => (string) $or->batch_id,
                    'course_id' => (string) $or->course_id,
                    'regulation_id' => (string) $or->regulation_id,
                ];
                $this->offeringByBatchCode[$or->batch_id.'|'.strtoupper((string) $or->code)] = $oid;
            }
        }

        if ($schema->hasTable('attendance_sessions')) {
            $sessRows = $db->table('attendance_sessions')->select('id', 'course_offering_id', 'session_date')->get();
            foreach ($sessRows as $ss) {
                $this->sessionByOfferingDate[$ss->course_offering_id.'|'.$ss->session_date] = (string) $ss->id;
            }
        }

        return $errors;
    }

    private function loadExistingMappings(): void
    {
        $rows = DB::connection('tenant')->table('etl_id_mappings')
            ->select('entity_type', 'legacy_key', 'target_ulid')
            ->get();

        foreach ($rows as $row) {
            $this->idMap[$row->entity_type.'|'.$row->legacy_key] = (string) $row->target_ulid;
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importBatches(string $filePath, array $tables): void
    {
        $this->initEntityStat('batches');

        foreach (['class_management' => 'REV2021', 'r26_class_management' => 'REV2026'] as $table => $defaultReg) {
            if (! isset($tables[$table])) {
                continue;
            }

            foreach ($this->reader->streamTable($filePath, $table) as $row) {
                $this->incrementStat('batches', 'source_rows');
                $classroomId = $this->cleanString($row['classroom_id'] ?? null);
                if ($classroomId === null) {
                    $this->quarantine('batches', '(empty)', 'missing_classroom_id');

                    continue;
                }

                $legacyKey = $table.':'.$classroomId;
                if ($this->hasMapping('batch', $legacyKey) || $this->hasMapping('classroom', $classroomId)) {
                    $this->incrementStat('batches', 'skipped_existing');

                    continue;
                }

                $override = $this->mapping['classroom_overrides'][$classroomId] ?? null;
                $dept = $this->resolveDepartment(
                    $this->cleanString($override['department_code'] ?? $row['branch'] ?? null)
                );
                if ($dept === null) {
                    $this->quarantine('batches', $legacyKey, 'unmapped_department');

                    continue;
                }

                $programId = $this->departmentPrimaryProgramId[$dept->id] ?? null;
                if ($programId === null) {
                    $this->quarantine('batches', $legacyKey, 'department_has_no_program');

                    continue;
                }

                $semester = max(1, min(6, (int) ($row['current_semester'] ?? 1)));
                $managingDeptId = $this->governanceByHomeDept[$dept->id][$semester] ?? $dept->id;
                $managingDept = $this->findDepartmentById($managingDeptId) ?? $dept;

                $regId = $this->resolveRegulation($defaultReg);
                if ($regId === null) {
                    $this->quarantine('batches', $legacyKey, 'unmapped_regulation');

                    continue;
                }

                $ayLabel = $this->cleanString($override['academic_year'] ?? $row['batch_year'] ?? null);
                $academicYearId = ($ayLabel !== null && isset($this->academicYearsByLabel[$ayLabel]))
                    ? $this->academicYearsByLabel[$ayLabel]
                    : ($this->defaultAcademicYearId ?? '');

                $batchYearStr = $this->cleanString($row['batch_year'] ?? '') ?? date('Y');
                $batchName = $this->cleanString($override['name'] ?? null) ?? trim(sprintf('%s (%s S%d)', $classroomId, $batchYearStr, $semester));

                $db = DB::connection('tenant');
                $existingByName = $db->table('batches')
                    ->where('program_id', $programId)
                    ->where('name', $batchName)
                    ->value('id');

                if (is_string($existingByName)) {
                    $this->saveMapping('batch', $legacyKey, $existingByName);
                    $this->saveMapping('classroom', $classroomId, $existingByName);
                    $this->batchSemesterByBatchId[$existingByName] = $semester;
                    $this->incrementStat('batches', 'skipped_existing');

                    continue;
                }

                $batchId = (string) Str::ulid();
                $scopeLabel = 'b_'.strtolower($batchId);
                $progScope = $this->programScopeLabels[$programId];
                $homePath = sprintf('%s.%s.%s.%s.%s', $this->institutionScopeLabel, $dept->stream_scope_label, $dept->scope_label, $progScope, $scopeLabel);
                $managingPath = sprintf('%s.%s.%s.%s.%s', $this->institutionScopeLabel, $managingDept->stream_scope_label, $managingDept->scope_label, $progScope, $scopeLabel);

                if (! $this->commit) {
                    $this->saveMapping('batch', $legacyKey, $batchId);
                    $this->saveMapping('classroom', $classroomId, $batchId);
                    $this->batchSemesterByBatchId[$batchId] = $semester;
                    $this->incrementStat('batches', 'created');

                    continue;
                }

                $this->lastRowError = '';
                $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                    $db,
                    $batchId,
                    $programId,
                    $dept,
                    $managingDept,
                    $academicYearId,
                    $regId,
                    $batchName,
                    $semester,
                    $scopeLabel,
                    $homePath,
                    $managingPath
                ): bool {
                    $now = Carbon::now();
                    $db->table('batches')->insert([
                        'id' => $batchId,
                        'program_id' => $programId,
                        'home_department_id' => $dept->id,
                        'managing_department_id' => $managingDept->id,
                        'academic_year_id' => $academicYearId,
                        'regulation_id' => $regId,
                        'name' => mb_substr($batchName, 0, 100),
                        'entry_type' => 'regular',
                        'current_semester' => $semester,
                        'status' => 'active',
                        'scope_label' => $scopeLabel,
                        'home_path' => $homePath,
                        'managing_path' => $managingPath,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return true;
                }, fn (Throwable $e): bool => $this->captureRowError($e)));

                if ($ok) {
                    $this->saveMapping('batch', $legacyKey, $batchId);
                    $this->saveMapping('classroom', $classroomId, $batchId);
                    $this->batchSemesterByBatchId[$batchId] = $semester;
                    $this->incrementStat('batches', 'created');
                } else {
                    $this->quarantine('batches', $legacyKey, $this->lastRowFailureReason());
                }
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importStaff(string $filePath, array $tables): void
    {
        $this->initEntityStat('staff');
        if (! isset($tables['staff_profiles'])) {
            return;
        }

        $defaultPasswordHash = Hash::make((string) ($this->mapping['options']['default_password'] ?? 'ChangeMe@123!'));
        $overridePasswords = (bool) ($this->mapping['options']['override_passwords'] ?? false);
        $mustChangePassword = (bool) ($this->mapping['options']['must_change_password'] ?? true);

        foreach ($this->reader->streamTable($filePath, 'staff_profiles') as $row) {
            $this->incrementStat('staff', 'source_rows');

            $mobile = $this->normalizeMobile($row['mobile_no'] ?? null);
            $email = $this->cleanLower($row['email'] ?? null);
            $name = $this->cleanString($row['name'] ?? null) ?? 'Staff Member';
            $legacyKey = $mobile ?? $email ?? (string) ($row['id'] ?? '');

            if ($legacyKey === '' || ($mobile === null && $email === null)) {
                $this->quarantine('staff', '(no-identifier)', 'missing_mobile_and_email');

                continue;
            }

            if ($this->hasMapping('staff', $legacyKey)) {
                $this->incrementStat('staff', 'skipped_existing');

                continue;
            }

            $db = DB::connection('tenant');
            $existingUserId = $this->findExistingUserId($email, $mobile, null);
            if ($existingUserId !== null) {
                $this->saveMapping('staff', $legacyKey, $existingUserId);
                if ($mobile !== null) {
                    $this->staffUserIdByMobile[$mobile] = $existingUserId;
                }
                if ($this->fallbackActorUserId === null) {
                    $this->fallbackActorUserId = $existingUserId;
                }
                $this->incrementStat('staff', 'skipped_existing');

                continue;
            }

            $roleKey = $this->resolveRoleKey($this->cleanString($row['designation'] ?? null));
            $role = $this->rolesByKey[$roleKey] ?? $this->rolesByKey['lecturer'] ?? null;
            $dept = $this->resolveDepartment($this->cleanString($row['branch'] ?? null));

            if ($role === null) {
                $this->quarantine('staff', $legacyKey, 'missing_role_definition');

                continue;
            }

            if ($role->scope_type !== 'institution' && $dept === null) {
                $this->quarantine('staff', $legacyKey, 'unmapped_department');

                continue;
            }

            $rawPassword = $this->cleanString($row['password'] ?? null);
            $password = (! $overridePasswords && $rawPassword !== null && str_starts_with($rawPassword, '$2'))
                ? $rawPassword
                : $defaultPasswordHash;
            $status = strtolower((string) ($row['account_status'] ?? 'active')) === 'suspended' ? 'suspended' : 'active';
            $userId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('staff', $legacyKey, $userId);
                if ($mobile !== null) {
                    $this->staffUserIdByMobile[$mobile] = $userId;
                }
                if ($this->fallbackActorUserId === null) {
                    $this->fallbackActorUserId = $userId;
                }
                $this->incrementStat('staff', 'created');

                continue;
            }

            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $userId,
                $name,
                $email,
                $mobile,
                $password,
                $mustChangePassword,
                $status,
                $role,
                $dept
            ): bool {
                $now = Carbon::now();
                $db->table('users')->insert([
                    'id' => $userId,
                    'type' => 'staff',
                    'name' => mb_substr($name, 0, 255),
                    'email' => $email,
                    'mobile' => $mobile,
                    'registration_number' => null,
                    'password' => $password,
                    'must_change_password' => $mustChangePassword ? $db->raw('true') : $db->raw('false'),
                    'status' => $status,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($email !== null) {
                    $this->insertIdentifierIfAbsent($userId, 'email', $email);
                }
                if ($mobile !== null) {
                    $this->insertIdentifierIfAbsent($userId, 'mobile', $mobile);
                }

                $assignedRole = $role;
                $scopeType = $assignedRole->scope_type === 'institution' ? 'institution' : 'department';
                $scopeId = $scopeType === 'institution' ? null : $dept?->id;
                $scopeLabel = $scopeType === 'institution' ? $this->institutionScopeLabel : ($dept !== null ? $dept->scope_label : $this->institutionScopeLabel);

                // Prevent singleton GIST exclusion violations if legacy dump has multiple principals or HODs.
                if ($assignedRole->is_singleton) {
                    $singletonTaken = $db->table('role_assignments')
                        ->where('role_id', $assignedRole->id)
                        ->where('scope_label', $scopeLabel)
                        ->whereRaw('is_active IS TRUE')
                        ->exists();

                    if ($singletonTaken && isset($this->rolesByKey['lecturer']) && $dept !== null) {
                        $assignedRole = $this->rolesByKey['lecturer'];
                        $scopeType = 'department';
                        $scopeId = $dept->id;
                        $scopeLabel = $dept->scope_label;
                    }
                }

                $db->table('role_assignments')->insert([
                    'id' => (string) Str::ulid(),
                    'user_id' => $userId,
                    'role_id' => $assignedRole->id,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                    'scope_label' => $scopeLabel,
                    'is_singleton' => $assignedRole->is_singleton ? $db->raw('true') : $db->raw('false'),
                    'valid_from' => $now,
                    'valid_to' => null,
                    'is_active' => $db->raw('true'),
                    'order_record' => 'Legacy ETL Import',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('staff', $legacyKey, $userId);
                if ($mobile !== null) {
                    $this->staffUserIdByMobile[$mobile] = $userId;
                }
                if ($this->fallbackActorUserId === null) {
                    $this->fallbackActorUserId = $userId;
                }
                $this->incrementStat('staff', 'created');
            } else {
                $this->quarantine('staff', $legacyKey, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importStudents(string $filePath, array $tables): void
    {
        $this->initEntityStat('students');
        if (! isset($tables['students'])) {
            return;
        }

        $defaultPasswordHash = Hash::make((string) ($this->mapping['options']['default_password'] ?? 'ChangeMe@123!'));
        $overridePasswords = (bool) ($this->mapping['options']['override_passwords'] ?? false);
        $mustChangePassword = (bool) ($this->mapping['options']['must_change_password'] ?? true);
        $studentRole = $this->rolesByKey['student'] ?? null;

        foreach ($this->reader->streamTable($filePath, 'students') as $row) {
            $this->incrementStat('students', 'source_rows');

            $regNo = $this->cleanString($row['reg_no'] ?? null);
            $admNo = $this->cleanString($row['adm_no'] ?? null);
            $regKey = $regNo ?? $admNo;
            $admKey = $admNo ?? $regNo;

            if ($regKey === null || $admKey === null) {
                $this->quarantine('students', '(no-reg-or-adm)', 'missing_registration_and_admission_number');

                continue;
            }

            if ($this->hasMapping('student', $regKey)) {
                $this->incrementStat('students', 'skipped_existing');

                continue;
            }

            $db = DB::connection('tenant');
            $existingStudentId = $db->table('students')
                ->where('registration_number', $regKey)
                ->orWhere('admission_number', $admKey)
                ->value('id');

            if (is_string($existingStudentId)) {
                $this->saveMapping('student', $regKey, $existingStudentId);
                $this->studentIdByRegNo[strtoupper($regKey)] = $existingStudentId;
                $this->incrementStat('students', 'skipped_existing');

                continue;
            }

            $dept = $this->resolveDepartment($this->cleanString($row['branch'] ?? null));
            if ($dept === null) {
                $this->quarantine('students', $regKey, 'unmapped_department');

                continue;
            }

            $name = $this->cleanString($row['name'] ?? null) ?? 'Student';
            $email = $this->cleanLower($row['email'] ?? null);
            $mobile = $this->normalizeMobile($row['phone'] ?? null);

            if ($email !== null && $this->findExistingUserId($email, null, null) !== null) {
                $email = null; // Avoid unique identifier conflict when legacy students share an email.
            }
            if ($mobile !== null && $this->findExistingUserId(null, $mobile, null) !== null) {
                $mobile = null;
            }

            $rawPassword = $this->cleanString($row['password'] ?? null);
            $password = (! $overridePasswords && $rawPassword !== null && str_starts_with($rawPassword, '$2'))
                ? $rawPassword
                : $defaultPasswordHash;

            $classroomId = $this->cleanString($row['classroom_id'] ?? null);
            $batchId = $classroomId !== null ? $this->getMapping('classroom', $classroomId) : null;

            $admYear = (int) ($row['admission_year'] ?? date('Y'));
            if ($admYear < 1990 || $admYear > 2100) {
                $admYear = (int) date('Y');
            }

            $rawAdmType = strtolower((string) ($row['admission_type'] ?? 'regular'));
            $admType = str_contains($rawAdmType, 'let') || str_contains($rawAdmType, 'lateral') ? 'let' : 'regular';

            $sbteNo = $this->cleanString($row['sbte_reg_no'] ?? null);
            $rollNo = is_numeric($row['roll_no'] ?? null) ? (int) $row['roll_no'] : null;

            $userId = (string) Str::ulid();
            $studentId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('student', $regKey, $studentId);
                $this->studentIdByRegNo[strtoupper($regKey)] = $studentId;
                if ($batchId !== null) {
                    $this->studentBatchByStudentId[$studentId] = $batchId;
                }
                $this->incrementStat('students', 'created');

                continue;
            }

            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $userId,
                $studentId,
                $name,
                $email,
                $mobile,
                $regKey,
                $admKey,
                $sbteNo,
                $password,
                $mustChangePassword,
                $dept,
                $admYear,
                $admType,
                $row,
                $batchId,
                $rollNo,
                $studentRole
            ): bool {
                $now = Carbon::now();
                $db->table('users')->insert([
                    'id' => $userId,
                    'type' => 'student',
                    'name' => mb_substr($name, 0, 255),
                    'email' => $email,
                    'mobile' => $mobile,
                    'registration_number' => $regKey,
                    'password' => $password,
                    'must_change_password' => $mustChangePassword ? $db->raw('true') : $db->raw('false'),
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->insertIdentifierIfAbsent($userId, 'registration_number', $regKey);
                if ($admKey !== $regKey) {
                    $this->insertIdentifierIfAbsent($userId, 'admission_number', $admKey);
                }
                if ($email !== null) {
                    $this->insertIdentifierIfAbsent($userId, 'email', $email);
                }
                if ($mobile !== null) {
                    $this->insertIdentifierIfAbsent($userId, 'mobile', $mobile);
                }

                if ($studentRole !== null) {
                    $db->table('role_assignments')->insert([
                        'id' => (string) Str::ulid(),
                        'user_id' => $userId,
                        'role_id' => $studentRole->id,
                        'scope_type' => 'institution',
                        'scope_id' => null,
                        'scope_label' => $this->institutionScopeLabel,
                        'is_singleton' => $db->raw('false'),
                        'valid_from' => $now,
                        'valid_to' => null,
                        'is_active' => $db->raw('true'),
                        'order_record' => 'Legacy ETL Import',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($sbteNo !== null && $db->table('students')->where('sbte_number', $sbteNo)->exists()) {
                    $sbteNo = null;
                }

                $db->table('students')->insert([
                    'id' => $studentId,
                    'user_id' => $userId,
                    'home_department_id' => $dept->id,
                    'admission_number' => mb_substr($admKey, 0, 50),
                    'registration_number' => mb_substr($regKey, 0, 50),
                    'sbte_number' => $sbteNo !== null ? mb_substr($sbteNo, 0, 50) : null,
                    'admission_year' => $admYear,
                    'admission_type' => $admType,
                    'quota' => $this->cleanString($row['quota'] ?? null),
                    'phone' => $this->cleanString($row['phone'] ?? null),
                    'date_of_joining' => $this->parseDate($row['date_of_joining'] ?? null),
                    'date_of_birth' => $this->parseDate($row['date_of_birth'] ?? null),
                    'gender' => null,
                    'guardian_name' => $this->cleanString($row['guardian_name'] ?? null),
                    'guardian_relationship' => $this->cleanString($row['guardian_relationship'] ?? null),
                    'guardian_mobile' => $this->cleanString($row['guardian_mobile'] ?? null),
                    'etl_run_id' => $this->activeRunId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($batchId !== null) {
                    $rollTaken = $rollNo !== null && $db->table('batch_enrollments')
                        ->where('batch_id', $batchId)
                        ->where('roll_number', $rollNo)
                        ->whereRaw('is_active IS TRUE')
                        ->exists();

                    $db->table('batch_enrollments')->insert([
                        'id' => (string) Str::ulid(),
                        'student_id' => $studentId,
                        'batch_id' => $batchId,
                        'roll_number' => $rollTaken ? null : $rollNo,
                        'is_active' => $db->raw('true'),
                        'enrolled_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('student', $regKey, $studentId);
                $this->studentIdByRegNo[strtoupper($regKey)] = $studentId;
                if ($batchId !== null) {
                    $this->studentBatchByStudentId[$studentId] = $batchId;
                }
                $this->incrementStat('students', 'created');
            } else {
                $this->quarantine('students', $regKey, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importCourses(string $filePath, array $tables): void
    {
        $this->initEntityStat('courses');
        if (! isset($tables['syllabus_registry'])) {
            return;
        }

        $fallbackDept = $this->resolveDepartment(null);
        if ($fallbackDept === null) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'syllabus_registry') as $row) {
            $this->incrementStat('courses', 'source_rows');
            $code = $this->cleanString($row['subject_code'] ?? null);
            $rev = $this->cleanString($row['revision_year'] ?? null);
            if ($code === null) {
                $this->quarantine('courses', '(empty)', 'missing_subject_code');

                continue;
            }

            $regId = $this->resolveRegulation($rev);
            if ($regId === null) {
                $this->quarantine('courses', $code, 'unmapped_regulation');

                continue;
            }

            $legacyKey = $regId.':'.strtoupper($code);
            if ($this->hasMapping('course', $legacyKey)) {
                $this->incrementStat('courses', 'skipped_existing');

                continue;
            }

            $db = DB::connection('tenant');
            $existingId = $db->table('courses')
                ->where('regulation_id', $regId)
                ->where('code', mb_substr($code, 0, 32))
                ->value('id');

            if (is_string($existingId)) {
                $this->saveMapping('course', $legacyKey, $existingId);
                $this->incrementStat('courses', 'skipped_existing');

                continue;
            }

            $courseId = (string) Str::ulid();
            $name = $this->cleanString($row['subject_name'] ?? null) ?? $code;
            $credits = is_numeric($row['credits'] ?? null) ? max(0.0, (float) $row['credits']) : 3.0;

            if (! $this->commit) {
                $this->saveMapping('course', $legacyKey, $courseId);
                $this->incrementStat('courses', 'created');

                continue;
            }

            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $courseId,
                $regId,
                $fallbackDept,
                $code,
                $name,
                $credits
            ): bool {
                $now = Carbon::now();
                $db->table('courses')->insert([
                    'id' => $courseId,
                    'regulation_id' => $regId,
                    'department_id' => $fallbackDept->id,
                    'code' => mb_substr($code, 0, 32),
                    'name' => mb_substr($name, 0, 180),
                    'short_name' => mb_substr($code, 0, 40),
                    'course_type' => 'theory',
                    'semester' => 1,
                    'credits' => $credits,
                    'hours_per_week' => 4,
                    'is_active' => $db->raw('true'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('course', $legacyKey, $courseId);
                $this->incrementStat('courses', 'created');
            } else {
                $this->quarantine('courses', $legacyKey, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importCourseOfferings(string $filePath, array $tables): void
    {
        $this->initEntityStat('course_offerings');
        if (! isset($tables['batch_subjects'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'batch_subjects') as $row) {
            $this->incrementStat('course_offerings', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null);
            $classroomId = $this->cleanString($row['classroom_id'] ?? null);
            $subjectCode = $this->cleanString($row['subject_code'] ?? null);

            if ($legacyId === null || $classroomId === null || $subjectCode === null) {
                $this->quarantine('course_offerings', $legacyId ?? '(empty)', 'missing_keys');

                continue;
            }

            if ($this->hasMapping('offering', $legacyId)) {
                $this->incrementStat('course_offerings', 'skipped_existing');

                continue;
            }

            $batchId = $this->getMapping('classroom', $classroomId);
            if ($batchId === null) {
                $this->quarantine('course_offerings', $legacyId, 'unmapped_classroom: '.$classroomId);

                continue;
            }

            $db = DB::connection('tenant');
            $batchRow = $db->table('batches')->where('id', $batchId)->select('home_department_id', 'regulation_id')->first();
            $rev = $this->cleanString($row['syllabus_revision_code'] ?? null);
            $regId = $this->resolveRegulation($rev) ?? ($batchRow !== null ? (string) $batchRow->regulation_id : $this->defaultRegulationId);
            if ($regId === null) {
                $this->quarantine('course_offerings', $legacyId, 'unmapped_regulation');

                continue;
            }

            $courseKey = $regId.':'.strtoupper($subjectCode);
            $courseId = $this->getMapping('course', $courseKey);
            $courseType = $this->resolveCourseType($this->cleanString($row['subject_type'] ?? null));
            $semester = max(1, min(6, (int) ($row['semester'] ?? 1)));

            if ($courseId === null) {
                $existingCourseId = $db->table('courses')
                    ->where('regulation_id', $regId)
                    ->where('code', mb_substr($subjectCode, 0, 32))
                    ->value('id');

                if (is_string($existingCourseId)) {
                    $courseId = $existingCourseId;
                    $this->saveMapping('course', $courseKey, $courseId);
                } else {
                    $courseId = (string) Str::ulid();
                    $deptId = $batchRow !== null ? (string) $batchRow->home_department_id : (($defaultDept = $this->resolveDepartment(null)) !== null ? $defaultDept->id : '');
                    if ($this->commit && $deptId !== '') {
                        $courseName = $this->cleanString($row['subject_name'] ?? null) ?? $subjectCode;
                        $db->transaction(fn () => Savepoint::attempt(function () use (
                            $db,
                            $courseId,
                            $regId,
                            $deptId,
                            $subjectCode,
                            $courseName,
                            $courseType,
                            $semester
                        ): bool {
                            $now = Carbon::now();
                            $db->table('courses')->insert([
                                'id' => $courseId,
                                'regulation_id' => $regId,
                                'department_id' => $deptId,
                                'code' => mb_substr($subjectCode, 0, 32),
                                'name' => mb_substr($courseName, 0, 180),
                                'short_name' => mb_substr($subjectCode, 0, 40),
                                'course_type' => $courseType,
                                'semester' => $semester,
                                'credits' => 3.0,
                                'hours_per_week' => 4,
                                'is_active' => $db->raw('true'),
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);

                            return true;
                        }, false));
                    }
                    $this->saveMapping('course', $courseKey, $courseId);
                }
            }

            $ayLabel = $this->cleanString($row['academic_year'] ?? null);
            $academicYearId = ($ayLabel !== null && isset($this->academicYearsByLabel[$ayLabel]))
                ? $this->academicYearsByLabel[$ayLabel]
                : ($this->defaultAcademicYearId ?? '');

            $existingOfferingId = $db->table('course_offerings')
                ->where('batch_id', $batchId)
                ->where('course_id', $courseId)
                ->where('semester', $semester)
                ->value('id');

            if (is_string($existingOfferingId)) {
                $this->saveMapping('offering', $legacyId, $existingOfferingId);
                $this->offeringMetaById[$existingOfferingId] = [
                    'batch_id' => $batchId,
                    'course_id' => $courseId,
                    'regulation_id' => $regId,
                ];
                $this->offeringByBatchCode[$batchId.'|'.strtoupper($subjectCode)] = $existingOfferingId;
                $this->incrementStat('course_offerings', 'skipped_existing');

                continue;
            }

            $offeringId = (string) Str::ulid();
            $schemeId = $this->schemeByRegAndType[$regId.'|'.$courseType] ?? null;

            if (! $this->commit) {
                $this->saveMapping('offering', $legacyId, $offeringId);
                $this->offeringMetaById[$offeringId] = [
                    'batch_id' => $batchId,
                    'course_id' => $courseId,
                    'regulation_id' => $regId,
                ];
                $this->offeringByBatchCode[$batchId.'|'.strtoupper($subjectCode)] = $offeringId;
                $this->incrementStat('course_offerings', 'created');

                continue;
            }

            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $offeringId,
                $academicYearId,
                $batchId,
                $courseId,
                $semester,
                $schemeId
            ): bool {
                $now = Carbon::now();
                $payload = [
                    'id' => $offeringId,
                    'academic_year_id' => $academicYearId,
                    'batch_id' => $batchId,
                    'course_id' => $courseId,
                    'semester' => $semester,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($schemeId !== null) {
                    $payload['assessment_scheme_id'] = $schemeId;
                }
                $db->table('course_offerings')->insert($payload);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('offering', $legacyId, $offeringId);
                $this->offeringMetaById[$offeringId] = [
                    'batch_id' => $batchId,
                    'course_id' => $courseId,
                    'regulation_id' => $regId,
                ];
                $this->offeringByBatchCode[$batchId.'|'.strtoupper($subjectCode)] = $offeringId;
                $this->incrementStat('course_offerings', 'created');
            } else {
                $this->quarantine('course_offerings', $legacyId, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importCourseAssignments(string $filePath, array $tables): void
    {
        $this->initEntityStat('course_assignments');
        if (! isset($tables['subject_staff_assignments'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'subject_staff_assignments') as $row) {
            $this->incrementStat('course_assignments', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null) ?? ((string) $row['batch_subject_id'].':'.(string) $row['staff_mobile_no']);
            if ($this->hasMapping('assignment', $legacyId)) {
                $this->incrementStat('course_assignments', 'skipped_existing');

                continue;
            }

            $offeringId = $this->getMapping('offering', (string) ($row['batch_subject_id'] ?? ''));
            $mobile = $this->normalizeMobile($row['staff_mobile_no'] ?? null);
            $staffUserId = $mobile !== null ? ($this->staffUserIdByMobile[$mobile] ?? $this->getMapping('staff', $mobile)) : null;

            if ($offeringId === null || $staffUserId === null) {
                $this->quarantine('course_assignments', $legacyId, 'missing_offering_or_staff');

                continue;
            }

            $assignmentId = (string) Str::ulid();
            if (! $this->commit) {
                $this->saveMapping('assignment', $legacyId, $assignmentId);
                $this->incrementStat('course_assignments', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use ($db, $assignmentId, $offeringId, $staffUserId): bool {
                $now = Carbon::now();
                $db->table('course_assignments')->insert([
                    'id' => $assignmentId,
                    'course_offering_id' => $offeringId,
                    'staff_user_id' => $staffUserId,
                    'sub_batch_id' => null,
                    'role' => 'primary',
                    'is_active' => $db->raw('true'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('assignment', $legacyId, $assignmentId);
                $this->incrementStat('course_assignments', 'created');
            } else {
                $this->quarantine('course_assignments', $legacyId, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importAttendanceSessions(string $filePath, array $tables): void
    {
        $this->initEntityStat('attendance_sessions');
        if (! isset($tables['class_logs_attendance'])) {
            return;
        }

        /** @var list<array<string, mixed>> $chunkRows */
        $chunkRows = [];
        /** @var list<array{legacy_key: string, target_ulid: string}> $chunkMappings */
        $chunkMappings = [];
        $now = Carbon::now();

        foreach ($this->reader->streamTable($filePath, 'class_logs_attendance') as $row) {
            $this->incrementStat('attendance_sessions', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null);
            if ($legacyId === null) {
                $this->quarantine('attendance_sessions', '(empty)', 'missing_id');

                continue;
            }

            if ($this->hasMapping('att_session', $legacyId)) {
                $this->incrementStat('attendance_sessions', 'skipped_existing');

                continue;
            }

            $offeringId = $this->getMapping('offering', (string) ($row['batch_subject_id'] ?? ''));
            $meta = $offeringId !== null ? ($this->offeringMetaById[$offeringId] ?? null) : null;
            $sessionDate = $this->parseDate($row['date'] ?? null);

            $recordedMobile = $this->normalizeMobile($row['recorded_by'] ?? null);
            $recordedBy = ($recordedMobile !== null ? ($this->staffUserIdByMobile[$recordedMobile] ?? $this->getMapping('staff', $recordedMobile)) : null)
                ?? $this->fallbackActorUserId;

            if ($offeringId === null || $meta === null || $sessionDate === null || $recordedBy === null) {
                $this->quarantine('attendance_sessions', $legacyId, 'missing_offering_date_or_staff');

                continue;
            }

            $sessionId = (string) Str::ulid();
            $period = max(1, min(10, (int) ($row['period'] ?? 1)));
            $this->sessionByOfferingDate[$offeringId.'|'.$sessionDate] = $sessionId;

            if (! $this->commit) {
                $this->saveMapping('att_session', $legacyId, $sessionId);
                $this->incrementStat('attendance_sessions', 'created');

                continue;
            }

            $chunkRows[] = [
                'id' => $sessionId,
                'course_offering_id' => $offeringId,
                'batch_id' => $meta['batch_id'],
                'sub_batch_id' => null,
                'recorded_by_user_id' => $recordedBy,
                'session_date' => $sessionDate,
                'period_number' => $period,
                'topics_covered' => $this->cleanString($row['topics_covered'] ?? null),
                'status' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $chunkMappings[] = [
                'legacy_key' => $legacyId,
                'target_ulid' => $sessionId,
            ];

            if (count($chunkRows) >= 500) {
                $this->flushChunkedInserts('attendance_sessions', 'attendance_sessions', 'att_session', $chunkRows, $chunkMappings);
                $chunkRows = [];
                $chunkMappings = [];
            }
        }

        if ($chunkRows !== []) {
            $this->flushChunkedInserts('attendance_sessions', 'attendance_sessions', 'att_session', $chunkRows, $chunkMappings);
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importAttendanceRecords(string $filePath, array $tables): void
    {
        $this->initEntityStat('attendance_records');
        if (! isset($tables['student_attendance'])) {
            return;
        }

        /** @var list<array<string, mixed>> $chunkRows */
        $chunkRows = [];
        /** @var list<array{legacy_key: string, target_ulid: string}> $chunkMappings */
        $chunkMappings = [];
        $now = Carbon::now();

        foreach ($this->reader->streamTable($filePath, 'student_attendance') as $row) {
            $this->incrementStat('attendance_records', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null);
            $regNo = $this->cleanString($row['reg_no'] ?? null);
            $subjectCode = $this->cleanString($row['subject_code'] ?? null);
            $date = $this->parseDate($row['date'] ?? null);
            if ($legacyId === null || $regNo === null || $subjectCode === null || $date === null) {
                $this->quarantine('attendance_records', $legacyId ?? '(empty)', 'missing_fields');

                continue;
            }

            if ($this->hasMapping('att_record', $legacyId)) {
                $this->incrementStat('attendance_records', 'skipped_existing');

                continue;
            }

            $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
            $batchId = $studentId !== null ? ($this->studentBatchByStudentId[$studentId] ?? null) : null;
            $offeringId = $batchId !== null ? ($this->offeringByBatchCode[$batchId.'|'.strtoupper($subjectCode)] ?? null) : null;
            $sessionId = $offeringId !== null ? ($this->sessionByOfferingDate[$offeringId.'|'.$date] ?? null) : null;

            if ($studentId === null || $sessionId === null) {
                $this->quarantine('attendance_records', $legacyId, 'missing_student_or_session');

                continue;
            }

            $compositeKey = $sessionId.'|'.$studentId;
            if (isset($this->seenAttendanceRecordKeys[$compositeKey])) {
                $this->saveMapping('att_record', $legacyId, $sessionId);
                $this->incrementStat('attendance_records', 'skipped_existing');

                continue;
            }
            $this->seenAttendanceRecordKeys[$compositeKey] = true;

            $rawStatus = strtolower((string) ($row['status'] ?? 'present'));
            $status = match (true) {
                str_contains($rawStatus, 'duty') || $rawStatus === 'dl' || $rawStatus === 'od' => 'duty_leave',
                str_contains($rawStatus, 'abs') || $rawStatus === 'a' => 'absent',
                default => 'present',
            };

            $recordId = (string) Str::ulid();
            if (! $this->commit) {
                $this->saveMapping('att_record', $legacyId, $recordId);
                $this->incrementStat('attendance_records', 'created');

                continue;
            }

            $chunkRows[] = [
                'id' => $recordId,
                'attendance_session_id' => $sessionId,
                'student_id' => $studentId,
                'status' => $status,
                'remarks' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $chunkMappings[] = [
                'legacy_key' => $legacyId,
                'target_ulid' => $recordId,
            ];

            if (count($chunkRows) >= 500) {
                $this->flushChunkedInserts('attendance_records', 'attendance_records', 'att_record', $chunkRows, $chunkMappings);
                $chunkRows = [];
                $chunkMappings = [];
            }
        }

        if ($chunkRows !== []) {
            $this->flushChunkedInserts('attendance_records', 'attendance_records', 'att_record', $chunkRows, $chunkMappings);
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importSpecialAttendances(string $filePath, array $tables): void
    {
        $this->initEntityStat('special_attendances');
        if (! isset($tables['tutor_special_attendances'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'tutor_special_attendances') as $row) {
            $this->incrementStat('special_attendances', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null);
            $regNo = $this->cleanString($row['reg_no'] ?? null);
            $dutyDate = $this->parseDate($row['date'] ?? null);
            if ($legacyId === null || $regNo === null || $dutyDate === null) {
                $this->quarantine('special_attendances', $legacyId ?? '(empty)', 'missing_fields');

                continue;
            }

            if ($this->hasMapping('special_att', $legacyId)) {
                $this->incrementStat('special_attendances', 'skipped_existing');

                continue;
            }

            $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
            $classroomId = $this->cleanString($row['classroom_id'] ?? null);
            $batchId = ($classroomId !== null ? $this->getMapping('classroom', $classroomId) : null)
                ?? ($studentId !== null ? ($this->studentBatchByStudentId[$studentId] ?? null) : null);

            $recordedMobile = $this->normalizeMobile($row['recorded_by'] ?? null);
            $approvedBy = ($recordedMobile !== null ? ($this->staffUserIdByMobile[$recordedMobile] ?? $this->getMapping('staff', $recordedMobile)) : null)
                ?? $this->fallbackActorUserId;

            if ($studentId === null || $batchId === null || $approvedBy === null) {
                $this->quarantine('special_attendances', $legacyId, 'missing_student_batch_or_approver');

                continue;
            }

            $rawCat = strtolower((string) ($row['category'] ?? 'official_duty'));
            $dutyType = match (true) {
                str_contains($rawCat, 'ncc'), str_contains($rawCat, 'nss') => 'ncc_nss',
                str_contains($rawCat, 'sport') => 'sports',
                str_contains($rawCat, 'med') => 'medical_grace',
                str_contains($rawCat, 'principal') => 'principal_special',
                default => 'official_duty',
            };

            $hours = max(1, min(10, (int) round((float) ($row['hours'] ?? 1))));
            $semester = $this->batchSemesterByBatchId[$batchId] ?? 1;
            $reason = $this->cleanString($row['reason'] ?? null) ?? 'Legacy special attendance';
            $specialId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('special_att', $legacyId, $specialId);
                $this->incrementStat('special_attendances', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $specialId,
                $studentId,
                $batchId,
                $semester,
                $dutyDate,
                $dutyType,
                $hours,
                $reason,
                $approvedBy
            ): bool {
                $now = Carbon::now();
                $db->table('special_attendances')->insert([
                    'id' => $specialId,
                    'student_id' => $studentId,
                    'batch_id' => $batchId,
                    'semester' => $semester,
                    'duty_date' => $dutyDate,
                    'duty_type' => $dutyType,
                    'credited_hours' => $hours,
                    'reason' => mb_substr($reason, 0, 255),
                    'reference_no' => null,
                    'approved_by_user_id' => $approvedBy,
                    'status' => 'approved',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('special_att', $legacyId, $specialId);
                $this->incrementStat('special_attendances', 'created');
            } else {
                $this->quarantine('special_attendances', $legacyId, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importAcademicMarks(string $filePath, array $tables): void
    {
        $this->initEntityStat('assessment_scores');
        if (! isset($tables['academic_marks'])) {
            return;
        }

        /** @var list<array<string, mixed>> $chunkRows */
        $chunkRows = [];
        /** @var list<array{legacy_key: string, target_ulid: string}> $chunkMappings */
        $chunkMappings = [];
        $now = Carbon::now();

        foreach ($this->reader->streamTable($filePath, 'academic_marks') as $row) {
            $this->incrementStat('assessment_scores', 'source_rows');

            $legacyId = $this->cleanString($row['mark_id'] ?? null);
            $regNo = $this->cleanString($row['reg_no'] ?? null);
            if ($legacyId === null || $regNo === null) {
                $this->quarantine('assessment_scores', $legacyId ?? '(empty)', 'missing_keys');

                continue;
            }

            if ($this->hasMapping('mark', $legacyId)) {
                $this->incrementStat('assessment_scores', 'skipped_existing');

                continue;
            }

            $offeringId = $this->getMapping('offering', (string) ($row['batch_subject_id'] ?? ''));
            $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
            $enteredMobile = $this->normalizeMobile($row['entered_by'] ?? null);
            $enteredBy = ($enteredMobile !== null ? ($this->staffUserIdByMobile[$enteredMobile] ?? $this->getMapping('staff', $enteredMobile)) : null)
                ?? $this->fallbackActorUserId;

            if ($offeringId === null || $studentId === null || $enteredBy === null) {
                $this->quarantine('assessment_scores', $legacyId, 'missing_offering_student_or_actor');

                continue;
            }

            $category = $this->cleanString($row['category'] ?? null) ?? 'Internal';
            $maxMarks = is_numeric($row['max_marks'] ?? null) ? max(1.0, (float) $row['max_marks']) : 50.0;
            $itemId = $this->getOrCreateAssessmentItem($offeringId, $category, $maxMarks);
            if ($itemId === null) {
                $this->quarantine('assessment_scores', $legacyId, 'no_assessment_component_in_tenant');

                continue;
            }

            $compositeKey = $itemId.'|'.$studentId;
            if (isset($this->seenScoreKeys[$compositeKey])) {
                $this->saveMapping('mark', $legacyId, $itemId);
                $this->incrementStat('assessment_scores', 'skipped_existing');

                continue;
            }
            $this->seenScoreKeys[$compositeKey] = true;

            $marksObtained = is_numeric($row['marks_obtained'] ?? null) ? max(0.0, (float) $row['marks_obtained']) : 0.0;
            $scoreId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('mark', $legacyId, $scoreId);
                $this->incrementStat('assessment_scores', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $chunkRows[] = [
                'id' => $scoreId,
                'assessment_item_id' => $itemId,
                'student_id' => $studentId,
                'marks_obtained' => $marksObtained,
                'is_absent' => $db->raw('false'),
                'entered_by_user_id' => $enteredBy,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $chunkMappings[] = [
                'legacy_key' => $legacyId,
                'target_ulid' => $scoreId,
            ];

            if (count($chunkRows) >= 500) {
                $this->flushChunkedInserts('assessment_scores', 'assessment_scores', 'mark', $chunkRows, $chunkMappings);
                $chunkRows = [];
                $chunkMappings = [];
            }
        }

        if ($chunkRows !== []) {
            $this->flushChunkedInserts('assessment_scores', 'assessment_scores', 'mark', $chunkRows, $chunkMappings);
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importR26TheoryEvaluations(string $filePath, array $tables): void
    {
        $this->initEntityStat('r26_theory_evaluations');
        if (! isset($tables['r26_theory_evaluations'])) {
            return;
        }

        /** @var list<array<string, mixed>> $ciaChunk */
        $ciaChunk = [];
        /** @var list<array{legacy_key: string, target_ulid: string}> $ciaMappings */
        $ciaMappings = [];
        /** @var list<array<string, mixed>> $scoreChunk */
        $scoreChunk = [];
        /** @var list<array{legacy_key: string, target_ulid: string}> $scoreMappings */
        $scoreMappings = [];

        $db = DB::connection('tenant');
        $now = Carbon::now();

        foreach ($this->reader->streamTable($filePath, 'r26_theory_evaluations') as $row) {
            $this->incrementStat('r26_theory_evaluations', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? null);
            $regNo = $this->cleanString($row['reg_no'] ?? null);
            if ($legacyId === null || $regNo === null) {
                $this->quarantine('r26_theory_evaluations', $legacyId ?? '(empty)', 'missing_keys');

                continue;
            }

            if ($this->hasMapping('r26_theory_eval', $legacyId)) {
                $this->incrementStat('r26_theory_evaluations', 'skipped_existing');

                continue;
            }

            $offeringId = $this->getMapping('offering', (string) ($row['batch_subject_id'] ?? ''));
            $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
            if ($offeringId === null || $studentId === null) {
                $this->quarantine('r26_theory_evaluations', $legacyId, 'missing_offering_or_student');

                continue;
            }

            $ciaKey = $offeringId.'|'.$studentId;
            if (isset($this->seenCiaKeys[$ciaKey])) {
                $this->saveMapping('r26_theory_eval', $legacyId, $offeringId);
                $this->incrementStat('r26_theory_evaluations', 'skipped_existing');

                continue;
            }
            $this->seenCiaKeys[$ciaKey] = true;

            $summaryId = (string) Str::ulid();
            $attPct = min(100.0, max(0.0, (float) ($row['attendance_override_pct'] ?? $row['attendance_pct'] ?? 0.0)));
            $attMarks = max(0.0, (float) ($row['attendance_mark_5'] ?? 0.0));
            $totalCia = max(0.0, (float) ($row['total_cia_40'] ?? 0.0));
            $eseMarks = is_numeric($row['ese_mark_60'] ?? null) ? (float) $row['ese_mark_60'] : null;
            $totalMarks = is_numeric($row['total_marks_100'] ?? null) ? (float) $row['total_marks_100'] : null;

            $componentTotals = [
                'ca1_15' => $row['ca1_15'] ?? null,
                'ca2_15' => $row['ca2_15'] ?? null,
                'ca3_15' => $row['ca3_15'] ?? null,
                'ca4_15' => $row['ca4_15'] ?? null,
                'self_learning_15' => $row['self_learning_15'] ?? null,
                'series_1_50' => $row['series_1_50'] ?? null,
                'series_1_co1_25' => $row['series_1_co1_25'] ?? null,
                'series_1_co2_25' => $row['series_1_co2_25'] ?? null,
                'series_2_50' => $row['series_2_50'] ?? null,
                'series_2_co3_25' => $row['series_2_co3_25'] ?? null,
                'series_2_co4_25' => $row['series_2_co4_25'] ?? null,
                'series_20' => $row['series_20'] ?? null,
                'ese_grade' => $row['ese_grade'] ?? null,
            ];

            if (! $this->commit) {
                $this->saveMapping('r26_theory_eval', $legacyId, $summaryId);
                $this->incrementStat('r26_theory_evaluations', 'created');

                continue;
            }

            $ciaChunk[] = [
                'id' => $summaryId,
                'course_offering_id' => $offeringId,
                'student_id' => $studentId,
                'component_totals_json' => json_encode($componentTotals),
                'attendance_pct' => $attPct,
                'attendance_marks' => $attMarks,
                'total_cia' => $totalCia,
                'ese_marks' => $eseMarks,
                'total_marks' => $totalMarks,
                'is_cia_eligible' => $db->raw('true'),
                'pass_status' => 'pending',
                'status' => 'draft',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $ciaMappings[] = [
                'legacy_key' => $legacyId,
                'target_ulid' => $summaryId,
            ];

            if ($this->fallbackActorUserId !== null) {
                foreach ([
                    ['col' => 'series_1_50', 'absent' => 'series_1_absent', 'title' => 'R26 Series 1'],
                    ['col' => 'series_2_50', 'absent' => 'series_2_absent', 'title' => 'R26 Series 2'],
                ] as $seriesDef) {
                    $val = $row[$seriesDef['col']] ?? null;
                    if (! is_numeric($val)) {
                        continue;
                    }
                    $itemId = $this->getOrCreateAssessmentItem($offeringId, $seriesDef['title'], 50.0);
                    if ($itemId === null) {
                        continue;
                    }
                    $sKey = $itemId.'|'.$studentId;
                    if (isset($this->seenScoreKeys[$sKey])) {
                        continue;
                    }
                    $this->seenScoreKeys[$sKey] = true;
                    $scoreId = (string) Str::ulid();
                    $isAbsent = ((int) ($row[$seriesDef['absent']] ?? 0)) === 1;
                    $scoreChunk[] = [
                        'id' => $scoreId,
                        'assessment_item_id' => $itemId,
                        'student_id' => $studentId,
                        'marks_obtained' => max(0.0, (float) $val),
                        'is_absent' => $isAbsent ? $db->raw('true') : $db->raw('false'),
                        'entered_by_user_id' => $this->fallbackActorUserId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $scoreMappings[] = [
                        'legacy_key' => $legacyId.':'.$seriesDef['col'],
                        'target_ulid' => $scoreId,
                    ];
                }
            }

            if (count($ciaChunk) >= 500) {
                $this->flushChunkedInserts('cia_summaries', 'r26_theory_evaluations', 'r26_theory_eval', $ciaChunk, $ciaMappings);
                $ciaChunk = [];
                $ciaMappings = [];
            }
            if (count($scoreChunk) >= 500) {
                $this->flushChunkedInserts('assessment_scores', 'assessment_scores', 'r26_theory_score', $scoreChunk, $scoreMappings);
                $scoreChunk = [];
                $scoreMappings = [];
            }
        }

        if ($ciaChunk !== []) {
            $this->flushChunkedInserts('cia_summaries', 'r26_theory_evaluations', 'r26_theory_eval', $ciaChunk, $ciaMappings);
        }
        if ($scoreChunk !== []) {
            $this->flushChunkedInserts('assessment_scores', 'assessment_scores', 'r26_theory_score', $scoreChunk, $scoreMappings);
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importR26PracticumSeries(string $filePath, array $tables): void
    {
        $defs = [
            'r26_practicum_series_theory' => [
                'stat' => 'r26_practicum_theory_scores',
                'entity' => 'r26_prac_theory',
                'prefix' => 'Practicum Theory - ',
                'score_col' => 'total_score_50',
                'max_marks' => 50.0,
                'rubric_cols' => ['part_a_score', 'part_b_score', 'part_c_score'],
            ],
            'r26_practicum_series_practical' => [
                'stat' => 'r26_practicum_practical_scores',
                'entity' => 'r26_prac_practical',
                'prefix' => 'Practicum Practical - ',
                'score_col' => 'total_score_40',
                'max_marks' => 40.0,
                'rubric_cols' => ['writeup_procedure', 'setup_execution', 'observation_result', 'viva_voce', 'record_completion'],
            ],
        ];

        $db = DB::connection('tenant');
        $now = Carbon::now();

        foreach ($defs as $table => $cfg) {
            $statKey = $cfg['stat'];
            $entityKey = $cfg['entity'];
            $this->initEntityStat($statKey);

            if (! isset($tables[$table])) {
                continue;
            }

            /** @var list<array<string, mixed>> $chunkRows */
            $chunkRows = [];
            /** @var list<array{legacy_key: string, target_ulid: string}> $chunkMappings */
            $chunkMappings = [];

            foreach ($this->reader->streamTable($filePath, $table) as $row) {
                $this->incrementStat($statKey, 'source_rows');

                $legacyId = $this->cleanString($row['id'] ?? null);
                $regNo = $this->cleanString($row['reg_no'] ?? null);
                if ($legacyId === null || $regNo === null) {
                    $this->quarantine($statKey, $legacyId ?? '(empty)', 'missing_keys');

                    continue;
                }

                if ($this->hasMapping($entityKey, $legacyId)) {
                    $this->incrementStat($statKey, 'skipped_existing');

                    continue;
                }

                $offeringId = $this->getMapping('offering', (string) ($row['batch_subject_id'] ?? ''));
                $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
                $actorId = $this->fallbackActorUserId;

                if ($offeringId === null || $studentId === null || $actorId === null) {
                    $this->quarantine($statKey, $legacyId, 'missing_offering_student_or_actor');

                    continue;
                }

                $seriesNo = $this->cleanString($row['series_no'] ?? null) ?? 'Series 1';
                $itemId = $this->getOrCreateAssessmentItem($offeringId, $cfg['prefix'].$seriesNo, $cfg['max_marks']);
                if ($itemId === null) {
                    $this->quarantine($statKey, $legacyId, 'no_assessment_component_in_tenant');

                    continue;
                }

                $compositeKey = $itemId.'|'.$studentId;
                if (isset($this->seenScoreKeys[$compositeKey])) {
                    $this->saveMapping($entityKey, $legacyId, $itemId);
                    $this->incrementStat($statKey, 'skipped_existing');

                    continue;
                }
                $this->seenScoreKeys[$compositeKey] = true;

                $rubric = [];
                foreach ($cfg['rubric_cols'] as $rCol) {
                    if (isset($row[$rCol])) {
                        $rubric[$rCol] = $row[$rCol];
                    }
                }

                $scoreId = (string) Str::ulid();
                if (! $this->commit) {
                    $this->saveMapping($entityKey, $legacyId, $scoreId);
                    $this->incrementStat($statKey, 'created');

                    continue;
                }

                $isAbsent = ((int) ($row['is_absent'] ?? 0)) === 1;
                $chunkRows[] = [
                    'id' => $scoreId,
                    'assessment_item_id' => $itemId,
                    'student_id' => $studentId,
                    'marks_obtained' => max(0.0, (float) ($row[$cfg['score_col']] ?? 0.0)),
                    'rubric_breakdown_json' => $rubric !== [] ? json_encode($rubric) : null,
                    'is_absent' => $isAbsent ? $db->raw('true') : $db->raw('false'),
                    'entered_by_user_id' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $chunkMappings[] = [
                    'legacy_key' => $legacyId,
                    'target_ulid' => $scoreId,
                ];

                if (count($chunkRows) >= 500) {
                    $this->flushChunkedInserts('assessment_scores', $statKey, $entityKey, $chunkRows, $chunkMappings);
                    $chunkRows = [];
                    $chunkMappings = [];
                }
            }

            if ($chunkRows !== []) {
                $this->flushChunkedInserts('assessment_scores', $statKey, $entityKey, $chunkRows, $chunkMappings);
            }
        }
    }

    private function getOrCreateAssessmentItem(string $offeringId, string $title, float $maxMarks): ?string
    {
        $cleanTitle = mb_substr($title, 0, 160);
        $itemKey = $offeringId.'|'.$cleanTitle;
        if (isset($this->assessmentItemByOfferingCategory[$itemKey])) {
            return $this->assessmentItemByOfferingCategory[$itemKey];
        }

        $componentId = $this->resolveComponentForOffering($offeringId) ?? $this->fallbackComponentId;
        if ($componentId === null) {
            return null;
        }

        $itemId = (string) Str::ulid();
        if ($this->commit) {
            $db = DB::connection('tenant');
            $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $itemId,
                $offeringId,
                $componentId,
                $cleanTitle,
                $maxMarks
            ): bool {
                $now = Carbon::now();
                $db->table('assessment_items')->insert([
                    'id' => $itemId,
                    'course_offering_id' => $offeringId,
                    'assessment_component_id' => $componentId,
                    'title' => $cleanTitle,
                    'max_marks' => $maxMarks,
                    'is_published' => $db->raw('true'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, false));
        }
        $this->assessmentItemByOfferingCategory[$itemKey] = $itemId;

        return $itemId;
    }

    /**
     * Batch-insert rows plus `etl_id_mappings` in a single transaction, falling back to per-row savepoints on failure.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{legacy_key: string, target_ulid: string}>  $mappings
     */
    private function flushChunkedInserts(
        string $table,
        string $statKey,
        string $entityType,
        array $rows,
        array $mappings,
    ): void {
        if ($rows === []) {
            return;
        }

        $db = DB::connection('tenant');
        $now = Carbon::now();
        $mappingInserts = [];
        foreach ($mappings as $m) {
            $keyTrunc = mb_substr($m['legacy_key'], 0, 160);
            $this->idMap[$entityType.'|'.$keyTrunc] = $m['target_ulid'];
            $mappingInserts[] = [
                'id' => (string) Str::ulid(),
                'etl_run_id' => $this->activeRunId,
                'entity_type' => $entityType,
                'legacy_key' => $keyTrunc,
                'target_ulid' => $m['target_ulid'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            $db->transaction(function () use ($db, $table, $rows, $mappingInserts): void {
                $db->table($table)->insert($rows);
                $db->table('etl_id_mappings')->insertOrIgnore($mappingInserts);
            });

            $this->initEntityStat($statKey);
            $current = $this->stats[$statKey];
            $current['created'] += count($rows);
            $this->stats[$statKey] = $current;
        } catch (Throwable) {
            // Chunk failed (e.g. constraint violation on one row); replay row-by-row via savepoints.
            foreach ($rows as $idx => $rowData) {
                $legacyKey = $mappings[$idx]['legacy_key'];
                $targetUlid = $mappings[$idx]['target_ulid'];
                $this->lastRowError = '';

                $ok = $db->transaction(fn () => Savepoint::attempt(function () use ($db, $table, $rowData, $mappingInserts, $idx): bool {
                    $db->table($table)->insert($rowData);
                    $db->table('etl_id_mappings')->insertOrIgnore($mappingInserts[$idx]);

                    return true;
                }, fn (Throwable $e): bool => $this->captureRowError($e)));

                if ($ok) {
                    $this->saveMapping($entityType, $legacyKey, $targetUlid);
                    $this->incrementStat($statKey, 'created');
                } else {
                    $this->quarantine($statKey, $legacyKey, $this->lastRowFailureReason());
                }
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importMentoringDiaries(string $filePath, array $tables): void
    {
        $this->initEntityStat('mentoring_diaries');
        if (! isset($tables['tutor_diaries'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'tutor_diaries') as $row) {
            $this->incrementStat('mentoring_diaries', 'source_rows');

            $legacyId = $this->cleanString($row['diary_id'] ?? null);
            $regNo = $this->cleanString($row['reg_no'] ?? null);
            $meetingDate = $this->parseDate($row['date'] ?? null);
            if ($legacyId === null || $regNo === null || $meetingDate === null) {
                $this->quarantine('mentoring_diaries', $legacyId ?? '(empty)', 'missing_keys');

                continue;
            }

            if ($this->hasMapping('diary', $legacyId)) {
                $this->incrementStat('mentoring_diaries', 'skipped_existing');

                continue;
            }

            $studentId = $this->studentIdByRegNo[strtoupper($regNo)] ?? $this->getMapping('student', $regNo);
            $mentorMobile = $this->normalizeMobile($row['logged_by'] ?? null);
            $mentorId = ($mentorMobile !== null ? ($this->staffUserIdByMobile[$mentorMobile] ?? $this->getMapping('staff', $mentorMobile)) : null)
                ?? $this->fallbackActorUserId;

            if ($studentId === null || $mentorId === null) {
                $this->quarantine('mentoring_diaries', $legacyId, 'missing_student_or_mentor');

                continue;
            }

            $entrySource = strtolower((string) ($row['entry_source'] ?? 'staff')) === 'student' ? 'student' : 'staff';
            $rawApproval = strtolower((string) ($row['approval_status'] ?? 'approved'));
            $approvalStatus = in_array($rawApproval, ['pending', 'approved', 'rejected'], true) ? $rawApproval : 'approved';
            $notes = $this->cleanString($row['discussion_notes'] ?? null) ?? 'Legacy mentoring entry';
            $studentBatchId = $this->studentBatchByStudentId[$studentId] ?? null;
            $semester = $studentBatchId !== null ? ($this->batchSemesterByBatchId[$studentBatchId] ?? 1) : 1;
            $diaryId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('diary', $legacyId, $diaryId);
                $this->incrementStat('mentoring_diaries', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $diaryId,
                $studentId,
                $mentorId,
                $semester,
                $meetingDate,
                $row,
                $notes,
                $entrySource,
                $approvalStatus
            ): bool {
                $now = Carbon::now();
                $db->table('mentoring_diaries')->insert([
                    'id' => $diaryId,
                    'student_id' => $studentId,
                    'mentor_user_id' => $mentorId,
                    'semester' => $semester,
                    'meeting_date' => $meetingDate,
                    'meeting_mode' => 'in_person',
                    'discussion_category' => mb_substr($this->cleanString($row['category'] ?? null) ?? 'General', 0, 80),
                    'summary_notes' => $notes,
                    'action_plan' => $this->cleanString($row['action_taken'] ?? null),
                    'is_confidential' => $db->raw('false'),
                    'entry_source' => $entrySource,
                    'approval_status' => $approvalStatus,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('diary', $legacyId, $diaryId);
                $this->incrementStat('mentoring_diaries', 'created');
            } else {
                $this->quarantine('mentoring_diaries', $legacyId, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importStaffLeaveRequests(string $filePath, array $tables): void
    {
        $this->initEntityStat('staff_leave_requests');
        if (! isset($tables['staff_leave_requests'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'staff_leave_requests') as $row) {
            $this->incrementStat('staff_leave_requests', 'source_rows');

            $legacyId = $this->cleanString($row['id'] ?? $row['leave_code'] ?? null);
            $mobile = $this->normalizeMobile($row['staff_mobile'] ?? null);
            $fromDate = $this->parseDate($row['from_date'] ?? null);
            $toDate = $this->parseDate($row['to_date'] ?? null);

            if ($legacyId === null || $mobile === null || $fromDate === null || $toDate === null) {
                $this->quarantine('staff_leave_requests', $legacyId ?? '(empty)', 'missing_fields');

                continue;
            }

            if ($this->hasMapping('staff_leave', $legacyId)) {
                $this->incrementStat('staff_leave_requests', 'skipped_existing');

                continue;
            }

            $staffUserId = $this->staffUserIdByMobile[$mobile] ?? $this->getMapping('staff', $mobile);
            $dept = $this->resolveDepartment($this->cleanString($row['department'] ?? null));
            if ($staffUserId === null || $dept === null) {
                $this->quarantine('staff_leave_requests', $legacyId, 'missing_staff_or_department');

                continue;
            }

            $fundingStream = in_array($dept->stream_code, ['AIDED', 'SF', 'SHARED'], true) ? $dept->stream_code : 'AIDED';
            $leaveType = $this->resolveLeaveType($this->cleanString($row['leave_type'] ?? null));
            $rawSession = strtolower((string) ($row['session_type'] ?? 'full_day'));
            $sessionType = in_array($rawSession, ['full_day', 'fn', 'an'], true) ? $rawSession : 'full_day';
            $totalDays = is_numeric($row['total_days'] ?? null) ? max(0.5, (float) $row['total_days']) : 1.0;

            $rawOverall = strtolower((string) ($row['overall_status'] ?? 'approved'));
            $overallStatus = match (true) {
                str_contains($rawOverall, 'reject') => 'rejected',
                str_contains($rawOverall, 'approv') => 'approved',
                str_contains($rawOverall, 'principal') => 'pending_principal',
                str_contains($rawOverall, 'coord') => 'pending_coordinator',
                default => 'pending_hod',
            };

            $leaveCode = $this->cleanString($row['leave_code'] ?? null) ?? ('LEG-'.strtoupper(substr((string) Str::ulid(), -10)));
            $leaveId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('staff_leave', $legacyId, $leaveId);
                $this->incrementStat('staff_leave_requests', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use (
                $db,
                $leaveId,
                $leaveCode,
                $staffUserId,
                $dept,
                $fundingStream,
                $leaveType,
                $fromDate,
                $toDate,
                $sessionType,
                $totalDays,
                $row,
                $overallStatus
            ): bool {
                $now = Carbon::now();
                if ($db->table('staff_leave_requests')->where('leave_code', $leaveCode)->exists()) {
                    $leaveCode = 'LEG-'.strtoupper(substr($leaveId, -10));
                }

                $db->table('staff_leave_requests')->insert([
                    'id' => $leaveId,
                    'leave_code' => mb_substr($leaveCode, 0, 32),
                    'staff_user_id' => $staffUserId,
                    'department_id' => $dept->id,
                    'funding_stream' => $fundingStream,
                    'leave_type' => $leaveType,
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'session_type' => $sessionType,
                    'total_days' => $totalDays,
                    'reason' => $this->cleanString($row['reason'] ?? null) ?? 'Legacy leave entry',
                    'overall_status' => $overallStatus,
                    'hod_status' => $overallStatus === 'approved' ? 'approved' : ($overallStatus === 'rejected' ? 'rejected' : 'pending'),
                    'final_approver_role' => $fundingStream === 'SF' ? 'coordinator' : 'principal',
                    'final_status' => $overallStatus === 'approved' ? 'approved' : ($overallStatus === 'rejected' ? 'rejected' : 'pending'),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('staff_leave', $legacyId, $leaveId);
                $this->incrementStat('staff_leave_requests', 'created');
            } else {
                $this->quarantine('staff_leave_requests', $legacyId, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $tables
     */
    private function importSystemSettings(string $filePath, array $tables): void
    {
        $this->initEntityStat('office_settings');
        if (! empty($this->mapping['options']['skip_system_settings']) || ! isset($tables['system_settings'])) {
            return;
        }

        foreach ($this->reader->streamTable($filePath, 'system_settings') as $row) {
            $this->incrementStat('office_settings', 'source_rows');

            $key = $this->cleanString($row['key'] ?? null);
            if ($key === null) {
                $this->quarantine('office_settings', '(empty)', 'missing_key');

                continue;
            }

            if ($this->hasMapping('office_setting', $key)) {
                $this->incrementStat('office_settings', 'skipped_existing');

                continue;
            }

            $keyTrunc = mb_substr($key, 0, 80);
            $val = $row['value'] !== null ? (string) $row['value'] : null;
            $settingId = (string) Str::ulid();

            if (! $this->commit) {
                $this->saveMapping('office_setting', $key, $settingId);
                $this->incrementStat('office_settings', 'created');

                continue;
            }

            $db = DB::connection('tenant');
            $this->lastRowError = '';
            $ok = $db->transaction(fn () => Savepoint::attempt(function () use ($db, $settingId, $keyTrunc, $val): bool {
                $now = Carbon::now();
                $existingId = $db->table('office_settings')->where('key', $keyTrunc)->value('id');
                if (is_string($existingId)) {
                    $db->table('office_settings')->where('id', $existingId)->update([
                        'value' => $val,
                        'updated_at' => $now,
                    ]);
                } else {
                    $db->table('office_settings')->insert([
                        'id' => $settingId,
                        'key' => $keyTrunc,
                        'value' => $val,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                return true;
            }, fn (Throwable $e): bool => $this->captureRowError($e)));

            if ($ok) {
                $this->saveMapping('office_setting', $key, $settingId);
                $this->incrementStat('office_settings', 'created');
            } else {
                $this->quarantine('office_settings', $key, $this->lastRowFailureReason());
            }
        }
    }

    /**
     * @return object{id: string, scope_label: string, stream_scope_label: string, stream_code: string}|null
     */
    private function resolveDepartment(?string $rawBranch): ?object
    {
        if ($rawBranch !== null) {
            $map = $this->mapping['branch_to_department'] ?? [];
            $mapped = $map[$rawBranch] ?? $map[strtoupper($rawBranch)] ?? $map[strtolower($rawBranch)] ?? null;
            if (is_string($mapped) && trim($mapped) !== '') {
                $code = strtoupper(trim($mapped));
                if (isset($this->departmentsByCode[$code])) {
                    return $this->departmentsByCode[$code];
                }
            }

            $direct = strtoupper(trim($rawBranch));
            if (isset($this->departmentsByCode[$direct])) {
                return $this->departmentsByCode[$direct];
            }
        }

        if ($this->defaultDepartmentCode !== null && isset($this->departmentsByCode[$this->defaultDepartmentCode])) {
            return $this->departmentsByCode[$this->defaultDepartmentCode];
        }

        return null;
    }

    /**
     * @return object{id: string, scope_label: string, stream_scope_label: string, stream_code: string}|null
     */
    private function findDepartmentById(string $id): ?object
    {
        foreach ($this->departmentsByCode as $dept) {
            if ($dept->id === $id) {
                return $dept;
            }
        }

        return null;
    }

    private function resolveRegulation(?string $raw): ?string
    {
        if ($raw !== null) {
            $map = $this->mapping['regulation_map'] ?? [];
            $lower = strtolower(trim($raw));
            $mapped = $map[$raw] ?? $map[$lower] ?? null;
            $code = strtoupper(is_string($mapped) ? trim($mapped) : trim($raw));
            if (isset($this->regulationsByCode[$code])) {
                return $this->regulationsByCode[$code];
            }
        }

        return $this->defaultRegulationId;
    }

    private function resolveRoleKey(?string $designation): string
    {
        if ($designation !== null) {
            $map = $this->mapping['designation_to_role'] ?? [];
            $mapped = $map[$designation] ?? $map[strtolower($designation)] ?? null;
            if (is_string($mapped) && isset($this->rolesByKey[$mapped])) {
                return $mapped;
            }

            $lower = strtolower($designation);
            if (str_contains($lower, 'principal')) {
                return 'principal';
            }
            if (str_contains($lower, 'coordinator')) {
                return 'academic_coordinator';
            }
            if (str_contains($lower, 'hod') || str_contains($lower, 'head')) {
                return 'hod';
            }
            if (str_contains($lower, 'tutor')) {
                return 'tutor';
            }
            if (str_contains($lower, 'mentor')) {
                return 'mentor';
            }
            if (str_contains($lower, 'office') || str_contains($lower, 'clerk') || str_contains($lower, 'superintendent')) {
                return 'sf_office';
            }
        }

        return 'lecturer';
    }

    private function resolveCourseType(?string $raw): string
    {
        $allowed = ['theory', 'practical', 'workshop', 'drawing', 'seminar', 'project', 'audit', 'practicum', 'language', 'activity'];
        if ($raw !== null) {
            $map = $this->mapping['subject_type_map'] ?? [];
            $mapped = $map[$raw] ?? $map[strtolower($raw)] ?? null;
            if (is_string($mapped) && in_array($mapped, $allowed, true)) {
                return $mapped;
            }
            $lower = strtolower(trim($raw));
            if (in_array($lower, $allowed, true)) {
                return $lower;
            }
        }

        return 'theory';
    }

    private function resolveLeaveType(?string $raw): string
    {
        $allowed = ['cl', 'ccl', 'duty', 'medical', 'special', 'lop'];
        if ($raw !== null) {
            $map = $this->mapping['leave_type_map'] ?? [];
            $mapped = $map[$raw] ?? $map[strtolower($raw)] ?? null;
            if (is_string($mapped) && in_array($mapped, $allowed, true)) {
                return $mapped;
            }
            $lower = strtolower(trim($raw));
            if (in_array($lower, $allowed, true)) {
                return $lower;
            }
        }

        return 'cl';
    }

    private function resolveComponentForOffering(string $offeringId): ?string
    {
        $db = DB::connection('tenant');
        $schemeId = $db->table('course_offerings')->where('id', $offeringId)->value('assessment_scheme_id');
        if (is_string($schemeId) && isset($this->componentBySchemeId[$schemeId])) {
            return $this->componentBySchemeId[$schemeId];
        }

        $meta = $this->offeringMetaById[$offeringId] ?? null;
        if ($meta !== null) {
            $courseType = (string) ($db->table('courses')->where('id', $meta['course_id'])->value('course_type') ?? 'theory');
            $fallbackScheme = $this->schemeByRegAndType[$meta['regulation_id'].'|'.$courseType] ?? null;
            if ($fallbackScheme !== null && isset($this->componentBySchemeId[$fallbackScheme])) {
                return $this->componentBySchemeId[$fallbackScheme];
            }
        }

        return $this->fallbackComponentId;
    }

    private function findExistingUserId(?string $email, ?string $mobile, ?string $regNo): ?string
    {
        $db = DB::connection('tenant');

        foreach (array_filter([$email, $mobile, $regNo]) as $val) {
            $uid = $db->table('user_identifiers')
                ->where('value_normalised', strtolower(trim($val)))
                ->value('user_id');
            if (is_string($uid)) {
                return $uid;
            }
        }

        if ($mobile !== null) {
            $uid = $db->table('users')->where('mobile', $mobile)->value('id');
            if (is_string($uid)) {
                return $uid;
            }
        }

        if ($email !== null) {
            $uid = $db->table('users')->whereRaw('LOWER(email) = ?', [strtolower($email)])->value('id');
            if (is_string($uid)) {
                return $uid;
            }
        }

        return null;
    }

    private function insertIdentifierIfAbsent(string $userId, string $kind, string $value): void
    {
        $norm = strtolower(trim($value));
        $db = DB::connection('tenant');
        if ($db->table('user_identifiers')->where('value_normalised', $norm)->exists()) {
            return;
        }

        $now = Carbon::now();
        $db->table('user_identifiers')->insert([
            'id' => (string) Str::ulid(),
            'user_id' => $userId,
            'kind' => $kind,
            'value' => mb_substr($value, 0, 255),
            'value_normalised' => mb_substr($norm, 0, 255),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function hasMapping(string $entityType, string $legacyKey): bool
    {
        return isset($this->idMap[$entityType.'|'.$legacyKey]);
    }

    private function getMapping(string $entityType, string $legacyKey): ?string
    {
        return $this->idMap[$entityType.'|'.$legacyKey] ?? null;
    }

    private function saveMapping(string $entityType, string $legacyKey, string $targetUlid): void
    {
        $keyTrunc = mb_substr($legacyKey, 0, 160);
        $this->idMap[$entityType.'|'.$keyTrunc] = $targetUlid;

        if (! $this->commit) {
            return;
        }

        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $entityType, $keyTrunc, $targetUlid): void {
            $exists = $db->table('etl_id_mappings')
                ->where('entity_type', $entityType)
                ->where('legacy_key', $keyTrunc)
                ->exists();
            if ($exists) {
                return;
            }

            $now = Carbon::now();
            $db->table('etl_id_mappings')->insert([
                'id' => (string) Str::ulid(),
                'etl_run_id' => $this->activeRunId,
                'entity_type' => $entityType,
                'legacy_key' => $keyTrunc,
                'target_ulid' => $targetUlid,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    private function initEntityStat(string $entity): void
    {
        if (! isset($this->stats[$entity])) {
            $this->stats[$entity] = [
                'source_rows' => 0,
                'created' => 0,
                'skipped_existing' => 0,
                'quarantined' => 0,
            ];
            $this->quarantineSamples[$entity] = [];
        }
    }

    private function captureRowError(Throwable $e): bool
    {
        $this->lastRowError = $e->getMessage();

        return false;
    }

    private function lastRowFailureReason(): string
    {
        return 'db_insert_failed: '.($this->lastRowError !== '' ? $this->lastRowError : 'unknown');
    }

    /**
     * @param  'source_rows'|'created'|'skipped_existing'|'quarantined'  $field
     */
    private function incrementStat(string $entity, string $field): void
    {
        $this->initEntityStat($entity);
        $current = $this->stats[$entity];
        $current[$field]++;
        $this->stats[$entity] = $current;
    }

    private function quarantine(string $entity, string $legacyKey, string $reason): void
    {
        $this->initEntityStat($entity);
        $this->stats[$entity]['quarantined']++;

        if (count($this->quarantineSamples[$entity]) < self::QUARANTINE_SAMPLE_LIMIT) {
            $this->quarantineSamples[$entity][] = [
                'legacy_key' => $legacyKey,
                'reason' => $reason,
            ];
        }
    }

    /**
     * @return array{source_rows: int, created: int, skipped_existing: int, quarantined: int}
     */
    private function computeAggregateTotals(): array
    {
        $totals = ['source_rows' => 0, 'created' => 0, 'skipped_existing' => 0, 'quarantined' => 0];
        foreach ($this->stats as $row) {
            $totals['source_rows'] += $row['source_rows'];
            $totals['created'] += $row['created'];
            $totals['skipped_existing'] += $row['skipped_existing'];
            $totals['quarantined'] += $row['quarantined'];
        }

        return $totals;
    }

    private function cleanString(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $s = trim((string) $val);

        return $s === '' ? null : $s;
    }

    private function cleanLower(mixed $val): ?string
    {
        $s = $this->cleanString($val);

        return $s === null ? null : strtolower($s);
    }

    private function normalizeMobile(mixed $val): ?string
    {
        $s = $this->cleanString($val);
        if ($s === null) {
            return null;
        }
        $digits = preg_replace('/\s+/', '', $s);

        return ($digits === null || $digits === '') ? null : mb_substr($digits, 0, 20);
    }

    private function parseDate(mixed $val): ?string
    {
        $s = $this->cleanString($val);
        if ($s === null || str_starts_with($s, '0000-00-00')) {
            return null;
        }

        try {
            return Carbon::parse($s)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
