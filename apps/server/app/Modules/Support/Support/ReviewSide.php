<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Support\Models\Review;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who gives a review of which consult (plan-WP-15 decision 35): the person's own login or a manager of the family. Not a caregiver, not
 * somebody it was only shared with, not whom the consult is hidden from: for them the page does not exist. Never the doctor, also not
 * with another login on the same number; the database asks that again (015030).
 */
final class ReviewSide
{
    /** So long after its end a consult can be reviewed. */
    public const int DAYS = 30;

    private const array MAY_GIVE = [PersonBasis::Own, PersonBasis::FamilyManager];

    public function __construct(private readonly PersonAccess $people, private readonly BookingAccess $bookings, private readonly Clock $clock) {}

    /** The consult as plain values. Whoever wrote a review still finds it when they may not act for the person any more: they can take it back. */
    public function consult(User $user, string $consultId): stdClass
    {
        $consult = DB::table('consults')->where('id', $consultId)->first(['id', 'booking_id', 'person_id', 'doctor_id', 'status', 'close_kind', 'started_at', 'ended_at', 'closed_at']);
        if ($consult === null || ! ($this->mayGive($user, $consult->person_id, $consult->id)
            || Review::query()->where('consult_id', $consult->id)->where('author_user_id', $user->id)->where('author_side', 'patient')->exists())) {
            throw new NotFoundHttpException;
        }

        return $consult;
    }

    public function mayGive(User $user, string $personId, string $consultId): bool
    {
        return in_array($this->people->basis($user, $personId, Scope::Bookings), self::MAY_GIVE, true) && ! $this->bookings->isConsultHiddenFrom($user, $personId, $consultId);
    }

    /**
     * Why it cannot be reviewed now; null: it can.
     *
     * @return 'review_too_soon'|'review_not_held'|'review_too_late'|'review_own'|null
     */
    public function hindrance(User $user, stdClass $consult): ?string
    {
        return match (true) {
            $consult->status !== 'closed' => 'review_too_soon',
            $consult->started_at === null || $consult->ended_at === null || $consult->close_kind === 'unable_to_complete' => 'review_not_held',
            $this->clock->now()->gte(self::until($consult->closed_at)) => 'review_too_late',
            (bool) DB::scalar('SELECT review_party(?::uuid, NULL, ?::uuid)', [$user->id, $consult->doctor_id]) => 'review_own',
            default => null,
        };
    }

    public static function until(string $closedAt): CarbonImmutable
    {
        return CarbonImmutable::parse($closedAt)->addDays(self::DAYS);
    }
}
