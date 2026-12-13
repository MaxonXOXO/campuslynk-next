# Legacy Student ETL — Stage A Plan (Revised)

> **Scope of this document:** Planning only (no code, no branch). Targets branching from `main` after Students PR 1 (#44, #45, #46) and Audit Actor Context (#43). All automated tests run on GitHub CI using a **fabricated** fixture dump — never real student data.

---

## 0. Context, Privacy Boundary & Split Delivery (E1 → E2)

### Delivery Split
- **PR E1 (Dry-Run & Pre-Flight Only — zero tenant writes):** Ephemeral MariaDB reader, explicit JSON `classroom_id` mapping, pre-flight prerequisite gate, normalization/conflict engine, `--dry-run` reconciliation report, and dedicated CI job with `mariadb:11` service on a fabricated fixture dump.
  - **Gate between E1 and E2:** Product owner runs E1 `--dry-run` against the real Carmel dump locally/on staging and reviews the sanitized reconciliation report before E2 is implemented/run.
- **PR E2 (Commit, Tagging, Rollback & Per-Class Credential Batches):** Expand-only migration (`students.etl_run_id`, `student_import_batches.uploaded_by_user_id` nullable + `etl_run_id` + `source`, optional `ttl_hours` on `issue-credentials`), `--commit` mode, idempotent per-class `student_import_batches`, `etl:students:rollback` with Identity-enforced guards, and `CreatesStudentUserContract` status/status_reason extension.

### Privacy Boundary (Non-Negotiable)
- The Carmel legacy MariaDB dump (`1,055` students, `6` branches, `18` `classroom_id`s) contains personal data and **must never** enter the repository, Git history, CI runners, PR descriptions, CI artifacts, or application logs.
- All GitHub CI tests use a small, synthetic fixture SQL dump (`tools/etl/fixtures/legacy_students_fixture.sql`) mirroring every edge case with fabricated names and numbers.

### Legacy Findings Handled
- `97%` (`1,027/1,055`) of `adm_no` contain slashes (e.g. `3966/23`) → **preserve verbatim**.
- `14` `LET` students sit in their regular cohort's `classroom_id` with `reg_no` ending in `L` (e.g. `24AU4288L`) → **preserve `reg_no` verbatim** and place in the same `batch_id`.
- `sbte_reg_no`: `28%` empty, **`1` duplicate** in live data.
- `roll_no`: `12%` empty. `phone`: `58%` empty, `3` malformed. `guardian_mobile`: `96%` empty, `2` with spaces.
- `email`: `92%` (`972/1,055`) are synthetic `@carmelpoly.in` placeholders → **drop (import as `NULL`)**; keep real emails, checking for collisions.
- `status`: `1,052` `Approved` → `active`; `2` `Suspended` → `suspended`; `1` `Pending` → `suspended` with `status_reason = 'Legacy pending registration (awaiting verification)'`.
- Legacy passwords (`24` plaintext, `1,031` Bcrypt): **never carried over**.
- **Excluded:** `annual_income`, `scholarships`, `is_fee_waiver`, `residential_status`, `academic_status`, `status_notes`, `placement_details`, `higher_studies_remark`, `photo_url`, `mentor_mobile_no`, `student_family_details`. Keep `quota` as optional.

---

## 1. Reading the Dump (Ephemeral MariaDB Container)

- **Approach:** Throwaway `mariadb:11` container with `tmpfs` storage (no persistent Docker volume) mounting the operator-supplied dump read-only (`/docker-entrypoint-initdb.d/01-dump.sql:ro`).
- **Execution & Cleanup:** `tools/etl/run-students-etl.sh` starts the ephemeral container, waits for healthcheck, runs `php artisan etl:students ...`, and tears down the container + tmpfs on `trap EXIT` (success or failure), leaving zero copy of the dump in Docker volumes or workspace files.

---

## 2. Tenant Prerequisites, Mapping & Pre-Flight Gate

### Production Prerequisite Gate (Must Exist Before E1 Runs)
- The target tenant (and production before E1/E2) **must already have** the **6 departments** (`ME`, `CE`, `EEE`, `AU`, `CT`, `EL` + `GEN_AIDED`/`GEN_SF` governance) and **18 batches** provisioned at their matching semesters (Sem 6 for `2024–2027`, Sem 4 for `2025–2028`, Sem 2 for `2026–2029`). E1 does **not** auto-create departments or batches.

### Explicit Classroom Mapping (`--mapping=classroom-map.json`)
- Explicit JSON mapping with lookup keys `(department_code, start_year, expected_semester)` (or explicit `batch_id` ULID):
  ```json
  {
    "AU_2024_2027": { "department_code": "AU", "start_year": 2024, "expected_semester": 6 },
    "AU_2025_2028": { "department_code": "AU", "start_year": 2025, "expected_semester": 4 },
    "AU_2026_2029": { "department_code": "AU", "start_year": 2026, "expected_semester": 2 }
  }
  ```
- **Pre-Flight Check (Fails Fast, Exit Non-Zero):**
  - Verifies all 6 branches and all 18 `classroom_id`s resolve unambiguously to active `batches` rows (if `(department_code, start_year)` matches >1 or 0 batches, fail immediately).
  - Reports any **unmapped `classroom_id`s** and any **semester mismatch** between legacy `class_management`/`r26_class_management.current_semester` and target `batches.current_semester`.
  - In E2 `--commit`, verifies required `Students` + ETL columns exist.

---

## 3. Field Mapping & `CreatesStudentUserContract` Verification

### Verified `users.status_reason` & Contract Change
- **Confirmed:** `users.status_reason` (`text`, nullable) already exists in `2026_11_23_000001_update_users_status_and_principal_permissions.php` and is listed in `User::$fillable`.
- **Contract change (`CreatesStudentUserContract::create`):** Add optional `string $status = 'active'` and `?string $statusReason = null` parameters (validating `$status` ∈ `['active', 'suspended']`) so `CreatesStudentUserService` can create `Suspended` and `Pending` legacy users directly in `'suspended'` state through the single Identity write path.

### Column Mapping Summary
- `adm_no` → `students.admission_number` + `user_identifiers(admission_number)` (verbatim, slashes kept; idempotency key).
- `reg_no` → `students.registration_number` + `user_identifiers(registration_number)` (verbatim `strtoupper(trim)`, `L` kept for LET).
- `sbte_reg_no` → `students.sbte_number` + `user_identifiers(sbte_number)` (verbatim if non-empty & unique; cleared on both rows if duplicate).
- `name` → `users.name` (trimmed; quarantine if blank).
- `email` → `users.email` + `user_identifiers(email)` (`NULL` if empty or `@carmelpoly.in`; kept if real & non-colliding).
- `phone` → `students.phone` (plain contact column only, never `user_identifiers`; strip `+91`/leading `0`/spaces; `NULL` + warning if not 10 digits).
- `guardian_mobile` → `students.guardian_mobile` (strip `+91`/leading `0`/spaces; `NULL` + warning if not 10 digits).
- `guardian_name`, `guardian_relationship`, `quota`, `date_of_joining`, `date_of_birth`, `gender`, `roll_no` → optional (`NULL` if blank/invalid).
- `classroom_id` → `batch_enrollments.batch_id` + `students.home_department_id`.
- `status` → `Approved` → `'active'`; `Suspended` → `'suspended'`; `Pending` → `'suspended'` (`status_reason = 'Legacy pending registration (awaiting verification)'`).
- `password` → dropped (unusable random hash, `must_change_password = true`).

---

## 4. Duplicate & Conflict Policy

| Conflict Type | Policy | Reason Code |
| --- | --- | --- |
| **Duplicate `sbte_reg_no`** | **Clear `sbte_number = NULL` on BOTH conflicting rows**, import both, flag both `adm_no`s | `SBTE_DUPLICATE_CLEARED` |
| **Email collision** (with student or staff) | Import with `email = NULL`, flag in report | `EMAIL_COLLISION_CLEARED` |
| **Roll number collision** in same `batch_id` | Import with `roll_number = NULL`, flag in report | `ROLL_COLLISION_CLEARED` |
| **`adm_no` or `reg_no` conflict** (in-dump or non-ETL DB user) | **Quarantine row** | `ADMISSION_NO_CONFLICT` / `REG_NO_CONFLICT` |
| **Missing `name` or unmapped `classroom_id`** | **Quarantine row** | `MISSING_REQUIRED_FIELD` / `UNMAPPED_CLASSROOM` |

---

## 5. Modes, Idempotency & `student_import_batches` Nullability

### `student_import_batches.uploaded_by_user_id` Fix (E2 Migration)
- **Verified:** In `2026_12_13_000001_create_students_tables.php:90`, `student_import_batches.uploaded_by_user_id` is currently **NOT NULL** (`foreignUlid('uploaded_by_user_id')->constrained('users')->restrictOnDelete()`).
- **E2 Expand-Only Migration:**
  - `ALTER TABLE student_import_batches ALTER COLUMN uploaded_by_user_id DROP NOT NULL` so `console:etl:students` (NULL actor) can create per-class `student_import_batches`.
  - Add `source` (`varchar(30) default 'web_import'`), `etl_run_id` (`char(26) nullable`, indexed), and `etl_classroom_id` (`varchar(50) nullable`) on `student_import_batches`.
  - Add `etl_run_id` (`char(26) nullable`, indexed) on `students`.

### Modes & Per-Class Batch Idempotency
- **`--dry-run` (E1):** Pre-flight + full validation + reconciliation report; **zero** tenant writes.
- **`--commit` (E2):**
  - Requires `--confirm-tenant=<slug>`.
  - **Student idempotency:** Keyed by `admission_number`. Already-existing students are **skipped** (`skipped_existing`) with zero overwrites.
  - **Per-class `student_import_batches` idempotency across re-runs:** Look up or create the single ETL batch per `(batch_id, source = 'legacy_etl')` (unique partial index `WHERE source = 'legacy_etl'`), so re-running `--commit` **never** creates duplicate `student_import_batches` rows for the same class; only newly created students in that re-run are appended as `created` `student_import_rows` (with sequential `row_number`s).

---

## 6. Reconciliation Report & PII Hygiene

- Written locally to `--report=/tmp/etl-report-<run_id>.json` (outside repo, never committed).
- Contains: `run_id`, `mode`, `tenant_slug`, aggregate counts (`total`, `created`, `skipped_existing`, `quarantined`), counts by `branch`, `batch_id`/`classroom_id`, `status`, and `user_identifiers.kind`, plus `quarantined_rows` / `cleared_field_rows` identified by **`admission_number` + `reason_code` ONLY** (zero names, emails, phones, DOBs, or guardian data).
- Even `admission_number` never appears in GitHub CI logs or artifacts (CI uses fabricated fixtures only; ETL stdout prints aggregate totals only).

---

## 7. Audit, Attribution & Chunking (0b Pattern)

- `AuditContext::populate(actorUserId: null, impersonatorUserId: null, requestId: $runId, source: 'console:etl:students')` before chunking; `ApplyAuditContextOnTransactionBeginning` applies transaction-local `set_config(..., true)` per chunk.
- **Chunk size: 50 rows** per `DB::connection('tenant')->transaction(...)`, with `Savepoint::attempt(...)` per student so a row failure never aborts the chunk (`25P02`) or leaves partial rows.

---

## 8. Reversibility & Rollback Cutoff (Dual-Layer Guard)

- `php artisan etl:students:rollback --tenant=<slug> --run-id=<ulid>`
- **Guard enforced in BOTH the command AND Identity's delete method (`CreatesStudentUserContract::deleteUnactivatedStudentUsers(array $userIds)`):**
  - Refuses the rollback if **any** targeted user has:
    1. `last_login_at IS NOT NULL`, OR
    2. `temporary_password_expires_at IS NOT NULL` / `student_import_rows.credentials_issued_at IS NOT NULL` (credentials already issued), OR
    3. Downstream academic records referencing the student.
  - Enforcing the check inside `Identity` guarantees no caller can delete an activated user even outside the ETL command.
  - Rollback deletes `students` (cascading `batch_enrollments`), ETL `student_import_rows`/`student_import_batches`, and `users` (cascading `user_identifiers`) tagged with `$runId`.

---

## 9. Credentials Rollout & Per-Batch `ttl_hours`

- **Optional `ttl_hours` on `issue-credentials` (E2):**
  - Add optional `ttl_hours` (integer, capped `1`–`720`, e.g. `168` for 7 days) to `POST /api/v1/student-imports/{id}/issue-credentials` (`IssueBatchCredentialsRequest`), passed through `CreatesStudentUserContract::issueTemporaryPassword($userId, ?int $ttlHours = null)` → `TemporaryPasswordIssuer`.
  - Audited in `activity_log` (`ttl_hours` recorded in `student_credentials.batch_issued` properties).
  - **Distribution workflow:** Tutors/HODs issue and print **per-class** on distribution day using `ttl_hours` (e.g. `168`h / 7 days) so sheets don't expire prematurely.
  - **Fallback:** If needed, `TenantSetting` `auth.temp_password_ttl_hours` can be temporarily raised (`168`) and explicitly restored to `48` after rollout.

---

## 10. Production Runbook

1. **Where ETL runs:** Directly on the Carmel on-prem appliance host (inside the `ops` container or artisan CLI against local PostgreSQL + ephemeral `mariadb:11` container, never over public internet).
2. **Prerequisite check:** Verify 6 departments and 18 batches exist at Sem 2/4/6.
3. **Dump transfer & access:** Copy the encrypted MariaDB dump to a root/operator-only temp path (`/var/tmp/carmel_etl/` with `chmod 700`), decrypt locally, mount `:ro` into the ephemeral `mariadb:11` container.
4. **Execution:**
   - Run **E1 `--dry-run`**, review `/tmp/etl-report-<run_id>.json`, confirm zero unmapped classrooms or unexpected quarantines.
   - Take fresh verified `pg_dump` (`tenants:backup`).
   - Run **E2 `--commit --confirm-tenant=carmel`**, verify aggregate counts match dry-run.
5. **Cleanup & deletion:** `run-students-etl.sh` destroys the `mariadb:11` container + tmpfs on exit; operator immediately `shred -u` / `rm -f` the decrypted SQL dump and `/tmp/etl-report-*.json` once rollout is signed off.

---

## 11. CI & Test Plan (Dedicated Always-Running Job)

- **Dedicated CI job** (always running on PRs, with a `mariadb:11` service container) running against `tools/etl/fixtures/legacy_students_fixture.sql` (~12 fabricated rows):
  - **E1 tests:** Pre-flight fails on unmapped `classroom_id`, ambiguous lookup, or semester mismatch; `--dry-run` writes zero rows and outputs expected counts/reason codes.
  - **E2 tests:** `--commit` handles all edge cases (slashed `adm_no`, LET in regular cohort, clearing both duplicate `sbte_reg_no` rows, synthetic `@carmelpoly.in` dropped, colliding real email cleared, malformed phone cleared, `Pending` → `suspended`), creates 1 `student_import_batches` per class (idempotent across re-runs), `etl:students:rollback` succeeds before activation and is refused by **both** the command and `Identity` delete method once `last_login_at` or `credentials_issued_at` is set, `db_audit_events` carries `source = 'console:etl:students'` + `actor_user_id = NULL`, `issue-credentials` respects capped `ttl_hours` and audits it, and zero PII/plaintext appears in logs or reports.

---

## 12. Out of Scope & Risks

- **Out of scope:** Staff migration, parents/`guardian_links`, attendance, marks, fee history.
- **Risks:** `Pending` (`1`) and `Suspended` (`2`) students are skipped by `issue-credentials` (`status !== 'active'`), which is intentional; once activated by Tutor/Principal, they can use single-student reset.
