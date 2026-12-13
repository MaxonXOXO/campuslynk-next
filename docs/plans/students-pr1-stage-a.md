# Students & Parents — Stage A Plan (PR 1 Revision)

> **Scope of this document:** Planning only (no code, no branch). Targets branching from `origin/main` after PR 0a (`#42`, DB audit triggers) and PR 0b (`#43`, transaction-local audit actor context & `audit.bypass_transaction`). All DB-backed tests run on GitHub CI.

---

## 0. Grounding & Locked Decisions

### Inputs & Legacy Real-Data Findings
- **Authoritative references:** `docs/legacy/ROLE_AND_FEATURE_INVENTORY.md`, `docs/decision_log.md`, `docs/adr/0003-parent-and-student-authentication.md`, `docs/adr/0011-token-lifetimes-and-login-throttling.md`, `docs/adr/0015-tenant-defined-streams-and-open-regulations.md`, `docs/adr/0017-people-roles-workspaces-audit.md`.
- **Legacy DB reality (`1,055` students, `6` branches `ME/CE/EEE/AU/CT/EL`, `18` `classroom_id`s across Sem 2/4/6):**
  - Live `students` table has 37 columns; **does not** contain Aadhaar, religion, community, category, or blood group.
  - `97%` (`1,027/1,055`) of `adm_no` values contain slashes (e.g. `3966/23`) — must be preserved verbatim.
  - `reg_no` is derived (`{YY}{BRANCH}{admClean}[L]`); `14` `LET` students sit inside the **same** `classroom_id` as their regular cohort (not a separate `_LET` classroom).
  - `sbte_reg_no`: `28%` empty (`301/1,055`), `1` duplicate in live data.
  - `roll_no`: `12%` empty (`125/1,055`).
  - `phone`: `58%` empty (`608/1,055`), `3` malformed (`8` digits, `+91 ...` with spaces, leading `0`).
  - `guardian_mobile`: `96%` empty (`1,010/1,055`), `2` contain spaces.
  - `email`: `92%` (`972/1,055`) are synthetic `@carmelpoly.in` placeholders.
  - `status`: `1,052` `Approved`, `2` `Suspended`, `1` `Pending`; `academic_status` (`Active`) and `residential_status` (`Day Scholar`) are single-valued across all rows.
  - `password`: `24` plaintext, `1,031` Bcrypt — never carried over.

### Locked Decisions (Not Reopened)
1. **PR 1 covers NEW students only** (schema, bulk import with preview & validation report, per-student temporary credentials). Migrating the existing `1,055` students is a separate later ETL PR (`tools/etl`, dry-run first).
2. **Excluded in PR 1:** `annual_income`, `scholarships`, `is_fee_waiver`, `residential_status`, `academic_status`, and Aadhaar/religion/community/category/blood-group. Keep `quota` as an optional admission code only.
3. **Identifiers:** `registration_number`, `admission_number`, and `sbte_number` stored in `user_identifiers`. Legacy values preserved verbatim; new ones derived by formula.
4. **Email is nullable.** Never synthesize placeholder emails.
5. **Optional on import:** `roll_no`, `sbte_number`, `phone`, `dob`, and guardian fields.
6. **No universal default password.** Per-student generated temporary credentials, forced change on first login, issued via printable credentials sheet.
7. **Direct activation:** Imported/created students are activated directly (`status = 'active'`; no `pending` state, no self-registration).
8. **Parents (`guardian_links`) deferred:** `guardian_links` and `type = 'parent'` accounts are deferred to the Parents PR (`ADR-0003`). PR 1 stores `guardian_name`, `guardian_relationship`, `guardian_mobile` as plain contact columns on `students` only.
9. **Settled implementation choices:** Dedicated `App\Modules\Students` module; always-queued import commit (`CommitStudentImportJob`); printable browser view for the credentials sheet (rendered from a one-time JSON payload, no server PDF).

---

## 1. Module Boundaries, Schema & Expand-Only Migrations

### 1.1 Module Placement & Cross-Module Contracts (`ADR-0007`)
- **Dedicated module:** `App\Modules\Students` (scaffolded via `php artisan make:module Students`).
- **New `Identity` contract (`CreatesStudentUserContract`):**
  - `App\Modules\Identity\Contracts\CreatesStudentUserContract` (implemented in `Identity`) creates a `users` row (`type = 'student'`, `status = 'active'`, `must_change_password = true`, un-usable random/null-equivalent password hash until credentials are issued) and atomically writes `user_identifiers` (`email` if non-null, `admission_number`, `registration_number`, `sbte_number` if non-null).
  - **Single write path:** `Students` never writes directly to `users` or `user_identifiers`, and `Students` maintains a single domain service/action (`SyncStudentIdentifiers` / `CreatesStudentUserContract`) so `students.{admission_number, registration_number, sbte_number}` and `user_identifiers` stay 1:1 in sync on both create and update.
