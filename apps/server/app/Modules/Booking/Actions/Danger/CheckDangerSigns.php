<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Danger;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DangerGate;
use App\Modules\Support\Actions\DangerSignsNow;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Judges an answer to the danger questions (plan-WP-12 decisions 7, 8 and 11). One known sign is an emergency, whatever stands
 * beside it. "None of these" is clear only on the list that is published now.
 *
 * An older list that was really published still knows its signs: a sign ticked on a page of yesterday is an emergency at once,
 * and only "none of these" on it asks again (danger_list_changed). A draft, an unknown list and a list of another kind ask again.
 *
 * It writes in the order of the module README: the person, the login, then the row. The time of the row is read after the lock,
 * so a check that waited for another one is the later one of the two.
 */
final class CheckDangerSigns
{
    /** The same answer sent again within so many seconds is one answer: a double press, or a line that died before the reply. */
    private const int SAME_ANSWER_SECONDS = 60;

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly DangerSignsNow $signs,
        private readonly DangerGate $gate,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * For a person, by a login that acts for them: judged and stored.
     *
     * A tick that cannot be stored is an emergency all the same. "None of these" that cannot be stored is no answer.
     *
     * @param  list<string>  $ticked
     *
     * @throws BookingProblem danger_list_changed (409)
     */
    public function handle(User $user, string $personId, string $version, array $ticked): DangerVerdict
    {
        try {
            // Asked before the locks too: a stranger never waits for, or holds up, a family that is not theirs.
            $this->access->side($user, $personId);

            return DB::transaction(fn (): DangerVerdict => $this->judgeAndStore($user, $personId, $version, $ticked), 3);
        } catch (BookingProblem|HttpExceptionInterface|AuthenticationException|ModelNotFoundException|DeadlockException $answer) {
            // DeadlockException: only inside a transaction of the caller, who has to begin again.
            throw $answer;
        } catch (Throwable $failure) {
            $problem = DangerCheckNotStored::because($failure);
            if ($ticked === []) {
                throw $problem;
            }
            report($problem);

            return $this->isSign($version, $ticked) ? new DangerVerdict(isEmergency: true) : throw new BookingProblem('danger_list_changed', field: 'dangerCheck');
        }
    }

    /**
     * For a guest: judged, never stored (decision 7).
     *
     * @param  list<string>  $ticked
     *
     * @throws BookingProblem danger_list_changed (409)
     */
    public function judge(string $version, array $ticked): DangerVerdict
    {
        return new DangerVerdict(isEmergency: $this->known($version, $ticked) !== []);
    }

    /** @param  list<string>  $ticked */
    private function judgeAndStore(User $user, string $personId, string $version, array $ticked): DangerVerdict
    {
        $this->guard->hold($personId);
        $this->access->side($user, $personId);
        $this->signedIn->assert($user->id);
        $known = $this->known($version, $ticked);

        $check = $this->sentAlready($user, $personId, $version, $known) ?? $this->store($user, $personId, $version, $known);

        return $known === []
            ? new DangerVerdict(false, $check->id, $this->gate->countsUntil($check))
            : new DangerVerdict(true, $check->id);
    }

    /**
     * The ticked signs that this list knows; empty is a clear answer.
     *
     * @param  list<string>  $ticked
     * @return list<string>
     */
    private function known(string $version, array $ticked): array
    {
        $list = $this->signs->answered($version, $ticked);
        if ($list === null || ($list['known'] === [] && ($ticked !== [] || ! $list['isCurrent']))) {
            throw new BookingProblem('danger_list_changed', field: 'dangerCheck');
        }

        return $list['known'];
    }

    /**
     * Asked when nothing could be stored. When the list cannot be read either, a tick counts as a danger sign.
     *
     * @param  list<string>  $ticked
     */
    private function isSign(string $version, array $ticked): bool
    {
        try {
            return ($this->signs->answered($version, $ticked)['known'] ?? []) !== [];
        } catch (Throwable) {
            return true;
        }
    }

    /** @param  list<string>  $known */
    private function sentAlready(User $user, string $personId, string $version, array $known): ?DangerSignCheck
    {
        $newest = DangerSignCheck::query()->where('person_id', $personId)->orderByDesc('created_at')->orderByDesc('id')->first();
        $isSame = $newest !== null && $newest->checked_by_user_id === $user->id && $newest->rule_set_id === $version && $newest->ticked_sign_ids === $known
            // A danger found in a talk may know no sign of the list: "none of these" after it is another answer.
            && ($newest->outcome === 'clear') === ($known === [])
            && $newest->created_at > $this->clock->now()->subSeconds(self::SAME_ANSWER_SECONDS);

        return $isSame ? $newest : null;
    }

    /** @param  list<string>  $known */
    private function store(User $user, string $personId, string $version, array $known): DangerSignCheck
    {
        $now = $this->clock->now();
        $check = DangerSignCheck::query()->create([
            'person_id' => $personId, 'checked_by_user_id' => $user->id, 'context' => 'booking', 'rule_set_id' => $version, 'ticked_sign_ids' => $known,
            'outcome' => $known === [] ? 'clear' : 'emergency_shown', 'emergency_shown_at' => $known === [] ? null : $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        // Who answered for whom, never what: the trail is read by staff.
        $this->audit->audit('danger_check.answered', $check);

        return $check;
    }
}
