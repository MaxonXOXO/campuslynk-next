<?php

declare(strict_types=1);

namespace App\Support\LegacyEtl;

/**
 * Read-only profiler for legacy MariaDB SQL dumps.
 *
 * Emits table row counts, distinct categorical values, data-quality anomalies,
 * and a blank-canvas draft mapping profile usable by any institution.
 */
final class LegacyDumpInspector
{
    /**
     * @var list<string>
     */
    private const CORE_LEGACY_TABLES = [
        'class_management',
        'r26_class_management',
        'staff_profiles',
        'students',
        'syllabus_registry',
        'batch_subjects',
        'subject_staff_assignments',
        'class_logs_attendance',
        'student_attendance',
        'tutor_special_attendances',
        'academic_marks',
        'r26_theory_evaluations',
        'r26_practicum_series_theory',
        'r26_practicum_series_practical',
        'tutor_diaries',
        'staff_leave_requests',
        'system_settings',
    ];

    public function __construct(
        private readonly SqlDumpReader $reader,
    ) {}

    /**
     * Inspect the SQL dump and return audit metrics plus a draft mapping profile.
     *
     * @return array{
     *     tables_total: int,
     *     table_counts: array<string, int>,
     *     distinct: array<string, list<string>>,
     *     anomalies: array<string, mixed>,
     *     draft_mapping: array<string, mixed>
     * }
     */
    public function inspect(string $filePath): array
    {
        $allTables = $this->reader->listTables($filePath);
        $tableCounts = [];

        foreach (self::CORE_LEGACY_TABLES as $table) {
            if (! array_key_exists($table, $allTables)) {
                $tableCounts[$table] = 0;

                continue;
            }

            $count = 0;
            foreach ($this->reader->streamTable($filePath, $table) as $_) {
                $count++;
            }
            $tableCounts[$table] = $count;
        }

        $branches = [];
        $designations = [];
        $subjectTypes = [];
        $leaveTypes = [];
        $academicYears = [];
        $revisionYears = [];
        $classrooms = [];

        // Classrooms
        foreach (['class_management', 'r26_class_management'] as $classTable) {
            if (($tableCounts[$classTable] ?? 0) > 0) {
                foreach ($this->reader->streamTable($filePath, $classTable) as $row) {
                    $branch = $this->cleanString($row['branch'] ?? null);
                    if ($branch !== null) {
                        $branches[$branch] = true;
                    }
                    $cid = $this->cleanString($row['classroom_id'] ?? null);
                    if ($cid !== null) {
                        $classrooms[$cid] = [
                            'source' => $classTable,
                            'branch' => $branch,
                            'batch_year' => $this->cleanString($row['batch_year'] ?? null),
                            'semester' => $row['current_semester'] ?? null,
                        ];
                    }
                }
            }
        }

        // Staff profiles
        $staffMobilesSeen = [];
        $staffEmailsSeen = [];
        $duplicateStaffMobiles = [];
        $duplicateStaffEmails = [];
        $staffMissingBranch = 0;

        if (($tableCounts['staff_profiles'] ?? 0) > 0) {
            foreach ($this->reader->streamTable($filePath, 'staff_profiles') as $row) {
                $branch = $this->cleanString($row['branch'] ?? null);
                if ($branch !== null) {
                    $branches[$branch] = true;
                } else {
                    $staffMissingBranch++;
                }

                $designation = $this->cleanString($row['designation'] ?? null);
                if ($designation !== null) {
                    $designations[$designation] = true;
                }

                $mobile = $this->cleanString($row['mobile_no'] ?? null);
                if ($mobile !== null) {
                    if (isset($staffMobilesSeen[$mobile])) {
                        $duplicateStaffMobiles[$mobile] = true;
                    }
                    $staffMobilesSeen[$mobile] = true;
                }

                $email = $this->cleanLower($row['email'] ?? null);
                if ($email !== null) {
                    if (isset($staffEmailsSeen[$email])) {
                        $duplicateStaffEmails[$email] = true;
                    }
                    $staffEmailsSeen[$email] = true;
                }
            }
        }

        // Students
        $studentRegsSeen = [];
        $studentAdmsSeen = [];
        $studentEmailsSeen = [];
        $duplicateStudentRegs = [];
        $duplicateStudentAdms = [];
        $duplicateStudentEmails = [];
        $studentsMissingBranch = 0;
        $studentsUnknownClassroom = [];

        if (($tableCounts['students'] ?? 0) > 0) {
            foreach ($this->reader->streamTable($filePath, 'students') as $row) {
                $branch = $this->cleanString($row['branch'] ?? null);
                if ($branch !== null) {
                    $branches[$branch] = true;
                } else {
                    $studentsMissingBranch++;
                }

                $reg = $this->cleanString($row['reg_no'] ?? null);
                if ($reg !== null) {
                    if (isset($studentRegsSeen[$reg])) {
                        $duplicateStudentRegs[$reg] = true;
                    }
                    $studentRegsSeen[$reg] = true;
                }

                $adm = $this->cleanString($row['adm_no'] ?? null);
                if ($adm !== null) {
                    if (isset($studentAdmsSeen[$adm])) {
                        $duplicateStudentAdms[$adm] = true;
                    }
                    $studentAdmsSeen[$adm] = true;
                }

                $email = $this->cleanLower($row['email'] ?? null);
                if ($email !== null) {
                    if (isset($studentEmailsSeen[$email])) {
                        $duplicateStudentEmails[$email] = true;
                    }
                    $studentEmailsSeen[$email] = true;
                }

                $cid = $this->cleanString($row['classroom_id'] ?? null);
                if ($cid !== null && ! isset($classrooms[$cid])) {
                    $studentsUnknownClassroom[$cid] = ($studentsUnknownClassroom[$cid] ?? 0) + 1;
                }
            }
        }

        // Syllabus registry
        if (($tableCounts['syllabus_registry'] ?? 0) > 0) {
            foreach ($this->reader->streamTable($filePath, 'syllabus_registry') as $row) {
                $rev = $this->cleanString($row['revision_year'] ?? null);
                if ($rev !== null) {
                    $revisionYears[$rev] = true;
                }
            }
        }

        // Batch subjects
        if (($tableCounts['batch_subjects'] ?? 0) > 0) {
            foreach ($this->reader->streamTable($filePath, 'batch_subjects') as $row) {
                $stype = $this->cleanString($row['subject_type'] ?? null);
                if ($stype !== null) {
                    $subjectTypes[$stype] = true;
                }
                $ay = $this->cleanString($row['academic_year'] ?? null);
                if ($ay !== null) {
                    $academicYears[$ay] = true;
                }
                $rev = $this->cleanString($row['syllabus_revision_code'] ?? null);
                if ($rev !== null) {
                    $revisionYears[$rev] = true;
                }
            }
        }

        // Leave requests
        if (($tableCounts['staff_leave_requests'] ?? 0) > 0) {
            foreach ($this->reader->streamTable($filePath, 'staff_leave_requests') as $row) {
                $lt = $this->cleanString($row['leave_type'] ?? null);
                if ($lt !== null) {
                    $leaveTypes[$lt] = true;
                }
                $dept = $this->cleanString($row['department'] ?? null);
                if ($dept !== null) {
                    $branches[$dept] = true;
                }
            }
        }

        $branchList = array_map('strval', array_keys($branches));
        sort($branchList);
        $designationList = array_map('strval', array_keys($designations));
        sort($designationList);
        $subjectTypeList = array_map('strval', array_keys($subjectTypes));
        sort($subjectTypeList);
        $leaveTypeList = array_map('strval', array_keys($leaveTypes));
        sort($leaveTypeList);
        $academicYearList = array_map('strval', array_keys($academicYears));
        sort($academicYearList);
        $revisionYearList = array_map('strval', array_keys($revisionYears));
        sort($revisionYearList);

        $draftMapping = $this->buildDraftMapping(
            $branchList,
            $designationList,
            $subjectTypeList,
            $leaveTypeList,
            $revisionYearList,
            $academicYearList
        );

        return [
            'tables_total' => count($allTables),
            'table_counts' => $tableCounts,
            'distinct' => [
                'branches' => $branchList,
                'designations' => $designationList,
                'subject_types' => $subjectTypeList,
                'leave_types' => $leaveTypeList,
                'academic_years' => $academicYearList,
                'revision_years' => $revisionYearList,
                'classrooms_count' => [sprintf('%d', count($classrooms))],
            ],
            'anomalies' => [
                'duplicate_staff_mobiles' => array_map('strval', array_keys($duplicateStaffMobiles)),
                'duplicate_staff_emails' => array_map('strval', array_keys($duplicateStaffEmails)),
                'staff_missing_branch_count' => $staffMissingBranch,
                'duplicate_student_reg_nos' => array_map('strval', array_keys($duplicateStudentRegs)),
                'duplicate_student_adm_nos' => array_map('strval', array_keys($duplicateStudentAdms)),
                'duplicate_student_emails' => array_map('strval', array_keys($duplicateStudentEmails)),
                'students_missing_branch_count' => $studentsMissingBranch,
                'students_unknown_classroom_ids' => $studentsUnknownClassroom,
            ],
            'draft_mapping' => $draftMapping,
        ];
    }