- **Credential contract:** `IssuesTemporaryPasswordContract` (existing in `App\Modules\Identity\Contracts`) issues/hashes per-student temporary passwords.
- **`Organisation` contract (`BatchLookupContract`):** Exposes target batch existence, `department_id`, `department_code`, `start_year`, `home_path`, and `managing_path` without importing `Organisation` models.

### 1.2 `user_identifiers` Kind Expansion
- Expand `user_identifiers_kind_check` (drop + recreate `CHECK`) to add `sbte_number`:
  `('email', 'mobile', 'registration_number', 'admission_number', 'sbte_number')`.
- **Student phone is NOT a login identifier:** `students.phone` is stored as a plain contact column on `students` only — **never** written to `user_identifiers` (avoids shared/dirty phone collisions; students log in with `registration_number`, `admission_number`, `sbte_number`, or `email`).
- `UserIdentifier::normalise()` rules:
  - `admission_number`: `strtoupper(trim($value))` — preserves slashes verbatim (`3966/23`).
  - `registration_number`: `strtoupper(trim($value))` (`24AU4288L`).
  - `sbte_number`: `strtoupper(trim($value))`.
  - `email`: `strtolower(trim($value))`.

### 1.3 `registration_number` Formula & LET Reconciliation
- **Formula (matching legacy `BatchStudentUploadController`):**
  - `YY` = last 2 digits of the **target batch's `start_year`** (from `batches.start_year`, **not** the student's `admission_year`).
  - `DEPT_CODE` = uppercase `department.code` of the target batch (e.g. `AU`, `ME`, `CE`, `EEE`, `CT`, `EL`).
  - `admClean` = `strtoupper(trim(strtok($admission_number, '/')))` — the prefix before the first `/` (matching legacy `AuthController` / `BatchStudentUploadController`, e.g. `3966/23` → `3966`, `4288/25` → `4288`).
  - Suffix = `'L'` if `admission_type === 'let'`, else `''`.
  - Result: `"{YY}{DEPT_CODE}{admClean}{Suffix}"` (e.g. batch `AU_2024_2027` (`start_year = 2024`) + `adm_no = 4288/25` + `LET` → `24AU4288L`).
- **LET `admission_year` reconciliation:** A `LET` student joins Semester 3 one calendar year after the cohort started, so `admission_year` defaults to `batch.start_year + 1` (e.g. `2025` for a `2024–2027` batch) while `YY` in `registration_number` still comes from `batch.start_year` (`24`), placing them in the **same** `batch_id` as their regular cohort.
- **Collision handling:** If a derived or explicit `registration_number` collides with another row in the same import file or an existing `user_identifiers` / `students` row, classify it as a row-level **`duplicate` error** (never auto-mutated).

### 1.4 `students` Table
| Column | Type | Notes |
| --- | --- | --- |
| `id` | `char(26)` PK | ULID |
| `user_id` | `char(26)` FK → `users.id` (unique) | `type = 'student'` |
| `home_department_id` | `char(26)` FK → `departments.id` | Permanent home department (`ADR-0005`); indexed |
| `admission_number` | `varchar(50)` unique | Verbatim (e.g. `3966/23`) |
| `registration_number` | `varchar(50)` unique | Legacy verbatim or derived `{YY}{DEPT_CODE}{admClean}[L]` |
| `sbte_number` | `varchar(50)` nullable | Partial unique index `WHERE sbte_number IS NOT NULL` |
| `admission_year` | `smallint` | Defaults to `batch.start_year` (`+ 1` for `LET`) |
| `admission_type` | `varchar(20)` | `CHECK (admission_type IN ('regular', 'let'))` |
| `quota` | `varchar(20)` nullable | Optional admission quota code (`GN`, `MG`, `FW`, `SC`, etc.) |
| `phone` | `varchar(20)` nullable | Plain contact column (normalized if valid, `NULL` if malformed); **not** in `user_identifiers` |
| `date_of_joining` | `date` nullable | Optional |
| `date_of_birth` | `date` nullable | Optional (PII) |
| `gender` | `varchar(20)` nullable | Optional |
| `guardian_name` | `varchar(120)` nullable | Optional contact column only (PII) |
| `guardian_relationship` | `varchar(50)` nullable | Optional |
| `guardian_mobile` | `varchar(20)` nullable | Optional contact column only (PII) |
| `timestamps` | `created_at`, `updated_at` | Standard |

