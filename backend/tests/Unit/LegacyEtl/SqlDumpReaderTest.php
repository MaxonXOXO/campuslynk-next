<?php

declare(strict_types=1);

use App\Support\LegacyEtl\LegacyDumpInspector;
use App\Support\LegacyEtl\SqlDumpReader;

function createTempSqlFixture(string $sql): string
{
    $path = tempnam(sys_get_temp_dir(), 'legacy_etl_unit_').'.sql';
    file_put_contents($path, $sql);

    return $path;
}

test('SqlDumpReader parses multi-line and single-line inserts with escaped quotes, json, and nulls', function () {
    $sql = <<<'SQL'
CREATE TABLE `students` (
  `reg_no` varchar(50) NOT NULL,
  `adm_no` varchar(50) NOT NULL,
  `name` varchar(120) NOT NULL,
  `branch` varchar(50) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `roll_no` int DEFAULT NULL
);

INSERT INTO `students` VALUES
('REG001','ADM001','O\'Brien, John','CE','[{"k":"val (1)"}]',1),
('REG002','ADM002','Mary''s Kid',NULL,'line1\nline2',NULL);

INSERT INTO `students` (`reg_no`, `adm_no`, `name`, `branch`, `notes`, `roll_no`) VALUES ('REG003','ADM003','Bob','ME',NULL,3);
SQL;

    $path = createTempSqlFixture($sql);

    try {
        $reader = new SqlDumpReader;
        $tables = $reader->listTables($path);

        expect($tables)->toHaveKey('students')
            ->and($tables['students'])->toBe(['reg_no', 'adm_no', 'name', 'branch', 'notes', 'roll_no']);

        $rows = iterator_to_array($reader->streamTable($path, 'students'));

        expect($rows)->toHaveCount(3)
            ->and($rows[0]['name'])->toBe("O'Brien, John")
            ->and($rows[0]['notes'])->toBe('[{"k":"val (1)"}]')
            ->and($rows[0]['roll_no'])->toBe(1)
            ->and($rows[1]['name'])->toBe("Mary's Kid")
            ->and($rows[1]['branch'])->toBeNull()
            ->and($rows[1]['notes'])->toBe("line1\nline2")
            ->and($rows[1]['roll_no'])->toBeNull()
            ->and($rows[2]['reg_no'])->toBe('REG003')
            ->and($rows[2]['roll_no'])->toBe(3);
    } finally {
        @unlink($path);
    }
});

test('SqlDumpReader parses single-line CREATE TABLE definitions with precision decimals', function () {
    $sql = <<<'SQL'
CREATE TABLE `class_management` (`classroom_id` varchar(50), `branch` varchar(50), `credits` decimal(4,1), `current_semester` int);
INSERT INTO `class_management` VALUES ('CLS_1','CE',3.5,2);
SQL;

    $path = createTempSqlFixture($sql);

    try {
        $reader = new SqlDumpReader;
        $tables = $reader->listTables($path);

        expect($tables['class_management'])->toBe(['classroom_id', 'branch', 'credits', 'current_semester']);

        $rows = iterator_to_array($reader->streamTable($path, 'class_management'));
        expect($rows)->toHaveCount(1)
            ->and($rows[0])->toBe([
                'classroom_id' => 'CLS_1',
                'branch' => 'CE',
                'credits' => 3.5,
                'current_semester' => 2,
            ]);
    } finally {
        @unlink($path);
    }
});

test('LegacyDumpInspector detects anomalies and builds college-agnostic draft mapping', function () {
    $sql = <<<'SQL'
CREATE TABLE `class_management` (
  `classroom_id` varchar(50),
  `branch` varchar(50),
  `batch_year` varchar(20),
  `current_semester` int
);
INSERT INTO `class_management` VALUES ('CLS_CE_1','Civil Engineering','2025-2026',3);

CREATE TABLE `staff_profiles` (
  `id` int,
  `mobile_no` varchar(20),
  `name` varchar(100),
  `email` varchar(100),
  `branch` varchar(50),
  `designation` varchar(50)
);
INSERT INTO `staff_profiles` VALUES
(1,'9876543210','Alice HOD','alice@college.test','Civil Engineering','HOD'),
(2,'9876543210','Dup Mobile',NULL,NULL,'Lecturer');

CREATE TABLE `students` (
  `reg_no` varchar(50),
  `adm_no` varchar(50),
  `name` varchar(100),
  `email` varchar(100),
  `branch` varchar(50),
  `classroom_id` varchar(50)
);
INSERT INTO `students` VALUES
('R001','A001','S1','s1@college.test','Civil Engineering','CLS_CE_1'),
('R001','A002','S2','s1@college.test','Civil Engineering','UNKNOWN_CLS');
SQL;

    $path = createTempSqlFixture($sql);

    try {
        $inspector = new LegacyDumpInspector(new SqlDumpReader);
        $report = $inspector->inspect($path);

        expect($report['table_counts']['class_management'])->toBe(1)
            ->and($report['table_counts']['staff_profiles'])->toBe(2)
            ->and($report['table_counts']['students'])->toBe(2)
            ->and($report['distinct']['branches'])->toBe(['Civil Engineering'])
            ->and($report['distinct']['designations'])->toBe(['HOD', 'Lecturer'])
            ->and($report['anomalies']['duplicate_staff_mobiles'])->toBe(['9876543210'])
            ->and($report['anomalies']['staff_missing_branch_count'])->toBe(1)
            ->and($report['anomalies']['duplicate_student_reg_nos'])->toBe(['R001'])
            ->and($report['anomalies']['duplicate_student_emails'])->toBe(['s1@college.test'])
            ->and($report['anomalies']['students_unknown_classroom_ids'])->toBe(['UNKNOWN_CLS' => 1])
            ->and($report['draft_mapping']['designation_to_role']['HOD'])->toBe('hod');
    } finally {
        @unlink($path);
    }
});