    /**
     * @param  list<string>  $branches
     * @param  list<string>  $designations
     * @param  list<string>  $subjectTypes
     * @param  list<string>  $leaveTypes
     * @param  list<string>  $revisionYears
     * @param  list<string>  $academicYears
     * @return array<string, mixed>
     */
    private function buildDraftMapping(
        array $branches,
        array $designations,
        array $subjectTypes,
        array $leaveTypes,
        array $revisionYears,
        array $academicYears,
    ): array {
        $branchToDepartment = [];
        foreach ($branches as $branch) {
            $upper = strtoupper($branch);
            $branchToDepartment[$branch] = match ($upper) {
                'ADMIN', 'ADMINISTRATION' => 'ADM',
                default => $upper,
            };
        }

        $designationToRole = [];
        foreach ($designations as $des) {
            $lower = strtolower($des);
            $designationToRole[$des] = match (true) {
                str_contains($lower, 'principal') => 'principal',
                str_contains($lower, 'coordinator') => 'academic_coordinator',
                str_contains($lower, 'hod'), str_contains($lower, 'head') => 'hod',
                str_contains($lower, 'tutor') => 'tutor',
                str_contains($lower, 'mentor') => 'mentor',
                str_contains($lower, 'office'), str_contains($lower, 'clerk'), str_contains($lower, 'superintendent') => 'sf_office',
                default => 'lecturer',
            };
        }

        $subjectTypeMap = [];
        foreach ($subjectTypes as $stype) {
            $lower = strtolower($stype);
            $subjectTypeMap[$stype] = match (true) {
                str_contains($lower, 'practicum') => 'practicum',
                str_contains($lower, 'practical'), str_contains($lower, 'lab') => 'practical',
                str_contains($lower, 'workshop') => 'workshop',
                str_contains($lower, 'drawing') => 'drawing',
                str_contains($lower, 'seminar') => 'seminar',
                str_contains($lower, 'project') => 'project',
                str_contains($lower, 'language'), str_contains($lower, 'english') => 'language',
                str_contains($lower, 'activity'), str_contains($lower, 'life') => 'activity',
                str_contains($lower, 'audit') => 'audit',
                default => 'theory',
            };
        }

        $leaveTypeMap = [];
        foreach ($leaveTypes as $lt) {
            $lower = strtolower($lt);
            $leaveTypeMap[$lt] = match (true) {
                str_contains($lower, 'ccl') => 'ccl',
                str_contains($lower, 'duty'), str_contains($lower, 'od') => 'duty',
                str_contains($lower, 'med') => 'medical',
                str_contains($lower, 'special') => 'special',
                str_contains($lower, 'lop'), str_contains($lower, 'loss') => 'lop',
                default => 'cl',
            };
        }

        $regulationMap = [
            'r21' => 'REV2021',
            'rev2021' => 'REV2021',
            '2021' => 'REV2021',
            'r26' => 'REV2026',
            'rev2026' => 'REV2026',
            '2026' => 'REV2026',
        ];
        foreach ($revisionYears as $rev) {
            $lower = strtolower($rev);
            if (! isset($regulationMap[$lower])) {
                $regulationMap[$lower] = str_contains($lower, '26') ? 'REV2026' : 'REV2021';
            }
        }

        return [
            'branch_to_department' => $branchToDepartment,
            'designation_to_role' => $designationToRole,
            'subject_type_map' => $subjectTypeMap,
            'leave_type_map' => $leaveTypeMap,
            'regulation_map' => $regulationMap,
            'classroom_overrides' => [],
            'options' => [
                'default_academic_year_label' => $academicYears[0] ?? null,
                'default_department_code' => null,
                'default_password' => 'ChangeMe@123!',
                'override_passwords' => false,
                'must_change_password' => true,
                'skip_system_settings' => false,
            ],
        ];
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
}