- **Audit trigger:** `AuditTrigger::attach('students', secretColumns: [], piiColumns: ['phone', 'date_of_birth', 'guardian_name', 'guardian_mobile'])`. Remove `students` from `AuditTrigger::EXEMPT_TABLES`.

### 1.5 `batch_enrollments` Table
- `id` (`char(26)` PK), `student_id` (FK → `students.id`), `batch_id` (FK → `batches.id`), `roll_number` (`integer` nullable), `is_active` (`boolean`, default `true`), `enrolled_at` (`timestamp`), `ended_at` (`timestamp` nullable), `timestamps`.
- Partial unique indexes:
  - `UNIQUE (student_id) WHERE is_active = true`
  - `UNIQUE (batch_id, roll_number) WHERE is_active = true AND roll_number IS NOT NULL`
- **Audit trigger:** `AuditTrigger::attach('batch_enrollments', secretColumns: [], piiColumns: [])`. Remove `batch_enrollments` from `AuditTrigger::EXEMPT_TABLES`.

### 1.6 `student_import_batches` & `student_import_rows`
- `student_import_batches`: `id`, `uploaded_by_user_id`, `batch_id` (target `batches.id`), `filename`, `file_hash`, `idempotency_key` (unique nullable), `status` (`previewed | queued | processing | completed | failed`), `total_rows`, `valid_rows`, `warning_rows`, `invalid_rows`, `duplicate_rows`, `created_count`, `skipped_duplicate_count`, `failed_count`, `error_summary` (jsonb), `started_at`, `completed_at`, `timestamps`.
- `student_import_rows`: `id`, `batch_id` (FK → `student_import_batches.id`), `row_number`, `status` (`valid | warning | invalid | duplicate | created | skipped | failed`), `payload` (jsonb), `warnings` (jsonb nullable), `errors` (jsonb nullable), `created_user_id` (nullable), `created_student_id` (nullable), `timestamps`.
- Keep `student_import_rows` in `AuditTrigger::EXEMPT_TABLES` (ephemeral staging rows); attach `AuditTrigger::attach('student_import_batches', secretColumns: [], piiColumns: [])`.

---

## 2. Import: Formats, Template, Preview & Validation Rules

### 2.1 File Formats & Template
- **Accepted formats:** `.csv`, `.xlsx` (via `openspout/openspout`, max 5 MB, max 1,000 rows).
- **Template (`GET /api/v1/student-imports/template`):**
  `admission_number`, `name`, `admission_type`, `admission_year`, `registration_number`, `roll_number`, `sbte_number`, `email`, `phone`, `date_of_birth`, `date_of_joining`, `gender`, `quota`, `guardian_name`, `guardian_relationship`, `guardian_mobile`.

### 2.2 Errors vs. Warnings (Per-Row Validation Report)
Preview **never** crashes the whole batch on dirty rows; every row is classified as `valid`, `warning` (importable), `invalid` (blocked), or `duplicate` (blocked).

| Condition | Classification | Behavior |
| --- | --- | --- |
| Missing `name` or `admission_number` | **Error (`invalid`)** | Row blocked |
| Invalid `admission_type` (not `Regular`/`LET`) or non-numeric `roll_number` (`<= 0`) | **Error (`invalid`)** | Row blocked |
| Duplicate `admission_number`, `registration_number` (explicit or derived), `sbte_number`, or `email` (in file OR in `user_identifiers`/`students`) | **Error (`duplicate`)** | Row blocked with conflicting field & value |
| Duplicate `roll_number` within target `batch_id` (in file or active `batch_enrollments`) | **Error (`duplicate`)** | Row blocked |
| Unparseable `date_of_birth` or `date_of_joining` | **Error (`invalid`)** | Row blocked |
| Invalid `email` syntax | **Error (`invalid`)** | Row blocked |
| `phone` or `guardian_mobile` normalizes cleanly (`+91` / leading `0` / spaces → 10 digits) | **Warning (`warning`)** | Auto-normalized; preview shows `raw → normalized` |
| `phone` or `guardian_mobile` is malformed after stripping (not 10 digits, e.g. `89438767`) | **Warning (`warning`)** | **Cleared to `NULL`** with row warning; **never** a row error |
| Synthetic `@carmelpoly.in` placeholder email | **Warning (`warning`)** | Warned on preview; blank `email` imports as `NULL` |
| Missing `roll_number`, `sbte_number`, `phone`, `dob`, `doj`, `quota`, `guardian_*`, `email` | **Valid (`valid`)** | Imported as `NULL` |

