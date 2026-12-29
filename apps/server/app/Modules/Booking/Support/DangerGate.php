<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Support\Actions\DangerSignsNow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * No booking without a clear danger check (BR-10, plan-WP-12 decisions 8 and 10). A check counts for this person, this login
 * and `booking.danger_check_minutes`, and only while no check of this PERSON, by whichever login, ended in an emergency after it.
 * The answer is the ordinary danger_check_due: nothing says that a sign was ticked, or by whom. A new clear check opens the way.
 *
 * When no list is published at this moment nobody can be asked: then the booking goes on without a check, and only the server
 * may say so. The caller writes the answer into the audit row of the booking. Not for a person who had a sign in the last
 * `booking.danger_check_minutes`, whichever login ticked it: a list that is withdrawn after the tick is no way back.
 */
final class DangerGate
{
    /** What pass() reads, for SettingsService::readAhead(). */
    public const array SETTINGS = ['booking.danger_check_minutes'];

    public const string CLEAR = 'clear';

    /** A sign was ticked, and the person goes to the front of the instant line. */
    public const string SIGN = 'sign_ticked';

    public const string NO_LIST = 'list_not_available';

    public function __construct(
        private readonly DangerSignsNow $signs,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * @return self::CLEAR|self::NO_LIST
     *
     * @throws BookingProblem danger_check_due (422)
     */
    public function pass(string $personId, string $userId, ?string $checkId): string
    {
        if ($checkId !== null && Str::isUuid($checkId) && $this->counting($personId, $userId)->whereKey($checkId)->exists()) {
            return self::CLEAR;
        }
        if ($this->signs->version() === null && ! $this->hadSign($personId)) {
            return self::NO_LIST;
        }

        throw new BookingProblem('danger_check_due', 422, 'dangerCheck');
    }

    /**
     * A sign was ticked and the person still wants a doctor of ours (decision 40): only a stored check of this login for this person, with
     * a sign, of the last minutes. It has to be the newest answer of this login: a clear one after it has made the matter an ordinary one.
     *
     * @return self::SIGN
     *
     * @throws BookingProblem danger_check_due (422)
     */
    public function passUrgent(string $personId, string $userId, ?string $checkId): string
    {
        return $checkId !== null && Str::isUuid($checkId) && $this->urgentCheck($personId, $userId)?->id === strtolower($checkId)
            ? self::SIGN : throw new BookingProblem('danger_check_due', 422, 'dangerCheck');
    }

    /** The check with a sign that puts this person first; null when there is none, this login did not tick it, or it has done so already. */
    public function urgentCheck(string $personId, string $userId): ?DangerSignCheck
    {
        $newest = DangerSignCheck::query()->where('person_id', $personId)->where('checked_by_user_id', $userId)->where('created_at', '>', $this->since())
            ->orderByDesc('created_at')->orderByDesc('id')->first();

        return $newest === null || $newest->outcome === 'clear' || self::hasStoodFirst($newest->id) ? null : $newest;
    }

    /** A tick puts a person first once (decision 40). Whoever still has the sign after that ticks it again. */
    public static function hasStoodFirst(string $checkId): bool
    {
        return DB::table('bookings')->join('queue_entries', 'queue_entries.booking_id', '=', 'bookings.id')->where('bookings.danger_check_id', $checkId)->exists();
    }

    /** Does this login have to answer before it books for the person? What a page asks before it offers the way on. */
    public function isDue(string $personId, string $userId): bool
    {
        return $this->clearCheck($personId, $userId) === null && ($this->signs->version() !== null || $this->hadSign($personId));
    }

    /** The newest clear check of this login that counts now, for `clearUntil` and `dangerCheckId` of the pages. */
    public function clearCheck(string $personId, string $userId): ?DangerSignCheck
    {
        return $this->counting($personId, $userId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** Until when a check counts, when nothing happens before. */
    public function countsUntil(DangerSignCheck $check): CarbonImmutable
    {
        return CarbonImmutable::parse($check->created_at)->addMinutes($this->settings->int('booking.danger_check_minutes'));
    }

    private function hadSign(string $personId): bool
    {
        return DangerSignCheck::query()->where('person_id', $personId)->where('outcome', '<>', 'clear')->where('created_at', '>', $this->since())->exists();
    }

    private function since(): CarbonImmutable
    {
        return $this->clock->now()->subMinutes($this->settings->int('booking.danger_check_minutes'));
    }

    /** @return Builder<DangerSignCheck> */
    private function counting(string $personId, string $userId): Builder
    {
        return DangerSignCheck::query()->where('person_id', $personId)->where('checked_by_user_id', $userId)->where('outcome', 'clear')
            ->where('created_at', '>', $this->since())
            // In the same instant the sign wins.
            ->whereNotExists(fn (QueryBuilder $later) => $later->selectRaw('1')->from('danger_sign_checks as later')
                ->whereColumn('later.person_id', 'danger_sign_checks.person_id')->whereColumn('later.created_at', '>=', 'danger_sign_checks.created_at')
                ->where('later.outcome', '<>', 'clear'));
    }
}
