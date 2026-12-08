<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Core\Audit\Contracts\WrapsInAuditTransaction;
use App\Core\Tenancy\Jobs\TenantJob;
use App\Modules\Organisation\Models\Stream;

final class AuditTestStreamJob extends TenantJob implements WrapsInAuditTransaction
{
    public function __construct(public readonly string $streamId) {}

    public function handle(): void
    {
        $stream = new Stream([
            'name' => 'Job Stream',
            'code' => 'JOB',
            'scope_label' => 'stream_job',
        ]);
        $stream->id = $this->streamId;
        $stream->save();
    }
}