---

## 3. Bulk-Route Pattern (0b Compliance) & Route Classification

Following PR 0b (`#43`):
- **Transaction & Actor Context Mechanism:**
  - Wrapped routes run inside `AuditTenantTransactionMiddleware`, which opens a tenant transaction; `ApplyAuditContextOnTransactionBeginning` (listening to `TransactionBeginning`) calls `AuditContext::apply()` using `set_config('app.actor_user_id', ..., true)` / `set_config(..., true)` (transaction-local, safe across PgBouncer transaction pooling).
  - `CommitStudentImportJob` (and credential-issuance jobs if queued) extends `TenantJob` and uses `AuditJobMiddleware`, which sets transaction-local `AuditContext` with `app.source = 'job:' . class_basename($job)` (i.e. `job:CommitStudentImportJob`) and the initiating `actor_user_id` on every chunk/row transaction.
- **Route Classification (`config/audit.php` for `AuditActorContextArchTest`):**
  - **Bypass routes (`audit.bypass_routes` + `'audit.bypass_transaction'` middleware):**
    - `api.v1.student-imports.preview` (`POST /api/v1/student-imports/preview`) — file parsing & chunked staging inserts.
    - `api.v1.student-imports.issue-credentials` (`POST /api/v1/student-imports/{id}/issue-credentials`) — per-chunk credential generation & hashing.
  - **Wrapped routes (`audit.wrapped_routes`):**
    - `api.v1.students.store` (`POST /api/v1/students`)
    - `api.v1.students.update` (`PATCH /api/v1/students/{id}`)
    - `api.v1.students.reset-credentials` (`POST /api/v1/students/{id}/reset-credentials`)
    - `api.v1.student-imports.commit` (`POST /api/v1/student-imports/{id}/commit`) — **stays wrapped** (validates state, persists `idempotency_key`, updates batch to `queued`, and dispatches `CommitStudentImportJob::dispatch(...)->afterCommit()`).
- **Idempotency & `25P02` Safety:**
  - `CommitStudentImportAction` checks `idempotency_key` inside the wrapped transaction (`lockForUpdate()`); replay returns the existing `StudentImportBatch` without re-queuing.
  - Inside `CommitStudentImportJob` (chunks of 50, per-row transactions) and `IssueBatchCredentialsAction` (per-chunk transactions), any caught DB error uses `App\Core\Audit\Savepoint::attempt(...)` so PostgreSQL never enters `25P02` aborted transaction state.

---

## 4. Credential Issuance (Two-Step, Zero Stored Plaintext)

1. **Commit creates accounts without a usable password:**
   - `CommitStudentImportJob` calls `CreatesStudentUserContract` which creates `users` (`status = 'active'`, `must_change_password = true`, `temp_password_expires_at = null`) with an un-usable random password hash (no plaintext ever generated or returned during commit).
2. **Separate `issue-credentials` step:**
   - `POST /api/v1/student-imports/{id}/issue-credentials` (with `audit.bypass_transaction` and `students.credentials.issue` permission) targets eligible students in that import batch (those who have **never logged in**: `last_login_at IS NULL`), generates a per-student temporary password via `IssuesTemporaryPasswordContract`, hashes with Argon2id, sets `temp_password_expires_at` (default 48h per `ADR-0017`), and returns the credentials list **once in the HTTP response** for the printable browser sheet.
   - **No plaintext stored anywhere:** Not in `users`, `student_import_rows`, Redis, `FILES_DRIVER`, `laravel.log`, `activity_log`, or `db_audit_events`.
3. **Reissue rule:**
   - Re-running `issue-credentials` (or `POST /api/v1/students/{id}/reset-credentials`) is permitted **only** for students with `last_login_at IS NULL` (for batch reissue; single-student reset handles active students who forgot passwords), invalidating any previous un-used temporary password.
   - `activity_log` records `student_credentials.batch_issued` / `student_credentials.reset` with `actor_user_id`, `batch_id`/`student_id`, and `count` only.

---

## 5. Permissions, Scoping & Audit Visibility

- **Permissions (`<module>.<resource>.<action>`):**
  - `students.student.view`, `students.student.create`, `students.student.update`, `students.student.import`, `students.credentials.issue`.
- **Scope rules (`ADR-0005`, `ADR-0014`):**
  - `super_admin` & `principal`: institution-wide.
  - `hod`: batches whose `managing_path` is under their `department` scope (S1/S2 batches are governed by `GEN_AIDED` / `GEN_SF` per `ADR-0005`).
  - `tutor` (class staff advisor): only batches where the actor holds an active `tutor` assignment scoped to that `batch`.
