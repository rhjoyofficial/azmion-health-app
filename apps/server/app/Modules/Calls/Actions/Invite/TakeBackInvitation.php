<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Invite;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\MayInvite;
use Illuminate\Support\Facades\DB;

/** Takes an invitation back (plan-WP-16 decision 6): the code is dead, and whoever is in with it is out at the next look (MayEnter). */
final class TakeBackInvitation
{
    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $consultId, string $inviteId): void
    {
        DB::transaction(function () use ($actor, $consultId, $inviteId): void {
            $consult = $this->rows->lock($consultId);
            MayInvite::assert($this->mayEnter->assert($actor, $consult));
            $invite = CallInvite::query()->where('consult_id', $consult->id)->whereNull('revoked_at')->lockForUpdate()->findOrFail($inviteId);
            $now = $this->clock->now();
            $invite->forceFill(['revoked_at' => $now, 'updated_at' => $now])->save();
            $this->audit->audit('call.invite_revoked', $invite, after: ['consult_id' => $consult->id]);
        }, 3);
    }
}
