# HOD / Tutor Workspaces, Role Assignment UI & Impersonation UI — Stage A Plan

**Status:** Finalized Stage A Plan (Planning Only — No Code, No Branch)  
**Date:** 2026-12-16  
**Authoritative Inputs:**
- ADR-0004 (Super Admin vs Principal & read-only impersonation)
- ADR-0005 & Addendum (Home vs Managing Department, S1/S2 General Dept ownership)
- ADR-0007 (Module Isolation & Contracts — `Organisation` never imports `Students` models)
- ADR-0013 & ADR-0014 (PostgreSQL `ltree` scope labels, `home_path` / `managing_path`, resilient role scoping)
- ADR-0015 & ADR-0016 (Fail-closed `TenantSetting::SCHEMA_MAP` + `contracts/json-schemas/`)
- ADR-0017 (People, role assignments, workspaces, switcher, highest-authority landing, hierarchical audit)
- `docs/legacy/ROLE_AND_FEATURE_INVENTORY.md` (HOD, Class Tutor/Mentor, Lecturer, Academic Coordinator)
- Existing backend (`Identity`, `Organisation`, `Students` modules, PR 0b impersonation) & frontend (`/w/super-admin`, `/w/principal`, `BatchDetailPage`, `BatchStudentsSection`, `UserDirectory`, `DepartmentHierarchyPage`, `ControlPanelPage`, `AuditControlPane`)

---

## 1. Executive Summary & Architectural Baseline

CampusLynk-Next already computes workspaces dynamically from `/api/v1/me` active `role_assignments` in `frontend/apps/web/src/lib/workspaces/workspaces.ts` and routes multi-role users via `WorkspaceSwitcher` using highest-authority landing (`super-admin > principal > hod > coordinator > tutor-mentor > teaching > student > parent`). Today:
- `/w/super-admin/*` and `/w/principal/*` are implemented.
- `/w/hod`, `/w/coordinator`, `/w/tutor-mentor`, and `/w/teaching` fall through to `src/app/w/[workspace]/page.tsx` (`WorkspacePlaceholderPage`).
- Role appointment/end-dating is partially implemented in `DepartmentHierarchyPage` (under `components/principal/`) and `SuperAdminPrincipalPage` / `LeadershipAppointDialog`, while `UserDirectory.tsx` has a capability typo (`identity.role_assignment.create` instead of `identity.role.assign`) and no unified singleton Replace flow outside Principal.
- Impersonation backend endpoints (`POST /api/v1/impersonation`, `POST /api/v1/impersonation/stop`) and middleware (`EnforceImpersonationRestrictions`) exist from PR 0b, but `/api/v1/me` omits impersonation metadata and no BFF/UI exists yet.

This Stage A plan specifies **Workspaces v1**, **Unified Role Assignment UI**, **Configurable Staff Pool Setting (`appointments.staff_pool_scope`)**, and **Impersonation UI**, isolating exact backend additions into an API-first PR (`PR W1a`) and keeping unbuilt modules (**Timetable, Attendance, Staff/Student Leave, CIA Marks, Course Offerings, Mentoring Diary**) as clearly labeled *"Coming later"* placeholders.

---

## 2. HOD Workspace v1 (`/w/hod`)

Serves users holding an active `hod` assignment scoped to a department (`scope_type = 'department'`, `scope_label = 'd_<slug>'`). The `hod` role itself is appointed **only** by the Principal (or Super Admin with `order_record`, per `RbacBaselineSeeder`).