- **Audit visibility (`ADR-0017`):** `Principal` (institution), `HOD` (department), `Tutor` (assigned batch), `Super Admin` (user/credential lifecycle events only).

---

## 6. Status Model & Legacy Mapping

- **New students (PR 1):** Always created with `users.status = 'active'` (no `pending` state, no self-registration).
- **Legacy mapping rule:**
  - `Approved` → `users.status = 'active'`
  - `Suspended` → `users.status = 'suspended'`
  - **`Pending` (`1` row in legacy DB) → `users.status = 'suspended'`** with `status_reason = 'Legacy pending registration (awaiting verification)'` (cannot log in until explicitly reactivated).

---

## 7. API & UI PR Split & Merge Order

1. **PR 1a — Backend (`Identity` contract + `Students` module):**
   - `CreatesStudentUserContract` in `Identity` + `BatchLookupContract` in `Organisation`.
   - `App\Modules\Students` migrations, models, actions, jobs, routes, `config/audit.php` route classification, `contracts/openapi.yaml`.
   - Gate: `composer check` + `composer contract`.
2. **PR 1b — Frontend (`@academic-suite/api-client` + UI):**
   - Regenerate typed API client; build batch-scoped Student Directory, Single Student Create, Bulk Import Wizard (Upload → Per-Row Error/Warning Preview → Commit Polling → One-Time `issue-credentials` Printable Browser Sheet) in Principal / HOD / Tutor workspaces using `@academic-suite/ui`.
   - Gate: `pnpm check`.
3. **Merge Order:** `PR 1a` → `PR 1b`.

---

## 8. Test Plan (GitHub CI, DB-Backed)

- **Real-data & domain cases:**
  - Slashed `adm_no` (`3966/23`) preserved verbatim; login succeeds with `3966/23` and derived `registration_number`.
  - `registration_number` uses `YY` from `batch.start_year` + `admClean`; `LET` student (`admission_year = start_year + 1`) lands in same `batch_id` with `L` suffix; derived collision fails row as `duplicate`.
  - Duplicate `sbte_number` flagged as row-level `duplicate` without failing batch.
  - Phone normalization (`+91 75608 56757`, `08129809201`, `88917 43041`) → warning + normalized; malformed `89438767` → warning + cleared to `NULL` (not row error); phone never written to `user_identifiers`.
  - Identifier consistency test: `students.{admission_number, registration_number, sbte_number}` and `user_identifiers` stay 1:1 through `CreatesStudentUserContract` on create and update.
- **Transaction, Audit & Security tests:**
  - Idempotent commit replay (`Idempotency-Key`) returns existing batch without dispatching a duplicate job.
  - `Savepoint::attempt` / chunk rollback leaves no partial `users`/`students`/`batch_enrollments` rows and avoids `25P02`.
  - `CommitStudentImportJob` audit rows in `db_audit_events` carry `actor_user_id` and `source = 'job:CommitStudentImportJob'`.
  - `AuditActorContextArchTest` passes with every new `/api/v1/` mutation route classified in `wrapped_routes` or `bypass_routes`.
  - Credentials: commit leaves accounts without usable password; `issue-credentials` sets expiring temp password, returns plaintext once in response, never persists plaintext in DB/logs/audit, and refuses reissue for students with `last_login_at !== null`.
- **Permissions & Isolation:** `Super Admin`, `Principal`, `HOD` (managing dept only), `Tutor` (assigned batch only), plus cross-tenant isolation.

---

## 9. Out of Scope & Follow-Ups

1. **Legacy ETL PR (`tools/etl`):** Idempotent dry-run + import of the `1,055` Carmel students.
2. **Graduation / Archive Flow:** `345` students in Sem 6 have no graduation workflow yet.
3. **Parents PR:** `guardian_links` table, `type = 'parent'` accounts, OTP/temp-password login, parent portal.
4. **Exam Cell Rules:** `ADR-0006` pending defaults.

---

## 10. Risks & Simplifications

- **Browser-print sheet risk:** Since no plaintext is stored, closing the tab before printing requires re-issuing credentials for never-logged-in students (`last_login_at IS NULL`), which invalidates the prior unused temporary passwords—acceptable and secure.
- **S1/S2 `GEN_AIDED` / `GEN_SF` ownership:** Under `ADR-0005`, branch HODs cannot import into S1/S2 batches (`managing_path` belongs to General Dept); UI should surface this clearly when selecting a batch.
