<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use Illuminate\Support\Facades\DB;

/**
 * Ends one `access_grants` row (plan-WP-08 decision 17): sets revoked_at once, by a conditional UPDATE, so two revokes
 * in a race write one audit row. Returns false when the row was already revoked. Who may revoke is the caller's question.
 * The audit row takes its actor from the request, so a listener that knows none passes null.
 */
final class RevokeAccess
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(?User $actor, AccessGrant $grant, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($grant, $reason): bool {
            $now = $this->clock->now();
            $changed = AccessGrant::query()->whereKey($grant->id)->whereNull('revoked_at')
                // As text: the query builder drops the microseconds of a time, and the end would lie before the start of a short grant.
                ->update(['revoked_at' => $now->format('Y-m-d H:i:s.uP'), 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
            if ($changed === 0) {
                return false;
            }
            $this->audit->audit('access_grant.revoked', $grant, after: ['revoked_at' => $now->toIso8601ZuluString('microsecond')], reason: $reason);

            return true;
        });
    }
}
