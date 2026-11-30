Academic Suite (CampusLynk Next / Carmel LINX)

Multi-tenant Academic Management System built for Kerala Polytechnic Colleges (Pilot: Carmel Polytechnic College). Designed to run as either an On-Premise Appliance (onprem) or Cloud SaaS (cloud) from a single codebase.

1. Current Capabilities
Core Platform (backend/app/Core)
Database-per-Tenant Isolation (ADR-0001, ADR-0010): Every college owns an isolated PostgreSQL database (ULID primary/foreign keys) behind PgBouncer in transaction pooling mode (ADR-0009) with separate owner and least-privilege runtime DML roles (ADR-0012).
Scoped RBAC & ltree Hierarchy (ADR-0004, ADR-0005, ADR-0013, ADR-0014): Canonical <module>.<resource>.<action> permissions, dual managing_path / home_path visibility scoping, btree_gist singleton role exclusion (principal, hod), and 30-minute audited read-only impersonation.
Settings, Setup & File Storage (ADR-0015, ADR-0016, ADR-0018): JSON Schema–validated tenant settings (contracts/json-schemas/), first-run setup wizard state machine, and multi-profile file storage adapters.
Strict Modular Monolith: Enforced via Pest architecture tests (ModuleBoundaryTest, OpenApiContractSyncTest, RouteProtectionAuditTest) and a Controller -> final Action -> Model pipeline.
Implemented Modules
Identity (backend/app/Modules/Identity): Sanctum authentication with configurable token lifetimes and login throttling (ADR-0011), staff self-registration and approval, bulk staff spreadsheet import (openspout/openspout), user & scoped role assignment management, profile & avatar upload/BFF proxy, active session management, password change audit, and activity logging (spatie/laravel-activitylog).
Organisation (backend/app/Modules/Organisation): Departments, Programs, Batches, and Sub-batches CRUD; server-previewed semester promotion with idempotency and 422 guards; and a Governance Rules matrix with active batch impact preview.
Web Application (frontend/apps/web)
Role-Based Workspaces: /w/super-admin/* (users, bulk import, principal handoff, tenant settings) and /w/principal/* (departments, programs, batches & sub-batches, governance rules, users & import, audit logs), plus /setup, /login, /register-staff, /change-password, /profile, and /design-system.
Monorepo Packages:
@academic-suite/ui: Authoritative semantic-token UI component library with Malayalam (Noto Sans Malayalam) typography support.
@academic-suite/api-client: Strongly typed client generated from contracts/openapi.yaml with RFC 7807 ProblemDetails error handling.
@academic-suite/core: Shared domain utilities and logic.
@academic-suite/config: Shared ESLint, TypeScript, and Tailwind configurations.
2. Repository Structure
text
.
├── backend/                  # Laravel 12 headless API (FrankenPHP / Octane)
│   ├── app/Core/             # Tenancy, Scoped RBAC, Storage, Validation, Modules
│   ├── app/Modules/          # Isolated domain modules (Identity, Organisation)
│   └── tests/                # Pest Feature, Unit, and Architecture tests
├── frontend/                 # pnpm + Turborepo monorepo
│   ├── apps/web/             # Next.js 16 App Router application
│   └── packages/             # ui, api-client, core, config
├── contracts/                # OpenAPI 3 spec (openapi.yaml) & JSON Schemas
├── deploy/                   # Dockerfiles, on-prem & cloud Compose stacks, k8s
├── docs/                     # Specs, module docs, glossary, and ADRs (0001–0018)
├── compose.dev.yml           # Local development Docker stack with hot-reload
└── AGENTS.md                 # Authoritative engineering & AI agent rules
3. Tech Stack & Verified Versions
Component	Version	Notes
PHP	8.4	CLI + dunglas/frankenphp:1-php8.4-bookworm runner
Laravel	12.71.0	Headless API only (laravel/octane: 2.22.0, laravel/sanctum: 4.3.3)
Pest	3.8.7	Feature, unit & architecture tests (pest-plugin-laravel: 3.2.0)
Larastan	3.13.2	PHPStan Level 8 strict static analysis
Laravel Pint	1.32.1	Code style enforcement
PostgreSQL	17-alpine	Database-per-tenant architecture with ltree & btree_gist
PgBouncer	v1.26.0-p0	Transaction pooling (pool_mode = transaction), pinned by digest
Redis	7-alpine	Cache, queues & session storage
Node.js	22 LTS	>=22.0.0 (node:22-alpine in Docker)
pnpm	9.15.9	Monorepo package manager (packageManager field)
Turborepo	2.11.9	Monorepo task runner
Next.js	16.4.6	App Router, standalone output
React / React DOM	19.3.1	Server Components first (@tanstack/react-query: 5.108.4)
Tailwind CSS	4.3.3	v4 CSS-first pipeline (@tailwindcss/postcss: 4.3.3)
TypeScript	5.9.3	Strict mode across all packages
Vitest	4.1.12	Frontend unit & component tests
ESLint	9.39.5	Flat config + typescript-eslint: 8.71.2 + discipline checks
Note on frontend/.npmrc (node-linker=hoisted)

For Windows host compatibility (avoiding EPERM symlink privilege errors and MAX_PATH limits without Developer Mode), frontend/.npmrc sets node-linker=hoisted. Keep every package's package.json explicit, rely on pnpm typecheck to catch undeclared imports, and verify Linux container builds (deploy/docker/Dockerfile.web) with --frozen-lockfile.

4. Prerequisites
Docker Desktop (or Docker Engine on Linux) with Compose V2
Node.js 22 LTS (>=22.0.0)
pnpm 9 (pnpm@9.15.9 via corepack enable or global install)
PHP 8.4 with extensions: pdo_pgsql, pgsql, redis, bcmath, intl, zip
Composer 2 (>=2.8.0)
5. Quick Start
Local Development Stack (Hot-Reload)

Start infrastructure and dev services:

bash
docker compose -f compose.dev.yml up -d

Provision the local development tenant (one-time setup):

bash
cd backend
php artisan landlord:migrate
php artisan tenants:create "Dev College" dev localhost \
  --admin-name="Dev Admin" \
  --admin-email=admin@dev.test

(You can also run these via docker compose -f compose.dev.yml --profile ops run --rm ops php artisan ....)

On-Premise Appliance Profile (onprem)

Generate environment secrets (first install):

powershell
# Windows (PowerShell)
.\deploy\compose\onprem\init-secrets.ps1
# Linux / macOS (POSIX Shell)
sh deploy/compose/onprem/init-secrets.sh

Build and start services:

bash
docker compose -f deploy/compose/onprem/docker-compose.yml up -d --build
docker compose -f deploy/compose/onprem/docker-compose.yml ps

Run landlord migrations and bootstrap the appliance:

bash
docker compose -f deploy/compose/onprem/docker-compose.yml run --rm ops php artisan landlord:migrate
docker compose -f deploy/compose/onprem/docker-compose.yml run --rm ops php artisan app:install \
  --slug=carmel \
  --name="Carmel Polytechnic College" \
  --domain=app.carmelpoly.in \
  --admin-name="Carmel Administrator" \
  --admin-email="admin@app.carmelpoly.in"

Tear down stack:

bash
docker compose -f deploy/compose/onprem/docker-compose.yml down -v
Cloud SaaS Profile (cloud)
bash
docker compose -f deploy/compose/cloud/docker-compose.yml up -d --build
6. Service URLs & Endpoints
Service	URL	Description
Web Application	http://localhost:3000	Next.js frontend (login, setup wizard, workspaces)
API Health	http://localhost:8000/api/v1/health	Standard JSON envelope { data, meta, links }
API Up Route	http://localhost:8000/up	Laravel healthcheck endpoint
PgBouncer	localhost:6432	PostgreSQL connection pooler (pool_mode = transaction)
PostgreSQL 17	localhost:5432	Direct PostgreSQL port (landlord DB: landlord)
Redis 7	localhost:6379	Cache, queue & session store
7. Quality Gates & Development Workflow
Backend (backend/)
bash
cd backend
composer lint       # Laravel Pint (--test)
composer analyse    # Larastan Level 8
composer contract   # OpenAPI 1:1 sync & route protection audit
composer test       # Pest 3 suite (Unit, Feature, Architecture)
composer check      # Combined: lint + analyse + test

Test Suite Isolation: backend/phpunit.xml targets an isolated landlord_test database and tenant_test_ prefix. TenancyTestHelper enforces this guard so running composer test or composer check never touches your local development landlord or tenant_<slug> databases.

Frontend (frontend/)
bash
cd frontend
# Regenerate typed API client after updating contracts/openapi.yaml
pnpm --filter @academic-suite/api-client generate
pnpm lint           # ESLint (--max-warnings 0) + UI/token discipline check
pnpm typecheck      # Strict TypeScript check across all workspaces
pnpm test           # Vitest unit & component tests
pnpm build          # Production Next.js & package builds
pnpm check          # Combined: lint + typecheck + test + build
Scaffolding a New Domain Module
bash
cd backend
php artisan make:module <ModuleName>
php artisan permissions:sync

After adding endpoints, update contracts/openapi.yaml, verify with composer contract, and regenerate @academic-suite/api-client.

8. Documentation & ADR Index
AGENTS.md — Engineering standards, architecture rules, and Definition of Done.
docs/architecture_blueprint.md — Target system architecture.
docs/foundation_spec.md — Core foundation specification.
docs/role_and_permission_spec.md — Scoped RBAC, designations, and governance model.
docs/design-system.md — Design tokens, UI discipline, and bilingual typography.
docs/glossary.md — Authoritative domain terminology.
docs/modules/ — Module documentation (identity.md, organisation.md).
contracts/ — OpenAPI 3 specification and json-schemas/.
docs/adr/ — Architecture Decision Records (0001–0018):
0001: PostgreSQL database-per-tenant
0002: API versioning, envelopes & compatibility
0003: Student, staff and parent authentication
0004: Super Admin vs. Principal & audited impersonation
0005: Scope tree with home and managing department
0006: Data-driven regulation & assessment engine
0007: Configurable approval chains, notifications & module boundaries
0008: On-prem public reachability and TLS
0009: PgBouncer transaction pooling mode
0010: Tenancy core implementation mechanism
0011: Token lifetimes, login throttling & credential policies
0012: Separation of tenant owner and runtime DML roles
0013: Scope labels & deterministic hierarchy in PostgreSQL ltree
0014: Dual ltree paths & resilient role scoping
0015: Tenant-defined streams, open regulations & hardened settings
0016: First-run setup state, settings schemas & wizard lifecycle
0017: People, role assignments, workspaces & audit
0018: File storage and multi-profile adapters
