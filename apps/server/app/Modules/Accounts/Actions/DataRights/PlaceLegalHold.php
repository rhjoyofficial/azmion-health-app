<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * An admin places a legal hold on a person or on one consult (plan-WP-08 decision 34, spec/03 9.1): until it is released
 * the erasures, the own-account merge and the two tidy-up jobs that ask LegalHolds leave that person's data alone. It does
 * not stop an allergy or a condition being taken off the profile by hand. Fresh step-up, a written reason of 20 characters
 * or more, an audit row with it.
 *
 * It takes the person row lock an erasure takes first, so a hold placed while a deletion runs waits for it and then
 * finds the person erased, and refuses: there is nothing left to hold, and saying "held" would be untrue.
 */
final class PlaceLegalHold
{
    public const int REASON_MIN = 20;

    public function __construct(
        private readonly DataRequests $requests,
        private readonly StepUpGate $stepUp,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'person'|'consult'  $on
     *
     * @throws AccountsProblem hold_subject_unknown or hold_subject_erased (422 on person_id or consult_id), hold_reason_short
     */
    public function handle(User $admin, string $on, string $subjectId, string $reason): LegalHold
    {
        Gate::forUser($admin)->authorize('create', LegalHold::class);
        if (! $this->stepUp->isFresh()) {
            throw AuthProblem::stepUpRequired();
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < self::REASON_MIN) {
            throw new AccountsProblem('hold_reason_short', 422, 'reason', ['min' => self::REASON_MIN]);
        }

        return DB::transaction(function () use ($admin, $on, $subjectId, $reason): LegalHold {
            $field = "{$on}_id";
            $personId = Str::isUuid($subjectId)
                ? ($on === 'person' ? Person::query()->whereKey($subjectId)->value('id') : DB::table('consults')->where('id', $subjectId)->value('person_id'))
                : null;
            if (! is_string($personId)) {
                throw new AccountsProblem('hold_subject_unknown', 422, $field);
            }
            if ($this->requests->lockPerson($personId)->erased_at !== null) {
                throw new AccountsProblem('hold_subject_erased', 422, $field);
            }

            $now = $this->clock->now();
            $hold = LegalHold::query()->create([
                $field => strtolower($subjectId), 'reason' => $reason, 'placed_by' => $admin->id, 'placed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->audit('legal_hold.placed', $hold, after: [$field => strtolower($subjectId)], reason: $reason);

            return $hold;
        }, 2);
    }
}
