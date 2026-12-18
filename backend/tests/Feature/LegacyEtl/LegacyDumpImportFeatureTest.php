<?php

declare(strict_types=1);

use App\Core\Tenancy\Models\License;
use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Database\Seeders\RbacBaselineSeeder;
use App\Modules\Organisation\Database\Seeders\KeralaPolytechnicProfileSeeder;
use App\Modules\Organisation\Models\Regulation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function () {
    $this->purgeAllTenantDatabases();
    $this->provisioner = app(TenantProvisioner::class);
    $this->tenantContext = app(TenantContext::class);

    $this->tenant = $this->provisioner->provision('tenant_etl_full', 'ETL College', 'etlfull.test', 'cloud');
    $this->tenantContext->setTenant($this->tenant);

    License::where('tenant_id', $this->tenant->id)->update([
        'modules' => ['academics', 'attendance', 'mentoring', 'communication', 'leave', 'assessment', 'office'],
    ]);

    app(RbacBaselineSeeder::class)->run();
    app(KeralaPolytechnicProfileSeeder::class)->run();
    Artisan::call('permissions:sync');

    $regulationId = Regulation::firstOrFail()->id;
    $schemeId = (string) Str::ulid();
    DB::connection('tenant')->table('assessment_schemes')->insert([
        'id' => $schemeId,
        'regulation_id' => $regulationId,
        'code' => 'r21_theory_etl',
        'name' => 'R21 Theory ETL Scheme',
        'course_type' => 'theory',
        'max_cia' => 50.00,
        'max_ese' => 75.00,
        'max_total' => 125.00,
        'pass_rules_json' => json_encode(['min_cia' => 20.0, 'min_ese' => 30.0, 'min_total' => 50.0]),
        'rounding_rule_json' => json_encode(['mode' => 'round_half_up', 'step' => 1.0]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::connection('tenant')->table('assessment_components')->insert([
        'id' => (string) Str::ulid(),
        'assessment_scheme_id' => $schemeId,
        'code' => 'tests',
        'name' => 'Internal Tests',
        'weight_max' => 40.00,
        'entry_mode' => 'item_average',
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

afterEach(function () {
    $this->tenantContext->forget();
    $this->purgeAllTenantDatabases();
});

test('college-agnostic legacy SQL dump ETL inspects, dry-runs, commits 3 waves with quarantine, and is idempotent', function () {
    $legacyBcrypt = password_hash('OrigLegacyPass@99', PASSWORD_BCRYPT);

    $sql = <<<SQL
CREATE TABLE `class_management` (`classroom_id` varchar(50), `branch` varchar(50), `batch_year` varchar(20), `current_semester` int);
INSERT INTO `class_management` VALUES
('CLS_CE_S1','Civil Engineering','2026-2027',3),
('CLS_BAD','Unknown Legacy Dept','2026-2027',1);

CREATE TABLE `r26_class_management` (`classroom_id` varchar(50), `branch` varchar(50), `batch_year` varchar(20), `current_semester` int);
INSERT INTO `r26_class_management` VALUES
('CLS_R26_CE_S1','Civil Engineering','2026-2027',1);

CREATE TABLE `staff_profiles` (`id` int, `mobile_no` varchar(20), `name` varchar(100), `email` varchar(100), `branch` varchar(50), `designation` varchar(50), `password` varchar(255), `account_status` varchar(20));
INSERT INTO `staff_profiles` VALUES
(1,'9900112233','Prof. Tester','tester@etl.test','Civil Engineering','Lecturer','{$legacyBcrypt}','active');

CREATE TABLE `students` (`reg_no` varchar(50), `adm_no` varchar(50), `name` varchar(100), `email` varchar(100), `phone` varchar(20), `branch` varchar(50), `admission_year` int, `admission_type` varchar(20), `roll_no` int, `classroom_id` varchar(50), `sbte_reg_no` varchar(50), `password` varchar(255));
INSERT INTO `students` VALUES
('2601001','ADM2601','Student Alpha','alpha@etl.test','9911223344','Civil Engineering',2026,'Regular',1,'CLS_CE_S1','SBTE2601','{$legacyBcrypt}'),
('2601002','ADM2602','Student Unmapped','bad@etl.test','9911223355','Unknown Legacy Dept',2026,'Regular',2,'CLS_BAD',NULL,NULL);

CREATE TABLE `syllabus_registry` (`subject_code` varchar(32), `revision_year` varchar(20), `subject_name` varchar(180), `credits` decimal(4,1));
INSERT INTO `syllabus_registry` VALUES
('CE101','REV2021','Engineering Mechanics',4.0),
('CE2601','REV2026','R26 Applied Mechanics',4.0);

CREATE TABLE `batch_subjects` (`id` int, `classroom_id` varchar(50), `semester` int, `academic_year` varchar(32), `subject_code` varchar(32), `subject_name` varchar(180), `subject_type` varchar(32), `syllabus_revision_code` varchar(20));
INSERT INTO `batch_subjects` VALUES
(10,'CLS_CE_S1',3,'2026-2027','CE101','Engineering Mechanics','Theory','REV2021'),
(11,'CLS_R26_CE_S1',1,'2026-2027','CE2601','R26 Applied Mechanics','Practicum Courses','REV2026');

CREATE TABLE `subject_staff_assignments` (`id` int, `batch_subject_id` int, `staff_mobile_no` varchar(20));
INSERT INTO `subject_staff_assignments` VALUES (100,10,'9900112233'),(101,11,'9900112233');

CREATE TABLE `class_logs_attendance` (`id` int, `batch_subject_id` int, `date` date, `period` int, `topics_covered` text, `recorded_by` varchar(20));
INSERT INTO `class_logs_attendance` VALUES (200,10,'2026-08-01',1,'Force Systems','9900112233');

CREATE TABLE `student_attendance` (`id` int, `reg_no` varchar(50), `subject_code` varchar(32), `date` date, `status` varchar(20));
INSERT INTO `student_attendance` VALUES (300,'2601001','CE101','2026-08-01','present');

CREATE TABLE `tutor_special_attendances` (`id` int, `classroom_id` varchar(50), `reg_no` varchar(50), `date` date, `hours` int, `category` varchar(40), `reason` varchar(200), `recorded_by` varchar(20));
INSERT INTO `tutor_special_attendances` VALUES (400,'CLS_CE_S1','2601001','2026-08-02',2,'NCC','Parade duty','9900112233');

CREATE TABLE `academic_marks` (`mark_id` int, `reg_no` varchar(50), `subject_code` varchar(32), `batch_subject_id` int, `category` varchar(40), `max_marks` decimal(6,2), `marks_obtained` decimal(6,2), `entered_by` varchar(20));
INSERT INTO `academic_marks` VALUES (500,'2601001','CE101',10,'Series 1',50.00,42.50,'9900112233');

CREATE TABLE `r26_theory_evaluations` (`id` int, `batch_subject_id` int, `reg_no` varchar(50), `attendance_pct` decimal(5,2), `attendance_override_pct` decimal(5,2), `attendance_mark_5` decimal(6,2), `ca1_15` decimal(6,2), `series_1_50` decimal(6,2), `series_1_absent` int, `series_2_50` decimal(6,2), `series_2_absent` int, `total_cia_40` decimal(6,2), `ese_mark_60` decimal(6,2), `total_marks_100` decimal(6,2));
INSERT INTO `r26_theory_evaluations` VALUES (800,11,'2601001',88.50,NULL,4.00,14.00,44.00,0,46.00,0,36.00,52.00,88.00);

CREATE TABLE `r26_practicum_series_theory` (`id` int, `batch_subject_id` int, `series_no` varchar(32), `reg_no` varchar(50), `part_a_score` decimal(6,2), `part_b_score` decimal(6,2), `part_c_score` decimal(6,2), `total_score_50` decimal(6,2), `is_absent` int);
INSERT INTO `r26_practicum_series_theory` VALUES (900,11,'Series 1','2601001',10.0,15.0,18.0,43.0,0);

CREATE TABLE `r26_practicum_series_practical` (`id` int, `batch_subject_id` int, `series_no` varchar(32), `reg_no` varchar(50), `writeup_procedure` decimal(6,2), `setup_execution` decimal(6,2), `observation_result` decimal(6,2), `viva_voce` decimal(6,2), `record_completion` decimal(6,2), `total_score_40` decimal(6,2), `is_absent` int);
INSERT INTO `r26_practicum_series_practical` VALUES (950,11,'Test 1','2601001',8.0,8.0,8.0,7.0,7.0,38.0,0);

CREATE TABLE `tutor_diaries` (`diary_id` int, `reg_no` varchar(50), `date` date, `category` varchar(50), `discussion_notes` text, `action_taken` text, `logged_by` varchar(20), `entry_source` varchar(20), `approval_status` varchar(20));
INSERT INTO `tutor_diaries` VALUES (600,'2601001','2026-08-03','Academic','Strong progress','Encourage lab practice','9900112233','staff','approved');

CREATE TABLE `staff_leave_requests` (`id` int, `leave_code` varchar(32), `staff_mobile` varchar(20), `department` varchar(50), `leave_type` varchar(20), `from_date` date, `to_date` date, `session_type` varchar(20), `total_days` decimal(4,1), `reason` text, `overall_status` varchar(32));
INSERT INTO `staff_leave_requests` VALUES (700,'LEG-LV-700','9900112233','Civil Engineering','CL','2026-08-05','2026-08-05','full_day',1.0,'Family function','approved');

CREATE TABLE `system_settings` (`key` varchar(80), `value` text);
INSERT INTO `system_settings` VALUES ('legacy_college_code','DEMO_POLY');
SQL;

    $dumpPath = tempnam(sys_get_temp_dir(), 'legacy_dump_').'.sql';
    $mappingPath = tempnam(sys_get_temp_dir(), 'legacy_map_').'.json';
    $reportPath = tempnam(sys_get_temp_dir(), 'legacy_rep_').'.json';

    file_put_contents($dumpPath, $sql);
    file_put_contents($mappingPath, json_encode([
        'branch_to_department' => [
            'Civil Engineering' => 'CE',
        ],
        'designation_to_role' => [
            'Lecturer' => 'lecturer',
        ],
        'subject_type_map' => [
            'Theory' => 'theory',
            'Practicum Courses' => 'practicum',
        ],
        'leave_type_map' => [
            'CL' => 'cl',
        ],
        'regulation_map' => [
            'REV2021' => 'REV2021',
            'REV2026' => 'REV2026',
        ],
        'options' => [
            'default_password' => 'StagingTest@123!',
            'override_passwords' => true,
            'must_change_password' => false,
        ],
    ]));

    try {
        // 1. Inspect command
        $inspectExit = Artisan::call('etl:legacy-inspect', [
            '--file' => $dumpPath,
        ]);
        expect($inspectExit)->toBe(0);

        // 2. Dry run must not write rows
        $dryExit = Artisan::call('etl:legacy-import', [
            '--file' => $dumpPath,
            '--mapping' => $mappingPath,
            '--tenant' => 'tenant_etl_full',
            '--dry-run' => true,
            '--report' => $reportPath,
        ]);
        expect($dryExit)->toBe(0);

        $this->tenantContext->setTenant($this->tenant);
        expect(DB::connection('tenant')->table('students')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('etl_id_mappings')->count())->toBe(0);

        $dryReport = json_decode((string) file_get_contents($reportPath), true);
        expect($dryReport['stats']['batches']['created'])->toBe(2)
            ->and($dryReport['stats']['batches']['quarantined'])->toBe(1)
            ->and($dryReport['stats']['students']['created'])->toBe(1)
            ->and($dryReport['stats']['students']['quarantined'])->toBe(1);

        // 3. Commit run imports all 3 waves (including R26 evaluations, semester lookup, and override passwords)
        $commitExit = Artisan::call('etl:legacy-import', [
            '--file' => $dumpPath,
            '--mapping' => $mappingPath,
            '--tenant' => 'tenant_etl_full',
            '--commit' => true,
            '--confirm-tenant' => 'tenant_etl_full',
            '--report' => $reportPath,
        ]);
        expect($commitExit)->toBe(0);

        $this->tenantContext->setTenant($this->tenant);
        expect(DB::connection('tenant')->table('batches')->count())->toBe(2)
            ->and(DB::connection('tenant')->table('students')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('batch_enrollments')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('courses')->where('code', 'CE101')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('courses')->where('code', 'CE2601')->where('course_type', 'practicum')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('course_offerings')->count())->toBe(2)
            ->and(DB::connection('tenant')->table('course_assignments')->count())->toBe(2)
            ->and(DB::connection('tenant')->table('attendance_sessions')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('attendance_records')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('special_attendances')->where('semester', 3)->count())->toBe(1)
            ->and(DB::connection('tenant')->table('cia_summaries')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('assessment_scores')->count())->toBe(5)
            ->and(DB::connection('tenant')->table('mentoring_diaries')->where('semester', 3)->count())->toBe(1)
            ->and(DB::connection('tenant')->table('staff_leave_requests')->where('leave_code', 'LEG-LV-700')->count())->toBe(1)
            ->and(DB::connection('tenant')->table('office_settings')->where('key', 'legacy_college_code')->value('value'))->toBe('DEMO_POLY')
            ->and(DB::connection('tenant')->table('etl_runs')->where('kind', 'legacy_full')->where('status', 'completed')->count())->toBe(1);

        $staffUser = DB::connection('tenant')->table('users')->where('mobile', '9900112233')->first();
        expect($staffUser)->not->toBeNull()
            ->and(Hash::check('StagingTest@123!', (string) $staffUser->password))->toBeTrue();

        // 4. Sync original legacy passwords back cleanly
        $syncExit = Artisan::call('etl:legacy-import', [
            '--file' => $dumpPath,
            '--tenant' => 'tenant_etl_full',
            '--commit' => true,
            '--confirm-tenant' => 'tenant_etl_full',
            '--sync-passwords' => true,
        ]);
        expect($syncExit)->toBe(0);

        $this->tenantContext->setTenant($this->tenant);
        $restoredStaff = DB::connection('tenant')->table('users')->where('mobile', '9900112233')->first();
        $restoredStudent = DB::connection('tenant')->table('users')->where('registration_number', '2601001')->first();
        expect(password_verify('OrigLegacyPass@99', (string) $restoredStaff?->password))->toBeTrue()
            ->and(password_verify('OrigLegacyPass@99', (string) $restoredStudent?->password))->toBeTrue();

        // 5. Re-running commit is 100% idempotent (0 new rows created)
        $recommitExit = Artisan::call('etl:legacy-import', [
            '--file' => $dumpPath,
            '--mapping' => $mappingPath,
            '--tenant' => 'tenant_etl_full',
            '--commit' => true,
            '--confirm-tenant' => 'tenant_etl_full',
            '--report' => $reportPath,
        ]);
        expect($recommitExit)->toBe(0);

        $reReport = json_decode((string) file_get_contents($reportPath), true);
        expect($reReport['stats']['batches']['created'])->toBe(0)
            ->and($reReport['stats']['batches']['skipped_existing'])->toBe(2)
            ->and($reReport['stats']['students']['created'])->toBe(0)
            ->and($reReport['stats']['students']['skipped_existing'])->toBe(1)
            ->and($reReport['stats']['assessment_scores']['created'])->toBe(0)
            ->and($reReport['stats']['assessment_scores']['skipped_existing'])->toBe(1);
    } finally {
        @unlink($dumpPath);
        @unlink($mappingPath);
        @unlink($reportPath);
    }
});
