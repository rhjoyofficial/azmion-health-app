<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Danger;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Support\Actions\DangerSignsNow;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A danger somebody wrote of in the talk with the helper (plan-WP-21 decision 3), kept as a danger check of the person: a booking asks its
 * questions again after it, and the person goes first in the line of "a doctor now". The caller has asked whether this login may act for
 * the person, and holds the talk: the talk comes before the person in the lock order.
 */
final readonly class KeepChatDanger
{
    public function __construct(private PersonGuard $guard, private DangerSignsNow $signs, private AuditLogger $audit, private Clock $clock) {}

    /** @param  list<string>  $signIds  the signs of the published list; none when the AI saw a danger that no word of the list names */
    public function handle(User $user, string $personId, array $signIds): string
    {
        return DB::transaction(function () use ($user, $personId, $signIds): string {
            $this->guard->hold($personId);
            $now = $this->clock->now();
            $check = DangerSignCheck::query()->create([
                'person_id' => $personId, 'checked_by_user_id' => $user->id, 'context' => 'ai_chat',
                'rule_set_id' => $this->signs->version() ?? throw new LogicException('no list of danger signs is published'),
                'ticked_sign_ids' => $signIds, 'outcome' => 'emergency_shown', 'emergency_shown_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            // Who wrote for whom, never what.
            $this->audit->audit('danger_check.answered', $check);

            return $check->id;
        });
    }
}
