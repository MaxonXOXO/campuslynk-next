<?php

declare(strict_types=1);

namespace App\Core\Audit\Contracts;

/**
 * Opt-in marker interface for queued jobs that should execute inside
 * a single job-wide tenant database transaction via AuditJobMiddleware.
 *
 * Bulk/chunked jobs (e.g. CommitStaffImportJob) must NOT implement this
 * interface and instead manage per-row or per-chunk transactions directly.
 */
interface WrapsInAuditTransaction {}
