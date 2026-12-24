<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Access;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Support\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one writer of a new `access_grants` row (plan-WP-08 decision 17). It first revokes any row of the same key
 * (person, grantee, source, scope, item) whose valid_until has passed, so a re-share after an expiry never trips the
 * live-scope UNIQUE; a live row of the same key is returned unchanged (a grant is never an UPDATE of a scope). Who may
 * grant is the caller's question (SetSharing, AcceptInvitation, UpdateCaregiverLink, the WP-18 doctor share): this
 * writer only writes, in the caller's transaction when there is one.
 */
final class GrantAccess
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(
        User $actor,
        string $personId,
        string $source,
        string $granteeType,
        string $granteeId,
        Scope $scope,
        ?string $caregiverLinkId = null,
        ?CarbonImmutable $validUntil = null,
        ?string $itemType = null,
        ?string $itemId = null,
    ): AccessGrant {
        if ($scope === Scope::Manage || $scope === Scope::RemovedRecord) {
            throw new InvalidArgumentException("{$scope->value} is never a grant row");
        }

        return DB::transaction(function () use ($actor, $personId, $source, $granteeType, $granteeId, $scope, $caregiverLinkId, $validUntil, $itemType, $itemId): AccessGrant {
            $now = $this->clock->now();
            $sameKey = AccessGrant::query()
                ->where('person_id', $personId)->where('grantee_type', $granteeType)->where('grantee_id', $granteeId)
                ->where('source', $source)->where('scope', $scope->value)
                ->when($itemId === null, fn ($query) => $query->whereNull('item_id'), fn ($query) => $query->where('item_id', $itemId))
                ->whereNull('revoked_at')->lockForUpdate()->get();

            foreach ($sameKey as $row) {
                // parse() takes the cast's CarbonImmutable and the string the static analysis reads from the schema alike.
                if ($row->valid_until !== null && CarbonImmutable::parse($row->valid_until)->lessThanOrEqualTo($now)) {
                    $row->forceFill(['revoked_at' => $now, 'updated_at' => $now])->save();
                    $this->audit->audit('access_grant.revoked', $row, after: ['revoked_at' => $now->toIso8601ZuluString('microsecond')], reason: 'expired');

                    continue;
                }

                return $row;
            }

            $grant = AccessGrant::query()->create([
                'person_id' => $personId,
                'grantee_type' => $granteeType,
                'grantee_id' => $granteeId,
                'source' => $source,
                'caregiver_link_id' => $caregiverLinkId,
                'scope' => $scope->value,
                'item_type' => $itemType,
                'item_id' => $itemId,
                'valid_from' => $now,
                'valid_until' => $validUntil,
                'granted_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->audit('access_grant.granted', $grant, after: [
                'person_id' => $personId, 'grantee_type' => $granteeType, 'grantee_id' => $granteeId, 'source' => $source,
                'caregiver_link_id' => $caregiverLinkId, 'scope' => $scope->value, 'item_id' => $itemId,
                'valid_until' => $validUntil?->toIso8601ZuluString('microsecond'),
            ]);

            return $grant;
        });
    }
}
