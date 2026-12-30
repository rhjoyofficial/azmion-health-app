<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Time\Clock;
use App\Modules\Calls\Models\CallInvite;
use Illuminate\Support\Collection;

/** The invitations into one consult as they stand (plan-WP-16 decision 6): waiting, taken, or of no use any more. */
final class Invitations
{
    /** With the fifth wrong try an invitation is dead (call_invites_wrong_tries_check). */
    public const int TRIES = 5;

    public function __construct(private readonly Clock $clock) {}

    /** @return Collection<int, CallInvite> all that were not taken back, the oldest first */
    public function of(string $consultId): Collection
    {
        return CallInvite::query()->where('consult_id', $consultId)->whereNull('revoked_at')->orderBy('created_at')->orderBy('id')->get()->toBase();
    }

    /** @return 'waiting'|'accepted'|'expired' */
    public function state(CallInvite $invite): string
    {
        return match (true) {
            $invite->accepted_at !== null => 'accepted',
            $this->takesACode($invite) => 'waiting',
            default => 'expired',
        };
    }

    /** May a code still open it? */
    public function takesACode(CallInvite $invite): bool
    {
        return $invite->accepted_at === null && $invite->revoked_at === null && $invite->wrong_tries < self::TRIES && $invite->expires_at->greaterThan($this->clock->now());
    }
}
