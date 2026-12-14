-- Fabricated MariaDB fixture for Legacy Student ETL CI tests.
-- Contains ZERO real student or staff data.

CREATE TABLE IF NOT EXISTS `class_management` (
  `classroom_id` varchar(50) NOT NULL,
  `branch` varchar(50) NOT NULL,
  `batch_year` int(11) NOT NULL,
  `current_semester` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`classroom_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `r26_class_management` (
  `classroom_id` varchar(50) NOT NULL,
  `branch` varchar(50) NOT NULL,
  `batch_year` int(11) NOT NULL,
  `current_semester` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`classroom_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `students` (
  `reg_no` varchar(50) NOT NULL,
  `adm_no` varchar(50) NOT NULL,
  `application_no` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password` varchar(255) NOT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `phone` varchar(15) DEFAULT NULL,
  `branch` varchar(50) NOT NULL,
  `admission_year` int(11) NOT NULL,
  `date_of_joining` date DEFAULT NULL,
  `admission_type` varchar(50) NOT NULL DEFAULT 'Regular',
  `quota` varchar(255) DEFAULT NULL,
  `photo_url` text DEFAULT NULL,
  `roll_no` int(11) DEFAULT NULL,
  `date_of_birth` date DEFAULT NULL,
  `classroom_id` varchar(50) DEFAULT NULL,
  `semester` int(11) NOT NULL DEFAULT 1,
  `status` varchar(50) NOT NULL DEFAULT 'Pending',
  `academic_status` varchar(50) NOT NULL DEFAULT 'Active',
  `status_notes` text DEFAULT NULL,
  `placement_details` text DEFAULT NULL,
  `higher_studies_remark` text DEFAULT NULL,
  `sbte_reg_no` varchar(50) DEFAULT NULL,
  `mentor_mobile_no` varchar(15) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `annual_income` varchar(50) DEFAULT NULL,
  `residential_status` enum('Day Scholar','Hosteller') NOT NULL DEFAULT 'Day Scholar',
  `guardian_name` varchar(100) DEFAULT NULL,
  `guardian_address` text DEFAULT NULL,
  `guardian_relationship` varchar(50) DEFAULT NULL,
  `guardian_mobile` varchar(20) DEFAULT NULL,
  `scholarships` text DEFAULT NULL,
  `is_fee_waiver` tinyint(1) NOT NULL DEFAULT 0,
  `profile_verified_at` timestamp NULL DEFAULT NULL,
  `profile_verified_by` varchar(15) DEFAULT NULL,
  PRIMARY KEY (`reg_no`),
  UNIQUE KEY `students_adm_no_unique` (`adm_no`),
  UNIQUE KEY `students_email_unique` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `class_management` (`classroom_id`, `branch`, `batch_year`, `current_semester`) VALUES
('AU_2024_2027', 'AU', 2024, 6),
('ME_2025_2028', 'ME', 2025, 4);

INSERT INTO `r26_class_management` (`classroom_id`, `branch`, `batch_year`, `current_semester`) VALUES
('CE_2026_2029', 'CE', 2026, 2);

INSERT INTO `students` (
  `reg_no`, `adm_no`, `name`, `email`, `password`, `phone`, `branch`,
  `admission_year`, `date_of_joining`, `admission_type`, `quota`, `roll_no`,
  `date_of_birth`, `classroom_id`, `semester`, `status`, `sbte_reg_no`,
  `guardian_name`, `guardian_relationship`, `guardian_mobile`
) VALUES
-- 1. Slashed adm_no, +91 phone with spaces, spaced guardian_mobile, synthetic email
('24AU1001', '1001/24', 'Fixture Student One', '1001@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000000', '+91 90000 00001', 'AU', 2024, '2024-07-01', 'Regular', 'GN', 1, '2006-01-15', 'AU_2024_2027', 6, 'Approved', 'SBTE_FIX_01', 'Fixture Guardian', 'Father', '90000 00002'),
-- 2. LET student in regular cohort with L suffix, leading-0 phone, real email
('24AU1002L', '1002/25', 'Fixture LET Two', 'fixture.let2@example.test', 'plaintext123', '09000000003', 'AU', 2025, '2025-07-01', 'LET', 'FW', 2, '2005-03-20', 'AU_2024_2027', 6, 'Approved', 'SBTE_FIX_02', NULL, NULL, NULL),
-- 3. Duplicate SBTE row A + malformed 8-digit phone
('24AU1003', '1003/24', 'Fixture Dup SBTE A', '1003@carmelpoly.in', 'plainpass', '90000001', 'AU', 2024, NULL, 'Regular', NULL, 3, NULL, 'AU_2024_2027', 6, 'Approved', 'SBTE_DUP_99', NULL, NULL, NULL),
-- 4. Duplicate SBTE row B + Suspended status
('24AU1004', '1004/24', 'Fixture Dup SBTE B', '1004@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000001', NULL, 'AU', 2024, NULL, 'Regular', 'MG', 4, NULL, 'AU_2024_2027', 6, 'Suspended', 'SBTE_DUP_99', NULL, NULL, NULL),
-- 5. Pending status + colliding real email (collides with existing DB user in test) + empty roll_no
('25ME2001', '2001/25', 'Fixture Pending Five', 'existing.staff@students-etl.test', 'carmel2026', NULL, 'ME', 2025, NULL, 'Regular', 'SC', NULL, NULL, 'ME_2025_2028', 4, 'Pending', NULL, NULL, NULL, NULL),
-- 6. Roll number collision (roll_no=1 in ME_2025_2028) + unslashed adm_no
('25ME2002', '2002', 'Fixture Roll Collide Six', '2002@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000002', '9000000006', 'ME', 2025, NULL, 'Regular', NULL, 1, NULL, 'ME_2025_2028', 4, 'Approved', NULL, NULL, NULL, NULL),
-- 7. Duplicate roll_no=1 in ME_2025_2028
('25ME2003', '2003/25', 'Fixture Roll Collide Seven', '2003@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000003', NULL, 'ME', 2025, NULL, 'Regular', NULL, 1, NULL, 'ME_2025_2028', 4, 'Approved', NULL, NULL, NULL, NULL),
-- 8. R26 Sem 2 student with empty SBTE & empty phone
('26CE3001', '3001/26', 'Fixture R26 Eight', '3001@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000004', NULL, 'CE', 2026, '2026-07-01', 'Regular', 'GN', 1, '2008-06-10', 'CE_2026_2029', 2, 'Approved', NULL, NULL, NULL, NULL),
-- 9. Quarantined: blank name
('26CE3002', '3002/26', '   ', '3002@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000005', NULL, 'CE', 2026, NULL, 'Regular', NULL, 2, NULL, 'CE_2026_2029', 2, 'Approved', NULL, NULL, NULL, NULL),
-- 10. Cross-kind collision: sbte_reg_no equals row 1 adm_no (1001/24)
('26CE3003', '3003/26', 'Fixture Cross Kind Ten', '3003@carmelpoly.in', '$2y$10$syntheticbcryptplaceholderhash00000000000000000000006', NULL, 'CE', 2026, '2026-07-01', 'Regular', 'GN', 3, '2008-07-15', 'CE_2026_2029', 2, 'Approved', '1001/24', NULL, NULL, NULL);
