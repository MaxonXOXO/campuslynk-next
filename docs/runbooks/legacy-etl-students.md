# Legacy Student ETL Runbook (`etl:students`)

> Authoritative operator runbook for migrating the 1,055 legacy Carmel Polytechnic students into a target tenant (`dev`, `staging`, or `production`).

---

## 1. Prerequisites Gate (Target Tenant)

Before running `etl:students --dry-run` or `--commit`, the target tenant **must** have the following configured through the normal Organisation screens / setup:

1. **All 6 academic departments** with exact codes:
   - `ME`, `CE`, `EEE`, `AU`, `CT`, `EL`
2. **All 18 active batches** at the exact academic-year start years and semesters:
   - `2024` start year → `current_semester = 6` (`AU`, `CE`, `CT`, `EEE`, `EL`, `ME`)
   - `2025` start year → `current_semester = 4` (`AU`, `CE`, `CT`, `EEE`, `EL`, `ME`)
   - `2026` start year → `current_semester = 2` (`AU`, `CE`, `CT`, `EEE`, `EL`, `ME`)
3. **Explicit classroom mapping JSON** stored **outside the repository** (copy `tools/etl/classroom-map.example.json` to e.g. `/tmp/classroom-map.json` and verify every `classroom_id`, `department_code`, `start_year`, and `expected_semester`).

Pre-flight fails fast with exit code `1` and **zero writes** if any branch, batch, or semester does not match.

---

## 2. Where the ETL Runs & Dump Handling

- **Execution host:** Run on an authorized operator workstation (for `dev`/`staging`) or a restricted admin/bastion host with direct access to the target PostgreSQL/PgBouncer and `artisan` CLI (for `production`). Never run against production from an unencrypted or shared machine.
- **Dump transfer:** Copy the MariaDB `.sql` dump over an encrypted channel (`scp`/`sftp`) into a `0600` operator-only path outside the git repository.
- **Ephemeral MariaDB container:** `tools/etl/compose.etl.yml` mounts the `.sql` dump read-only (`:ro`) into a `mariadb:11` container backed by `tmpfs` (`/var/lib/mysql`) bound to `127.0.0.1:3307`.
- **Mandatory cleanup on every machine touched:**
  1. Tear down the ephemeral container (`docker compose -f tools/etl/compose.etl.yml down`) so the `tmpfs` MariaDB data disappears immediately.
  2. Securely delete the `.sql` dump file, `/tmp` mapping file, and any local report files (`shred -u` or `rm -f` after sign-off) from both the transfer source and operator/bastion host.
  3. Never commit the dump, mapping, or real-data reports to git, CI artifacts, or PR descriptions.

---

## 3. Environment Order & Pre-Commit Backup

Execute in strict order: **`dev` → `staging` → `production`** (explicit owner approval required before `production`).

Before every `--commit` run:
1. Take a full PostgreSQL backup of both `landlord` and the target `tenant_<slug>` database:
   ```bash
   pg_dump -h "$ADMIN_DB_HOST" -U "$ADMIN_DB_USERNAME" -Fc "tenant_${TENANT_SLUG}" -f "/secure-backups/tenant_${TENANT_SLUG}_pre_etl_$(date +%Y%m%d_%H%M%S).dump"
   ```
2. Run `--dry-run` and verify the sanitized reconciliation report (`total_source_rows`, `would_create`, `quarantined`, `cleared_fields_count`, `warnings_summary`).
3. Obtain explicit sign-off on the dry-run counts before running `--commit`.

---

## 4. Commit Execution

```bash
ETL_DUMP_PATH=/secure/path/carmel_dump.sql \
  tools/etl/run-students-etl.sh \
  --tenant=<slug> \
  --mapping=/secure/path/classroom-map.json \
  --report=/secure/path/commit-report.json \
  --commit \
  --confirm-tenant=<slug>
```

- `--commit` requires `--confirm-tenant=<slug>` matching `--tenant=<slug>`.
- Writes execute in chunks of 50 with one tenant transaction per chunk and `Savepoint::attempt` per student.
- Audit rows are attributed with `actor_user_id = NULL`, `source = 'console:etl:students'`, and `request_id = <etl_run_id>`.
- Re-running `--commit` is idempotent: existing normalized `admission_number` rows are skipped and never overwritten, and per-class `student_import_batches` (`source = 'legacy_etl'`) are reused without creating duplicate batches.
- Note `etl_run_id` from the output/report for rollback tracking.

---

## 5. Credential Rollout & `ttl_hours` Sequence

Imported students start with unusable random password hashes (`must_change_password = true`, `temporary_password_expires_at = NULL`). Legacy passwords are never migrated.

1. Issue credentials **per class** on distribution day using the existing `POST /api/v1/student-imports/{id}/issue-credentials` flow for each classroom's `legacy_etl` `student_import_batches` record.
2. Pass an explicit `ttl_hours` (`24`–`336`, e.g., `168` for 7 days during phased campus distribution) rather than mutating the global tenant setting. If `ttl_hours` is omitted, the tenant default (`48` hours) applies.
3. Suspended students (`Suspended` and `Pending` in legacy) are automatically excluded from credential issuance.
4. Print/distribute the one-time credential slips per class. Never store plaintext passwords on disk.

---

## 6. Rollback Window & Cutoff

Before go-live (while **no** student in the run has logged in, received temporary credentials, changed their password, or accrued downstream enrollment/academic records), an operator can revert the entire tagged run:

```bash
php artisan etl:students:rollback --tenant=<slug> --run-id=<etl_run_id>
```

- **Cutoff:** Once **any** student in the run has `credentials_issued_at` set, `last_login_at` set, `must_change_password = false`, or downstream records, rollback refuses (`exit 1`, zero deletes). This guard is enforced both in `LegacyStudentRollbackService` and inside `CreatesStudentUserContract::deleteUnactivatedStudentUser()`.
- After the cutoff, any remediation must go through normal administrative/database backup recovery, never `etl:students:rollback`.