### 2.1 Routes & Navigation (`WORKSPACE_NAV.hod`)
| Sidebar Item | Route | Purpose & Existing Component Reuse |
| :--- | :--- | :--- |
| Overview | `/w/hod` | Department summary (`StatCard` KPIs: managed batches, home S1/S2 cohorts, `active_students_count` total from scoped batch list, department staff, unassigned-tutor alerts), quick actions, and *"Coming later"* cards (Timetable, Attendance, CIA Marks, Staff & Student Leave, Course Offerings). |
| Batches & Students | `/w/hod/batches` | Reuses `BatchesPage` with `detailHrefPrefix="/w/hod/batches"` and `workspace="hod"`. Displays `active_students_count` per batch and separates/badges **Managing (S3–S6)** vs **Home-Only Read-Only (S1–S2)**. |
| Batch Detail | `/w/hod/batches/[id]` | Reuses `BatchDetailPage` (embeds `BatchStudentsSection`, `StudentImportWizardDialog`, `StudentImportHistoryCard`, `SubBatchesSection`, plus batch Tutor/Mentor appointment card). |
| Staff & Roles | `/w/hod/staff` | Department staff directory (reusing `UserDirectory` filtered to the HOD's department) + Role Assignment / Replace / End-Date panel using the dedicated minimal staff picker (`GET /api/v1/staff-picker`) governed by `appointments.staff_pool_scope`. |
| Audit Trail | `/w/hod/audit` | Department-scoped application audit log viewer (shared `AuditLogViewer` extracted from `AuditControlPane`). |

### 2.2 Overview & Multi-Department Edge Case
- **Single-department HOD (normal case):** Resolves the department from the user's active `hod` `role_assignments` (`scope_label`) matched against `GET /api/v1/departments`.
- **Multiple `hod` assignments (acting HOD edge case):** If a user holds >1 active `hod` assignment, `/w/hod` renders a department filter pill at the top (`All managed departments` or specific department) so overview counts, staff, and batches stay coherent.
- **Unassigned Tutor Alert:** Compares active `managing` batches against active `tutor` assignments from `GET /api/v1/role-assignments?role_key=tutor&active_only=true`, surfacing an actionable warning banner linking directly to `/w/hod/staff` or `/w/hod/batches/[id]`.

### 2.3 S1/S2 General Department Ownership Rule (ADR-0005 / ADR-0014)
- **Read vs. Governance Split:** `GET /api/v1/batches` uses `Batch::visibleTo($user, 'organisation.batch.view')`, which matches `managing_path` **or** `home_path`. Thus, a `CE` HOD sees `CE` S1/S2 batches in `/w/hod/batches`.
- **Read-Only UI Enforcement on S1/S2:** On `/w/hod/batches/[id]`, `BatchDetailPage` currently computes `canEdit = capabilities.includes('organisation.batch.create')` globally. Because a `CE` HOD *has* `organisation.batch.create` and `students.*` globally (for S3–S6), those buttons would display on an S1/S2 batch and fail with `403`.
  - **Rule for v1:** Compute `isManagedBatch` on the client by checking whether `batch.managing_department_id` belongs to the caller's active `hod` / `gen_dept_coordinator` department IDs (or `principal`). When `isManagedBatch === false` on an S1/S2 batch:
    - Display an informational banner/badge: *"Managed by General Department (S1/S2) — Read-only home department view."*
    - Hide/disable batch edit, semester promotion, sub-batch mutations, student create/edit, student import, credential issuance, and tutor/mentor appointment controls.
- **S3–S6 Batches:** `managing_department_id` equals the branch department, so the branch HOD has full governance (create/edit students, import students, issue credentials, appoint `tutor`/`mentor`, manage sub-batches, promote S3→S6).

### 2.4 Department Staff Directory & Appointment-Only Policy (`/w/hod/staff`)
- **Decision (Carmel Policy):** Principal approves staff registrations; HODs are **appointment-only** in v1. HODs have **no** `identity.user.create`, `identity.user.approve`, `identity.user.import`, `identity.user.suspend`, or `identity.user.reset_password`.
- **Staff Directory:** `/w/hod/staff` displays existing active staff scoped to the HOD's department via `GET /api/v1/users?type=staff&department_id=<dept_id>`. `UserDirectory` hides Create Staff, Staff Import, Approve/Reject, Suspend, and Reset Password controls when the caller lacks those capabilities.
- **Appointing Tutors & Lecturers:** HODs appoint department roles (`lecturer`, `demonstrator`, `workshop_instructor`, `trade_instructor`, `tradesman`, `laboratory_assistant`, `physical_instructor`) and batch roles (`tutor`, `mentor`, `course_teacher` on managed S3–S6 batches) using the dedicated minimal staff picker (`GET /api/v1/staff-picker`), whose candidate pool is controlled by the tenant setting `appointments.staff_pool_scope` (`department` default vs `institution`; see §5.5).

## 2.5 Principal Supervision of HOD & Tutor Workspaces
- **Mechanism:** Per ADR-0017 §5, Principal supervision is **read-only supervisory visibility inside `/w/principal`** — **never** via impersonation (which is `super_admin`-only) and **never** by entering `/w/hod` or `/w/tutor-mentor`.
- **Where Built:** Core Principal drill-down views already exist in `/w/principal/departments/[id]` (`DepartmentHierarchyPage`), `/w/principal/batches/[id]` (`BatchDetailPage`), `/w/principal/users` (`PrincipalUsersPage`), and `/w/principal/audit`. **PR W1b** completes supervisory visibility with institution-wide `'students'` audit logs (`AuditLogViewer`) and `active_students_count` on `/w/principal/batches`; **PR W2** unifies the Role Assignment / Replace / History UI across Principal, HOD, and Tutor views.

---

## 3. Tutor (Class Staff Advisor) Workspace v1 (`/w/tutor-mentor`)

Both `tutor` (Class Tutor / Mentor-1, singleton per batch) and `mentor` (Batch Mentor / Mentor-2, non-singleton per batch) map to `/w/tutor-mentor` in `workspaces.ts`.

### 3.1 Routes & Navigation (`WORKSPACE_NAV["tutor-mentor"]`)
| Sidebar Item | Route | Purpose & Existing Component Reuse |
| :--- | :--- | :--- |
| Overview (My Batches) | `/w/tutor-mentor` | Assigned batch card(s) with `active_students_count` & quick actions + *"Coming later"* cards (Daily Attendance, Mentoring Diary, Student Leave Approvals, Activity Points, Consolidated CIA). |
| Batches | `/w/tutor-mentor/batches` | Batch list for multi-batch tutors (single-batch tutors can also reach their batch directly from Overview). |
| Batch Workspace | `/w/tutor-mentor/batches/[id]` | Reuses `BatchStudentsSection` (directory, create/edit student, `StudentImportWizardDialog`, `StudentImportHistoryCard`, `IssueCredentialsDialog`, `CredentialsPrintSheet`), batch Mentor appointment card (for `tutor` -> `mentor` via minimal staff picker), and read-only `SubBatchesSection`. |
| Audit Trail | `/w/tutor-mentor/audit` | Batch-scoped application audit log viewer (`AuditLogViewer`). |

### 3.2 Single-Batch vs. Multi-Batch Tutor Behavior
- **1 active batch assignment:**
  - `/w/tutor-mentor` renders a focused **My Class** hero card for that single batch (Batch Name, Program, Current Semester, Regulation, Managing Department, `active_students_count`, Credentials Status) with direct primary buttons: **Open Student Directory**, **Import Students**, **Issue Credentials**, and **Audit Trail**.
  - Clicking any batch action navigates into `/w/tutor-mentor/batches/[id]`.
- **Multiple active batch assignments (`>= 2` batches):**
  - `/w/tutor-mentor` renders a responsive card grid / table of all assigned batches, clearly distinguishing **Class Tutor** (`tutor`) vs **Batch Mentor** (`mentor`) per batch, showing semester, managing department, `active_students_count`, and credential issuance status.
  - Inside `/w/tutor-mentor/batches/[id]`, a compact **Class Switcher** dropdown in the page header lets the tutor jump directly between their assigned batches without returning to Overview.

### 3.3 Mentor-Only Users (`mentor` without `tutor`)
- **Decision:** Mentor-only users stay on **batch overview + *"Coming later"* placeholders** in v1.
- `mentor` holds only `organisation.batch.view` (no `students.*`, `identity.role.assign`, or `identity.audit.view`). Student directory, import, credentials issuance, and mentor-appointment controls remain hidden.

### 3.4 Tutor Governance & Sub-Batch Limits
- `tutor` holds `students.student.view`, `.create`, `.update`, `.import`, and `students.credentials.issue`, plus `identity.role.assign` (`tutor -> mentor` at `batch` scope) and `organisation.batch.assign_mentor`.
- `tutor` does **not** hold `organisation.batch.create` or `organisation.batch.promote_semester`.
- **Decision on Sub-Batches:** Sub-batch creation/editing (`POST/PUT/DELETE /batches/{batchId}/sub-batches`) remains gated by `organisation.batch.create` (HOD, General Dept Coordinator, Principal only). Tutors view `SubBatchesSection` read-only in v1 and keep `organisation.batch.assign_mentor`.

---

## 4. Lecturer (`/w/teaching`) & Coordinator (`/w/coordinator`)

### 4.1 Lecturer / Teaching (`/w/teaching`) — Placeholder Shell Only
- **Mapped Roles (`ROLE_TO_WORKSPACE`):** `lecturer`, `demonstrator`, `trade_instructor`, `workshop_instructor`, `tradesman`, `laboratory_assistant`, `physical_instructor`, `course_teacher`.
- **Why Placeholder Shell Only:**
  - All 8 roles currently hold only `organisation.batch.view` in `OrganisationModule.php` and zero `students.*` or `identity.*` operational permissions.
  - Their core legacy workflows (Subject Offerings, Timetable, Period Attendance, CIA Marks Entry, Own Staff Leave) belong to modules not yet built (`Academics`, `Attendance`, `Assessment`, `Leave`).
- **v1 Content (`/w/teaching`):**
  - `DashboardGreetingHeader` displaying active teaching role badges and department/stream scope labels.
  - Summary of active teaching assignments (role + scope) and a quick link to `/profile` (avatar, password, active sessions).
  - Clearly labeled *"Coming later"* module cards: **My Subject Offerings**, **Timetable**, **Take Attendance**, **CIA Marks Entry**, **Leave Requests**, and **My Activity Log**.

### 4.2 Coordinator (`/w/coordinator`) — Split by Role Key
Four roles map to `coordinator` in `workspaces.ts`: `gen_dept_coordinator`, `academic_coordinator`, `workshop_superintendent`, and `sf_office`.

1. **`gen_dept_coordinator` (`GEN_AIDED` / `GEN_SF`) — Full S1/S2 Governance Workspace v1:**
   - Per ADR-0005 & Addendum, `gen_dept_coordinator` has full HOD-equivalent authority over S1/S2 batches whose `managing_department_id` matches their General Department (`GEN_AIDED` or `GEN_SF`).
   - Sidebar & routes inside `/w/coordinator` when the user holds `gen_dept_coordinator`:
     - `/w/coordinator` (Overview: S1/S2 batches across their stream with `active_students_count`, unassigned S1/S2 tutor alerts, "Coming later" cards)
     - `/w/coordinator/batches` & `/w/coordinator/batches/[id]` (Reuses `BatchesPage` + `BatchDetailPage`: student directory, S1/S2 student import, credentials issuance, `SubBatchesSection`, and S2 → S3 semester promotion)
     - `/w/coordinator/staff` (Appoint/replace/end S1/S2 `tutor`, `mentor`, `course_teacher` on S1/S2 batches using the minimal staff picker in `appointments.staff_pool_scope` mode — **with zero department-name special cases in code**)
     - `/w/coordinator/audit` (Department-scoped `AuditLogViewer`)
   - **S2 → S3 Handoff Behavior (ADR-0005 Addendum):** On S2 → S3 promotion, `BatchDetailPage` handles `403`/`404` on follow-up refetch by redirecting cleanly back to `/w/coordinator/batches` with a success toast as `managing_path` transfers to the home branch.
   - *Requires §7.2 Gap 1 fix:* `gen_dept_coordinator` is currently missing from `StudentsModule::rolePermissions()`.

2. **`academic_coordinator`, `workshop_superintendent`, `sf_office` — Placeholder Shell + Read-Only Batch List:**
   - **Decision:** Placeholder shell + read-only batch list (`/w/coordinator/batches`); **no** pending-staff approvals UI in `/w/coordinator` in v1 (Principal handles staff registration approvals).
   - **Why:** Their operational workflows (Stage-2 Staff Leave approvals, Master Timetable, Central Workshop trade rotations, SF Office student desk) require unbuilt modules (`Leave`, `Timetable`, `Workshop`, `Finance`).
   - **v1 Content:** Overview shell showing active role/stream/workshop scope + read-only `/w/coordinator/batches` (`BatchesPage` with write controls hidden, showing `active_students_count`) + *"Coming later"* cards (`SF Staff Leave Stage-2 Approval`, `Timetable Coordination`, `Central Workshop Rotations`, `SF Office Desk`).

---

## 5. Role Assignment UI & Staff Pool Setting

### 5.1 Who Can Assign or End Which Role at Which Scope
Verified directly against `RbacBaselineSeeder.php` (`delegation_rules`), `AssignRoleAction.php`, and `RevokeRoleAction.php`:

| Assigner Role | Assignable Role(s) | Required Scope Constraint | Singleton? | `order_record` Required? |
| :--- | :--- | :--- | :--- | :--- |
| `super_admin` | `principal` | `institution` | Yes | No (via `/principal/appoint` or `/replace`) |
| `super_admin` | `hod`, `gen_dept_coordinator`, `academic_coordinator`, `workshop_superintendent` | `department` / `stream` / `workshop_section` (`institution` delegation) | Yes | **Yes** (`requires_order_record = true`) |
| `super_admin` | `admin`, `sf_office`, `lecturer`, `demonstrator`, `workshop_instructor`, `trade_instructor`, `tradesman`, `laboratory_assistant`, `physical_instructor`, `student`, `parent` | Role's `allowedScopeTypes()` under `institution` | No | Optional |
| `principal` | `hod`, `gen_dept_coordinator`, `academic_coordinator`, `workshop_superintendent` | `department` / `stream` / `workshop_section` | Yes | Optional |
| `principal` | `sf_office`, `admin`, staff roles, `student`, `parent` | Role's `allowedScopeTypes()` under `institution` | No | Optional |
| `admin` | Staff roles, `student`, `parent` | Role's `allowedScopeTypes()` under `institution` | No | Optional |
| `academic_coordinator` | `lecturer`, `demonstrator`, `student` | `stream` (target scope within caller's `s_sf` stream) | No | Optional |
| `hod` | `lecturer`, `demonstrator`, `workshop_instructor`, `trade_instructor`, `tradesman`, `laboratory_assistant`, `physical_instructor`, `student` | `department` (caller's department) | No | Optional |
| `hod` | `tutor` (singleton), `mentor`, `course_teacher` | `managing_department` (`batch` whose `managing_path` is under caller's dept — **excludes S1/S2** for branch HODs) | `tutor` only | Optional |
| `gen_dept_coordinator` | `tutor` (singleton), `mentor`, `course_teacher` | `managing_department` (`S1/S2 batch` under caller's General Dept) | `tutor` only | Optional |
| `workshop_superintendent` | `workshop_instructor`, `trade_instructor`, `tradesman`, `demonstrator`, `laboratory_assistant` | `workshop_section` | No | Optional |
| `tutor` | `mentor` | `batch` (caller's assigned batch) | No | Optional |

**End-dating (`RevokeRoleAction`):** `DELETE /api/v1/role-assignments/{id}` authorizes via `ScopeAuthorizer::canAccessAssignment($revoker, 'identity.role.assign', $assignment)` (`managing_path` only). Thus an assigner can only end assignments inside scopes they actively manage (e.g., a branch HOD cannot end a General Dept S1/S2 tutor; `principal` or `super_admin` can).

### 5.2 Singleton Conflict (`409 Conflict`), Replace Flow & End-Dating
- **Detection (`409`):** `AssignRoleAction` catches PostgreSQL `role_assignments_singleton_no_overlap` and throws `SingletonRoleConflictException` (`409 Conflict`).
- **Inline Replace Flow on `409`:**
  1. When `POST /api/v1/role-assignments` returns `409`, the UI catches `problemStatus(err) === 409`, queries active assignments for that `role_key` + `scope_label` (`GET /api/v1/role-assignments?role_key=...&scope_label=...&active_only=true`), and displays an inline warning card: *"[Current Holder Name] already holds [Role] for [Scope] since [valid_from]."* with a primary **"Replace Current Holder"** button.
  2. Clicking **Replace Current Holder** (or clicking **Replace** directly from a singleton slot card) opens `ReplaceRoleDialog`, requiring:
     - **Replacement user** (pre-selected if coming from a `409` collision, chosen via minimal staff picker)
     - **Audited Reason** (`AuditedReasonField`, 5–500 chars, required)
     - **Official Order Reference** (required if caller is `super_admin` appointing `hod`/`gen_dept_coordinator`/`academic_coordinator`/`workshop_superintendent`, optional otherwise)
  3. **API Dispatch:**
     - `principal` continues using `POST /api/v1/principal/replace` (`SuperAdminPrincipalPage`).
     - All other singletons (`hod`, `gen_dept_coordinator`, `academic_coordinator`, `workshop_superintendent`, `tutor`) call new atomic `POST /api/v1/role-assignments/replace` (see §7.2 Gap 4), which runs inside one transaction with `pg_advisory_xact_lock`, sets `is_active = false`, `valid_to = effectiveAt`, `reason` on the outgoing row, and creates the new active row with zero gap.
- **End-Dating (Never Deleting):**
  - Clicking **End Assignment** on any active role badge/row opens `AuditedReasonDialog` (confirm variant `destructive`, reason 5–500 chars) and calls `DELETE /api/v1/role-assignments/{id}` with `{ reason }`.
  - `RevokeRoleAction` sets `is_active = false`, `valid_to = now()`, stores `reason`, logs `role_assignment.revoked`, and dispatches `RoleRevoked`. History rows remain intact.

### 5.3 Multi-Role People & Assignment History
- **Multi-Role Display:** Every row in `UserDirectory` and `/w/hod/staff` renders **all** active role badges with scope tags (e.g., `HOD · CE`, `Lecturer · CE`, `Tutor · CE 2024-27`), sourced from `user.assignments` / `role_assignments`. Ending one assignment (e.g., `HOD · CE`) leaves all other active assignments (`Lecturer · CE`) untouched.
- **Scope Visibility Note:** `GET /api/v1/role-assignments` scopes results via `identity.role.assign` (`managing_path`), so a caller views and manages assignments within their own authority scope.
- **Role History Drawer:** Clicking **Role History** on a user row or scope card opens a slide-over `Sheet` calling `GET /api/v1/role-assignments?user_id=<id>&active_only=false` (or `?scope_label=<label>&active_only=false`), displaying a chronological table with Role & Scope label, Status (`Active` vs `Ended`), Validity window (`valid_from` → `valid_to` or `Present`), Appointed by (`assigned_by.name`), `order_record`, and audited `reason`.

### 5.4 S1/S2 General Department Coordinator Case
- Principal (or Super Admin with `order_record`) appoints `gen_dept_coordinator` at `scope_type = 'department'` scoped to a department with `kind === 'general'` (`GEN_AIDED`, `GEN_SF`).
- In the Role Assignment / Leadership dialog, when `role_key === 'gen_dept_coordinator'`, department options filter/highlight `kind === 'general'` departments (using the `kind` attribute, never hardcoded department codes).
- Both `GEN_AIDED` and `GEN_SF` are independent singletons (`scope_label = d_gen_aided` vs `d_gen_sf`), so replacing one never affects the other.

### 5.5 Tenant Setting `appointments.staff_pool_scope` & Minimal Staff Picker
To allow Carmel (department-scoped appointments by default) and other tenants (institution-wide pool) to configure who appears when appointing staff, tutors, or lecturers without special-case code:
- **Setting Key & Schema:** `appointments.staff_pool_scope` registered in `contracts/json-schemas/appointments-staff-pool-scope.schema.json` and `TenantSetting::SCHEMA_MAP` (with a brief ADR addendum per `AGENTS.md` rule on `app/Core` edits):
  - Payload: `{ "scope": "department" | "institution" }`
  - Default when unset: `{ "scope": "department" }`
- **Behavior (Zero Department Names / Special Cases in Code — Enforced in Both Picker & Role Assignment Actions):**
  - **Server-side enforcement (`AssignRoleAction` & `ReplaceRoleAction`):** Both `POST /api/v1/role-assignments` and `POST /api/v1/role-assignments/replace` enforce `appointments.staff_pool_scope` server-side (not just in the picker) when appointing staff/batch roles (`lecturer`, `demonstrator`, `workshop_instructor`, `trade_instructor`, `tradesman`, `laboratory_assistant`, `physical_instructor`, `tutor`, `mentor`, `course_teacher`):
    - When `appointments.staff_pool_scope = "department"` (default): Target user must be an active staff member linked to the caller's department scope (`ScopeAuthorizer` `ltree` subtree + `staff_profiles.requested_department_id`). Passing a direct `user_id` of an out-of-department staff member is rejected with `403` (`UnauthorizedDelegationException`). `gen_dept_coordinator` works automatically via its own department scope label (`d_gen_*`) with **zero** special-case logic, and institution-scoped callers (`principal`, `super_admin`) pass naturally.
    - When `appointments.staff_pool_scope = "institution"`: Any active staff member (`type = 'staff'`, `status = 'active'`) in the tenant is permitted, enabling cross-department appointments.
  - **Non-retroactive:** Changing `appointments.staff_pool_scope` affects future assignments only; existing active assignments remain untouched.
- **Minimal Picker Response Contract (`GET /api/v1/staff-picker`):**
  - Gated by `RequirePermission:identity.role.assign`.
  - Query params: `search` (**required, minimum 2 characters** — `422` if missing or `< 2` chars; no full listing), optional `department_id`, and `per_page` (default `15`, **hard-capped at `25`**).
  - Returns **only** minimal non-PII fields: `{ id, name, department: { id, code, name, scope_label } | null, designations: list<string> }` (derived from active role names/assignments and `requested_department_id`; never exposes `email`, `mobile`, `registration_number`, or password/lockout fields).
- **Who Can Change the Setting:** Both **Principal** and **Super Admin** (`identity.settings.appointments.manage`). Every update writes `setting.updated` (`old_value`, `new_value`, `reason`, `ip`) to `activity('identity')`.
- **Settings UI Scope:**
  - **Super Admin (`/w/super-admin/settings`):** Add an **"Appointments & Delegation"** card inside `ControlPanelPage` (with search registry entry in `search-registry.ts`) allowing Super Admin to toggle `appointments.staff_pool_scope` (`Department scope (default)` vs `Institution-wide active staff`) with an audited reason.
  - **Principal (`/w/principal/settings`):** Add a **"Settings"** nav item (`WORKSPACE_NAV.principal`) rendering a focused Principal Settings page reusing the shared `AppointmentStaffPoolSettingCard` component (`appointments.staff_pool_scope` only — Principal does **not** see or edit Super Admin's `auth.*` or `setup` settings).
  - **Required UI Helper Text:** `AppointmentStaffPoolSettingCard` explicitly states: *"Changes apply to new role assignments only; existing active assignments are not revoked or modified."*

---

## 6. Impersonation UI

### 6.1 Ship Timing Decision
**Ship Impersonation UI in its own dedicated PR (`PR W3`)**, after `PR W1a` (Backend), `PR W1b` (Workspaces v1), and `PR W2` (Role Assignment UI).

**Reasoning:** Next.js uses HttpOnly BFF session cookies (`cl_session`, `cl_ident` in `session-cookie.ts`). Starting and stopping impersonation requires safe BFF cookie swap/restore mechanics (`/api/session/impersonate/start` and `/stop`) plus `AppShell` banner & expiry auto-lock state, which are orthogonal to workspace/role pages and safer to review and test independently.

### 6.2 Security, Entry Points & UX Flow
- **Who may impersonate whom:**
  - Gated by `identity.user.impersonate` (`super_admin` only in `IdentityModule.php`).
  - `ImpersonateUserAction` rejects: self-impersonation, nested impersonation, and impersonating another `super_admin` (`403`).
- **Entry Point:**
  - Row action **"Impersonate (Read-Only)"** in `/w/super-admin/users` (`UserDirectory`).
  - Disabled/hidden unless `capabilities.includes('identity.user.impersonate')`, `!isImpersonating`, `target.id !== currentUser.id`, `target.status === 'active'`, and `!target.assignments.some(a => a.role_key === 'super_admin')`.
- **Start Dialog (`ImpersonateUserDialog`):**
  - Displays target user's name, active roles/workspaces, and explicit read-only audit notice.
  - Fields matching `ImpersonateRequest.php`: `ticket` (3–64 chars), `reason` (10–255 chars), `duration_minutes` (`15`, `30` default, or `60`).
- **BFF Session Swap & Restore (`frontend/apps/web/src/app/api/session/impersonate/...`):**
  - **`cl_imp_admin` Cookie Security:** `httpOnly: true`, `secure: isProduction`, `sameSite: "lax"`, never exposed to browser JS, with `maxAge` strictly **bounded by the impersonation `expires_at`** (`Math.max(0, expiresAt - now)`). Cleared (`maxAge: 0`) on manual stop, expiry, revocation, or logout.
  - `POST /api/session/impersonate/start`: Reads `cl_session` (rejects if `cl_imp_admin` already exists), calls `POST /api/v1/impersonation`, stores original admin token into `cl_imp_admin` (bounded by `expires_at`), sets `cl_session` to the impersonation token (`maxAge` bounded by `expires_at`), and lets client refresh `/api/v1/me` and redirect to `getLandingRoute(targetUser)`.
  - `POST /api/session/impersonate/stop`: Calls `POST /api/v1/impersonation/stop`, clears `cl_imp_admin` and `cl_session` (`maxAge: 0`). If stopping **before expiry** with a valid `cl_imp_admin`, restores `cl_session = cl_imp_admin` and navigates back to `/w/super-admin/users`. If **expired or revoked** (`cl_imp_admin` missing/expired or backend reports expired/revoked), clears all session cookies and **redirects to `/login`** — **never** falling back to a stale token.
  - `POST /api/session/logout`: Clears `cl_session`, `cl_ident`, and `cl_imp_admin`.
- **Persistent Banner & Countdown (`ImpersonationBanner` in `AppShell`):**
  - Rendered above `AppShell` header whenever `/api/v1/me` reports `impersonation.is_impersonating === true` (persists across reloads). Shows target user name, **Read-Only** badge, ticket & reason, live `MM:SS` countdown (`aria-live="polite"`), and **"End Impersonation"** button.
- **Read-Only Enforcement & Expiry Auto-Lock:**
  - While impersonating, `isImpersonating` disables mutating controls across workspaces (`title="Disabled in read-only impersonation mode"`). Backend `EnforceImpersonationRestrictions` is **default-deny across all modules** (no per-module opt-in; covers safe methods + `/impersonation/stop` only, including `audit.bypass_transaction` routes).
  - At `00:00` or on `401 impersonation_expired`, a non-dismissible **Session Expired Lock Modal** blocks the UI, clears/invalidates cookies, and prompts **"Sign in again"** (`/login`) — never falling back to a stale token.

---

## 7. Permission Matrix, Backend Gaps & API-First PR Split

### 7.1 Permission Matrix for New Screens, Settings & Actions

| Screen / Setting / Action | Required Permission(s) | Scope Check | Allowed Workspaces / Roles |
| :--- | :--- | :--- | :--- |
| HOD Overview, Dept Batches, Dept Staff List | `organisation.batch.view`, `identity.user.view` | `managing_path` or `home_path` (`batch.view`), dept scope (`user.view`) | `hod` |
| Gen Coordinator Overview, S1/S2 Batches, Staff List | `organisation.batch.view`, `identity.user.view` | `d_gen_aided` / `d_gen_sf` | `coordinator` (`gen_dept_coordinator`) |
| Academic / Workshop / SF Coordinator Overview & Batch List | `organisation.batch.view` | `stream` / `workshop_section` / `institution` | `coordinator` (`academic_coordinator`, `workshop_superintendent`, `sf_office`) |
| Teaching Placeholder Overview | `organisation.batch.view` (or teaching assignment) | Dept / Batch / Offering | `teaching` |
| Batch Students Directory (View) | `students.student.view` | `managing_path` or `home_path` | `principal`, `hod`, `coordinator` (`gen_dept_coordinator`*), `tutor-mentor` (`tutor`) |
| Create / Update / Import Students & Issue Credentials | `students.student.create`, `.update`, `.import`, `students.credentials.issue` | `managing_path` **only** (rejects branch HOD on S1/S2) | `principal`, `hod` (S3–S6), `coordinator` (`gen_dept_coordinator`* S1–S2), `tutor-mentor` (`tutor`) |
| Minimal Staff Picker (`GET /api/v1/staff-picker`) | `identity.role.assign` | `appointments.staff_pool_scope`: `department` (caller's dept scope) or `institution` (all active staff) | `super-admin`, `principal`, `hod`, `coordinator`, `tutor-mentor` (`tutor`) |
| Assign / End / Replace Role Assignment & History | `identity.role.assign` + `DelegationRule` | `managing_path` **only** (`assigner` scope; `hod` appointed by `principal` / `super_admin` only) | `super-admin`, `principal`, `hod`, `coordinator` (`gen_dept_coordinator`), `tutor-mentor` (`tutor` -> `mentor`) |
| Tenant Auth & Setup Settings (`auth.*`, `/setup`) | `identity.settings.auth.manage`* (or `EnsureSuperAdminAtInstitutionScope`) | `institution` | `super-admin` only |
| Tenant Appointment Pool Setting (`appointments.staff_pool_scope`) | `identity.settings.appointments.manage`* | `institution` | `super-admin`, `principal` |
| Scoped Application Audit Trail (`GET /audit-logs`) | `identity.audit.view` | Role-tiered (allowlist for `super_admin`; dept/batch for lower roles — see §7.2 Gap 3) | `super-admin`, `principal`, `hod`, `coordinator` (`gen_dept_coordinator`*), `tutor-mentor` (`tutor`*) |
| Forensic DB Audit (`db_audit_events`) | Separate forensic permission (`audit.forensic.view`*, not in hierarchical `/audit-logs`) | Narrowly granted (not part of standard academic audit view) | Dedicated forensic holder only |
| Start / Stop Impersonation | `identity.user.impersonate` | Institution (`super_admin` only; no self/nested/super_admin target) | `super-admin` |

*\*Indicates permission binding added or updated in PR W1a.*

### 7.2 Backend Gaps Discovered (API-First)

1. **`StudentsModule.php` missing `gen_dept_coordinator`:**
   - Grant `gen_dept_coordinator` `students.student.view`, `students.student.create`, `students.student.update`, `students.student.import`, and `students.credentials.issue` in `StudentsModule::rolePermissions()`.

2. **Default-Deny Read-Only Impersonation Across All Modules (`EnforceImpersonationRestrictions`):**
   - `backend/routes/api.php` wraps its group in `[EnsurePasswordNotMustChange::class, EnforceImpersonationRestrictions::class]`, whereas module route files such as `backend/app/Modules/Students/Routes/api.php` only apply `['auth:sanctum', 'module:students']`.
   - **Fix (`PR W1a-3`):** Enforce `EnforceImpersonationRestrictions` **globally on the `api` middleware pipeline** (default-deny across all modules, with **no per-module opt-in**; `$middleware->priority` in `bootstrap/app.php` already orders `Authenticate` before `EnforceImpersonationRestrictions`). Only safe methods (`GET`, `HEAD`, `OPTIONS` without `without_impersonation`) and `POST /api/v1/impersonation/stop` are allowed — explicitly covering `audit.bypass_transaction` routes (`student-imports/preview`, `student-imports/{id}/issue-credentials`, `staff-imports/preview`, `users/bulk-approve`, `me/avatar`). Also apply `EnsurePasswordNotMustChange` consistently.

3. **Scoped `GET /api/v1/audit-logs` (`ListAuditLogsAction.php`, `IdentityModule.php`, `activity_log`) + Super Admin Allowlist:**
   - Grant `identity.audit.view` to `hod`, `gen_dept_coordinator`, `academic_coordinator`, and `tutor`.
   - Add nullable indexed scope-tag columns on `activity_log` (`department_scope_label`, `batch_scope_label`, `subject_user_id`) populated at write time by `Identity`, `Organisation`, and `Students` actions.
   - **Super Admin Default-Deny Allowlist in `ListAuditLogsAction`:** Restrict `super_admin` on `GET /api/v1/audit-logs` using a **default-deny** allowlist (any unlisted `log_name` or unlisted `event` is hidden by default), permitting ONLY:
     - User lifecycle (`user.*`, `staff_import.*` in `identity`/`security`)
     - Role assignments (`role_assignment.*`, `principal.*` in `rbac`)
     - Credential issuance (`students.credentials.issued`, `students.credentials.reset` in `students`; `user.password_reset`, `user.password_changed` in `security`)
     - Impersonation sessions (`impersonation.*` in `security`)
     - System config & setup (`setting.updated`, `setup.*` in `identity`/`organisation`)
     All other academic/student-record/batch/organisation events (`students.student.*`, `organisation.batch.*`, `organisation.sub_batch.*`, etc.) and any unlisted `log_name` values are denied by default.
   - **Hierarchy Scoping for Academic Roles in `ListAuditLogsAction`:**
     - `principal`: `['identity', 'organisation', 'rbac', 'students']` across institution.
     - `hod` / `gen_dept_coordinator`: `['identity', 'organisation', 'rbac', 'students']` matching caller's department scope (`department_scope_label` or batches under caller's dept `managing_path`/`home_path`).
     - `tutor`: `['identity', 'organisation', 'rbac', 'students']` matching caller's assigned `batch_scope_label`.
   - **Forensic `db_audit_events` Isolation:** Keep `db_audit_events` strictly separate under its own `audit.forensic.view` permission (not bundled into `identity.audit.view`), ensuring hierarchical `/audit-logs` never exposes raw DB diffs.

4. **Atomic Singleton Role Replacement (`POST /api/v1/role-assignments/replace`):**
   - Add `ReplaceRoleAction`, `ReplaceRoleRequest`, and `POST /api/v1/role-assignments/replace` (`RequirePermission:identity.role.assign`), modeled on `ReplacePrincipalAction` (`pg_advisory_xact_lock`, `DelegationRule` check, `reason` 5–500 chars, optional/required `order_record`, revoking old + activating new in one transaction).

5. **`appointments.staff_pool_scope` Setting + Settings Split + Minimal Staff Picker (`GET /api/v1/staff-picker`) + Action Enforcement:**
   - Add `contracts/json-schemas/appointments-staff-pool-scope.schema.json` (`{ "scope": "department" | "institution" }`), register in `TenantSetting::SCHEMA_MAP` (with ADR addendum), and add `'appointments.staff_pool_scope' => ['scope' => 'department']` to `GetTenantSettingsAction::WHITELISTED_DEFAULTS`.
   - Update `/api/v1/settings` routes and `IdentityModule` permissions so `identity.settings.auth.manage` (`super_admin`) governs `auth.*`, while `identity.settings.appointments.manage` (`super_admin`, `principal`) governs `appointments.staff_pool_scope` (returning only caller-permitted keys on `GET /api/v1/settings`). Every change logs `setting.updated` (`old_value`, `new_value`, `reason`, `ip`).
   - Enforce `appointments.staff_pool_scope` server-side in `AssignRoleAction` and `ReplaceRoleAction` (rejecting out-of-department target `user_id`s with `403` in `department` mode, allowing any active staff in `institution` mode).
   - Add `GetStaffPickerAction` + `GET /api/v1/staff-picker` (`RequirePermission:identity.role.assign`), requiring `search` (min 2 chars, no full listing), capping `per_page` (max 25), returning `{ id, name, department, designations }` only, and filtering by caller's department scope when `appointments.staff_pool_scope = 'department'` (zero department-name special cases) or all active staff when `'institution'`.

6. **`active_students_count` on Scoped Batch List (`BatchController::index`):**
   - Add `active_students_count` to `GET /api/v1/batches` (`BatchController::index` list endpoint only) computed via **one grouped, scoped query** over the visible batch IDs (`Batch::visibleTo($user, 'organisation.batch.view')`).
   - **ADR-0007 Module Boundary Compliance:** Define a contract in `App\Modules\Organisation\Contracts\BatchStudentCountContract` (e.g., `countActiveByBatchIds(array $batchIds): array<string, int>`) implemented by `App\Modules\Students` so `Organisation` never imports `BatchEnrollment` directly.

7. **Impersonation Metadata in `GET /api/v1/me` & Expired `/impersonation/stop` Fix:**
   - Update `MeController::respondWithMe()` to return `impersonation: { is_impersonating, session_id, impersonator: { id, name }, ticket, reason, started_at, expires_at, read_only } | null`.
   - Update `EnforceImpersonationRestrictions.php` so `POST /api/v1/impersonation/stop` is permitted even after `expires_at` has passed.

8. **Frontend Bugfix (`PR W1b`):**
   - Fix `UserDirectory.tsx` line 209 (`identity.role_assignment.create` → `identity.role.assign`).

### 7.3 API-First PR Split & Merge Order

| Order | PR | Scope | Key Deliverables |
| :--- | :--- | :--- | :--- |
| **1** | **PR W1a-1 (Backend)** | Audit allowlist & scoping | Default-deny Super Admin audit allowlist in `ListAuditLogsAction` (hiding unlisted `log_name` / academic events); `activity_log` scope-tag columns & write-time tagging; scoped `GET /api/v1/audit-logs` for `principal`, `hod`, `gen_dept_coordinator`, `tutor`; `audit.forensic.view` separation from `identity.audit.view`; Pest tests. |
| **2** | **PR W1a-2 (Backend)** | Staff pool & role replace | `appointments.staff_pool_scope` setting + `contracts/json-schemas/appointments-staff-pool-scope.schema.json` + `TenantSetting::SCHEMA_MAP` ADR addendum + `identity.settings.appointments.manage` (`principal` + `super_admin`); `AssignRoleAction` & `ReplaceRoleAction` server-side enforcement; `POST /api/v1/role-assignments/replace`; `GET /api/v1/staff-picker` (min 2-char `search`, `per_page` max 25); `contracts/openapi.yaml` + `@academic-suite/api-client`; Pest tests. |
| **3** | **PR W1a-3 (Backend)** | Batches, Gen Coord & Impersonation | Grouped `active_students_count` on `GET /api/v1/batches` (`BatchStudentCountContract`); `gen_dept_coordinator` permissions in `StudentsModule`; global default-deny `EnforceImpersonationRestrictions` across all modules (incl. `audit.bypass_transaction` routes); `GET /api/v1/me` `impersonation` metadata; expired `POST /api/v1/impersonation/stop` fix; `contracts/openapi.yaml` + `@academic-suite/api-client`; Pest tests. |
| **4** | **PR W1b (Frontend)** | Workspaces v1 & Settings UI | *(Starts after W1a-1, W1a-2, W1a-3 merge)* `WORKSPACE_NAV` + `AppShell` icons + `WorkspaceBreadcrumbs`; `/w/hod/*`, `/w/tutor-mentor/*`, `/w/coordinator/*`, `/w/teaching`, `/w/principal/settings`; `HodOverview`, `TutorOverview`, `CoordinatorOverview`, `TeachingPlaceholder`; `AppointmentStaffPoolSettingCard` (`/w/super-admin/settings` & `/w/principal/settings`); extracted `AuditLogViewer`; workspace-aware `BatchesPage`, `BatchDetailPage`, `UserDirectory` (`identity.role.assign` fix); Vitest tests. |
| **5** | **PR W2 (Frontend)** | Role Assignment, Replace & History UI | Unified `RoleAssignmentDialog` (`GET /api/v1/staff-picker`), inline `409` → `ReplaceRoleDialog` (`POST /role-assignments/replace`), `AuditedReasonDialog` end-dating, `RoleHistoryDrawer` (`active_only=false`), multi-role badges in `UserDirectory`, Gen Dept Coordinator `kind === 'general'` filter; Vitest tests. |
| **6** | **PR W3 (Frontend + BFF)** | Impersonation UI | BFF `/api/session/impersonate/start` & `/stop` (`cl_imp_admin` httpOnly/Secure/SameSite bounded by `expires_at`, `/login` fallback on expiry/revocation) + `/api/session/logout` cleanup; `ImpersonateUserDialog` in `/w/super-admin/users`; `ImpersonationBanner` in `AppShell` with live `MM:SS` countdown; client `isImpersonating` read-only gating; `ImpersonationExpiredModal` auto-lock; Vitest tests. |

---

## 8. Frontend Structure, Reuse & Accessibility

### 8.1 Component Reuse & Refactoring Plan
- **Strict Monorepo Discipline:** Use UI primitives exclusively from `@academic-suite/ui` and semantic design tokens (`bg-primary`, `text-muted-foreground`, `border-border`) — zero hardcoded colors, zero `components/ui/` files, and zero raw `fetch()` calls to backend endpoints (always `@academic-suite/api-client`, except same-origin BFF `/api/session/*`). Maintain Noto Sans Malayalam typography safety.
- **Reuse Map:**
  - `BatchesPage` & `BatchDetailPage`: Add optional `workspace` / `managedDepartmentIds` props; render `active_students_count`; per-batch `isManagedBatch` controls write buttons.
  - `BatchStudentsSection`, `StudentFormDialog`, `StudentImportWizardDialog`, `StudentImportHistoryCard`, `IssueCredentialsDialog`, `CredentialsPrintSheet`: Reused directly inside `/w/hod/batches/[id]`, `/w/coordinator/batches/[id]`, and `/w/tutor-mentor/batches/[id]`.
  - `UserDirectory`: Add optional `departmentId`, `allowedActions`, and `importHref` props; fix `identity.role.assign` check; render all active `role · scope` badges per user.
  - `AppointmentStaffPoolSettingCard` (new shared component in `components/settings/`): Renders `appointments.staff_pool_scope` selector (`Department` vs `Institution`) + `AuditedReasonField`; mounted in both Super Admin `ControlPanelPage` and `/w/principal/settings`.
  - `AuditControlPane` → extract `AuditLogViewer` into `components/audit/AuditLogViewer.tsx` with `workspace` / `availableCategories` props; reuse across Super Admin, Principal, HOD, Gen Coordinator, and Tutor.
  - `DepartmentHierarchyPage` → extract role-assignment/revoke/409-replace dialogs into `components/roles/` backed by `GET /api/v1/staff-picker`, shared by Principal, HOD, Gen Coordinator, and Tutor.
  - `AuditedReasonDialog`, `StatCard`, `EmptyState`, `ErrorState`, `WorkspaceForbiddenState`: Reused verbatim.

### 8.2 Navigation, Breadcrumbs, States & Mobile / Accessibility
- **Sidebar & Icons:** Extend `NavIconKey` in `navigation.ts` and `NAV_ICONS` in `AppShell.tsx` (`staff`, `settings`, `batches`, `audit`). Populate `WORKSPACE_NAV.hod`, `WORKSPACE_NAV.coordinator` (conditionally filtering `gen_dept_coordinator` vs other coordinators), `WORKSPACE_NAV["tutor-mentor"]`, and add `Settings` (`/w/principal/settings`) to `WORKSPACE_NAV.principal`.
- **Breadcrumbs:** Extend `SEGMENT_LABELS` in `WorkspaceBreadcrumbs.tsx` for `staff`, `audit`, `batches`, `settings`, and `students`.
- **Loading / Empty / Error States:** Every page renders `<Skeleton>` placeholders while loading, `<EmptyState>` when empty, `<ErrorState>` parsing RFC 7807 `ProblemDetails`, and `<WorkspaceForbiddenState>` on `403`.
- **Accessibility & Mobile:**
  - Dialogs trap focus, close cleanly on `Escape`, and restore focus to the trigger control.
  - `aria-live="polite"` on the impersonation countdown banner and async role/setting save confirmations.
  - `WorkspaceSwitcher` renders a bottom `Sheet` on mobile (`useIsMobile()`); tables wrap cleanly or stack to cards down to 375px width.

---

## 9. Testing Plan (GitHub CI)

### 9.1 Backend (Pest — `composer check`)
- **Scope Isolation:**
  - `CE` HOD cannot view `ME` staff, batches, students, or imports (`403` / empty scoped list).
  - `CE` HOD can view `CE S1` (`home_path`), gets `403` on `CE S1` student create/import/credentials, batch edit, promote, or tutor assignment.
  - `GEN_AIDED` Coordinator can view, create, import students, issue credentials, assign `tutor`, and promote `CE S1 → S2 → S3`; after S2 → S3 promotion, `GEN_AIDED` Coordinator loses governance (`403`) and `CE` HOD gains full governance.
  - `GET /api/v1/batches` returns accurate scoped `active_students_count` per visible batch without cross-module boundary violations (`ModuleBoundaryTest`).
- **Staff Pool Setting, Server-Side Enforcement & Minimal Picker:**
  - `appointments.staff_pool_scope` defaults to `'department'`; both `principal` and `super_admin` can switch between `'department'` and `'institution'` with `setting.updated` logged; `hod`, `gen_dept_coordinator`, and `tutor` receive `403` attempting to change it; `principal` receives `403` attempting to edit `auth.*` settings.
  - **Action-level enforcement:** In `'department'` mode, `POST /role-assignments` and `POST /role-assignments/replace` **refuse (`403`)** when an HOD or Gen Dept Coordinator passes a direct `user_id` of a staff member outside their department scope; in `'institution'` mode, assigning/replacing an out-of-department active staff member by direct `user_id` **succeeds** (`201` / `200`).
  - `GET /api/v1/staff-picker` rejects missing or `< 2`-character `search` (`422`, no full listing), caps `per_page` at `25`, omits PII (`email`, `mobile`, `registration_number`), and filters by department scope in `'department'` mode (including `gen_dept_coordinator` in `GEN_AIDED` / `GEN_SF` with zero special-case code) vs all active staff in `'institution'` mode.
  - `hod` assignment via `POST /role-assignments` remains restricted to `principal` / `super_admin` (`403` if HOD attempts to assign `hod`).
- **Tutor & Mentor Scoping:**
  - Tutor of Batch A can view/create/import/issue credentials for Batch A, gets `403` for Batch B; multi-batch tutor accesses both A and B only.
  - `mentor`-only receives `403` on `/students` and `/sub-batches` write endpoints; `tutor` receives `403` on `POST/PUT/DELETE /sub-batches`.
- **Role Assignment & Replace:**
  - Duplicate singleton (`hod`, `gen_dept_coordinator`, `academic_coordinator`, `workshop_superintendent`, `tutor`) returns `409`.
  - `POST /role-assignments/replace` atomically revokes outgoing (`is_active = false`, `valid_to`, `reason`) and activates incoming in one transaction.
  - `DELETE /role-assignments/{id}` sets `valid_to` and preserves history (`active_only=false`); `DelegationRule` rejects unauthorized role/scope pairs (`403`).
- **Audit Visibility & Forensic Isolation:**
  - `super_admin` `GET /api/v1/audit-logs` uses a default-deny allowlist: returns ONLY allowlisted categories (user lifecycle, role assignment, credential issuance, impersonation sessions, system config), excludes academic/student-record/batch events, and **hides any unlisted `log_name`** (verified by a dedicated Pest test).
  - `hod` sees only their department's logs; `tutor` sees only their batch's logs; `principal` sees institution logs across departments including `'students'`.
  - Forensic `db_audit_events` permission (`audit.forensic.view`) is tested separately from `identity.audit.view` (unauthorized callers receive `403`; authorized forensic query succeeds without exposing via `/audit-logs`).
- **Impersonation:**
  - `GET /api/v1/me` includes `impersonation` metadata while impersonating and `null` after stop.
  - Default-deny `EnforceImpersonationRestrictions` blocks mutating requests across all modules (`403`), explicitly tested on: `POST /api/v1/student-imports/preview`, `POST /api/v1/student-imports/{id}/commit`, `POST /api/v1/student-imports/{id}/issue-credentials`, `POST /api/v1/students/{student}/reset-credentials`, `POST /api/v1/role-assignments`, `POST /api/v1/role-assignments/replace`, and `DELETE /api/v1/role-assignments/{id}` (including `audit.bypass_transaction` routes).
  - `POST /api/v1/impersonation/stop` succeeds even after `expires_at` has passed.

### 9.2 Frontend (Vitest — `pnpm run check`)
- **Workspace & Permission Gating:**
  - HOD viewing S1/S2 batch renders read-only badge and hides/disables write controls; S3–S6 batch enables them.
  - Batch list renders `active_students_count`; single-batch vs multi-batch Tutor overview and batch-switcher rendering; `mentor`-only placeholder shell.
  - `gen_dept_coordinator` sees full S1/S2 governance nav while `academic_coordinator`/`sf_office`/`workshop_superintendent` (read-only batch list + shell, no pending-staff approvals) and `teaching` render placeholder shells.
- **Settings & Role Assignment UI:**
  - `AppointmentStaffPoolSettingCard` renders in both `/w/super-admin/settings` and `/w/principal/settings`, validates reason, and updates `appointments.staff_pool_scope`.
  - `409` response renders current holder details and triggers `ReplaceRoleDialog`; minimal staff picker displays name, department, and designation; `AuditedReasonDialog` handles end-dating; multi-role user row displays all active badges; Role History drawer lists ended rows (`active_only=false`).
- **Impersonation UI & BFF:**
  - Start dialog validates ticket (3–64), reason (10–255), duration (`15`/`30`/`60`), and hides entry action on `super_admin` / self / inactive targets.
  - Persistent banner displays target name, ticket, reason, and `MM:SS` countdown; `isImpersonating` disables mutating controls; countdown `00:00` or `401 impersonation_expired` opens lock modal; BFF route tests verify `cl_session` ↔ `cl_imp_admin` swap and restore.

---

## 10. Out of Scope, Risks & Simplifications

### 10.1 Out of Scope (Follow-Up Modules)
- Timetable, Period Attendance, Mentoring Diary, Student & Staff Leave workflows, CIA / ESE Assessment Marks, Subject Offerings & Subject-Teacher assignment UI (`Academics` module), Parent Portal UI, Student Portal UI, and Chairman workspace.
- Creating/editing `course_offering` records (and assigning `course_teacher` to real offerings — deferred until `Academics` ships).
- Forensic `db_audit_events` UI viewer (permission & backend isolation only in Stage A).

### 10.2 Technical Risks & Mitigations
1. **Audit `activity_log` Backfill:** Pre-W1a `activity_log` rows lack `scope_tags`. *Mitigation:* New columns are nullable; deterministic backfill tags unambiguous `rbac`/`students` rows, while untagged historical rows stay Principal-visible (and allowlist-filtered for Super Admin) so nothing leaks cross-department.
2. **Cookie Size & Multi-Tab Impersonation:** Storing `cl_session`, `cl_ident`, and `cl_imp_admin` in separate HttpOnly cookies stays well under the 4 KB limit, and hydrating `impersonation` from `/api/v1/me` keeps multiple open tabs consistent.
3. **`app/Core` Governance (`TenantSetting::SCHEMA_MAP`):** Adding `appointments.staff_pool_scope` to `TenantSetting::SCHEMA_MAP` touches `app/Core`. *Mitigation:* Include the required ADR addendum in `docs/adr/` alongside `contracts/json-schemas/appointments-staff-pool-scope.schema.json` in `PR W1a`.

### 10.3 Intentional Simplifications
- **One parameterized component family:** Reuse `BatchesPage`, `BatchDetailPage`, `UserDirectory`, `AppointmentStaffPoolSettingCard`, and `AuditLogViewer` with workspace/scope props instead of maintaining duplicate page trees.
- **Minimal staff picker endpoint:** Keep `GET /api/v1/staff-picker` read-only with `{ id, name, department, designations }` rather than relaxing PII restrictions on `GET /api/v1/users`.
- **Clean boundaries on v1 roles:** Keep HOD appointment-only, `mentor` batch-overview-only, `tutor` sub-batch read-only, and non-Gen coordinators free of pending-staff approval UIs.
