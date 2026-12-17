# Rules for AI Agents — Rapid Rebuild Mode (1–2 Month Target)

> **Mode:** High-velocity solo-developer + multi-agent build for CampusLynk Academic Suite.
> **Previous strict standard archived at:** `docs/AGENTS.strict-archive.md` (restore for Phase 2 hardening).
> **Core principle:** Protect the few architectural invariants that are expensive to fix later (tenancy, ULIDs, module boundaries, API client). Defer heavy test/contract ceremony until the core product is working end-to-end.

Never merge pull requests, never push to `main`, no bypasses or force pushes to `main`. Open the PR, report what was verified, and stop. The owner merges.

---

## 1. Non-Negotiable Invariants (Never Break These)

These are cheap to follow now and catastrophic to fix later:

- **Database-per-Tenant Isolation**:
  - Every tenant model in `App\Modules\*` MUST use `App\Core\Tenancy\Concerns\UsesTenantConnection` and `Illuminate\Database\Eloquent\Concerns\HasUlids` (ULIDs `char(26)` for all PKs/FKs).
  - Never run tests or scripts against the dev `landlord` DB or non-test `tenant_<slug>` DBs.
- **Module Boundaries**:
  - `App\Modules\<A>` must **not** directly import `App\Modules\<B>\Models` or `Controllers`. Share data across modules via `Contracts/*`, `Events/*`, or lightweight read-only query contracts.
- **Strict PHP Typing**:
  - Every PHP file in `app/Core` and `app/Modules` starts with `declare(strict_types=1);`.
  - Do **not** modify `app/Core` unless explicitly requested.
- **Scoped RBAC**:
  - Permissions follow `<module>.<resource>.<action>`.
  - Protect routes with `auth:sanctum` and `permission:<module>.<resource>.<action>`.
  - Scoped models use `HasScopedVisibility` / `visibleTo`.
- **Frontend Discipline**:
  - Use components from `@academic-suite/ui` (do not duplicate UI primitives in `apps/web/src/components/ui/`).
  - Use semantic design tokens (`bg-primary`, `text-muted-foreground`), never hardcoded hex/rgb colors.
  - Never use raw `fetch()` or `axios` in pages/components; call the API through `@academic-suite/api-client`.

---

## 2. Speed Rules (What Is Relaxed for Rapid Build)

To ship the complete core product in **6–8 weeks**, AI agents MUST NOT waste turns on premature ceremony:

- **Pragmatic Controller / Action Split**:
  - Complex domain workflows (attendance marking/sync, R21/R26 mark calculation, CIA consolidation, leave approval, batch promotion) MUST live in `final class` Actions with `execute(...)`.
  - Simple CRUD (standard list/show/create/update/delete) may be implemented concisely in controllers with inline `$request->validate(...)` and standard JSON responses—do **not** create 5 separate boilerplate files for trivial CRUD unless needed.
- **Tests Deferred to Hardening Phase**:
  - Do **not** block feature PRs on writing exhaustive Pest feature, RBAC matrix, cross-tenant, or Playwright E2E suites.
  - **Exception:** Pure calculation engines (especially **R21/R26 Assessment & CIA math**) MUST have fast unit tests against golden fixtures.
  - Verify your changes with a quick sanity check (`php artisan route:list`, `pnpm --filter web typecheck`, or targeted smoke test) and move on.
- **Batch OpenAPI & Client Sync**:
  - Do **not** hand-edit `contracts/openapi.yaml` for every tiny WIP commit. Update the OpenAPI spec and run `pnpm --filter @academic-suite/api-client generate` **once per module slice** (when endpoints stabilize) so frontend + backend stay typed without per-PR friction.
- **No Premature Hardening or Gold-Plating**:
  - Do not write new ADRs, audit trigger backfills, partition managers, offline PWA sync engines, or CI pipeline refactors unless explicitly asked.
  - Ship **working vertical slices** (Migration → Backend API → Frontend UI) first.

---

## 3. Multi-Agent Parallelism Strategy

When building multiple modules or full-stack features:

1. **Vertical Slice First**: For any new module, define the DB schema + API endpoints + TypeScript types first so backend and frontend can be built in parallel.
2. **Parallel Independent Modules**: Once `Academics` (courses, offerings, timetable) is in place, `Attendance`, `Assessment`, `Mentoring`, `Leave`, and `Communication` are independent and should be built in parallel across separate branches/agents.
3. **Skip Low-Value Legacy Features**: Do not blindly port all 588 legacy routes. Only build what is in the active phase plan; defer niche legacy features (biometric face/geofence, online mock test engine, NBA/OBE surveys, AI QP generator, offline PWA) until after core cutover.

---

## 4. Fast Definition of Done (Rapid Mode)

A feature/module slice is **Done** when:
1. Migrations run cleanly on a fresh tenant DB (`php artisan tenants:migrate`).
2. Backend endpoints work with `auth:sanctum` + `permission:*` middleware and `declare(strict_types=1);`.
3. `@academic-suite/api-client` is updated for the slice and `pnpm --filter web typecheck` passes.
4. Frontend UI is wired up end-to-end using `@academic-suite/ui` tokens/components.
5. (For Assessment/Calculation logic only) Unit tests pass for the math rules.

---

## 5. Quick Commands

- **Scaffold module**: `php artisan make:module <ModuleName>`
- **Sync permissions**: `php artisan permissions:sync`
- **Backend lint (optional fast check)**: `cd backend && composer lint`
- **Frontend API client**: `cd frontend && pnpm --filter @academic-suite/api-client generate`
- **Frontend typecheck**: `cd frontend && pnpm --filter web typecheck`
