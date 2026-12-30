<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Support\Models\Review;
use Illuminate\Support\Facades\DB;

/** What the tests of reviews share (plan-WP-15, 15c): a consult that was held to its end, its doctor, and reviews in every state. */
final class RatingFixtures
{
    /** @return array{0: Consult, 1: User} the consult of $patient, closed $minutes ago, and the login of its doctor */
    public static function consult(User $patient, int $minutes = 15, ?string $personId = null, ?string $doctorId = null): array
    {
        $personId ??= Person::query()->where('user_id', $patient->id)->value('id');
        [$booking, $doctor] = ComplaintFixtures::visit($patient);
        DB::table('bookings')->where('id', $booking->id)->update(['person_id' => $personId, 'rules' => json_encode(RuleSnapshot::now(app(SettingsService::class), $booking->speciality_id)->toArray())]);
        $now = now()->toImmutable();
        $consult = Consult::factory()->closed()->create(['booking_id' => $booking->id, 'started_at' => $now->subMinutes($minutes + 20), 'ended_at' => $now->subMinutes($minutes + 5), 'closed_at' => $now->subMinutes($minutes)]);

        return [$consult, $doctor];
    }

    /** Two logins of one human: whichever of the two has a number, the other gets it too. */
    public static function sameNumber(string $one, string $other): void
    {
        [$from, $to] = DB::table('users')->where('id', $one)->whereNotNull('phone_hash')->exists() ? [$one, $other] : [$other, $one];
        DB::statement('UPDATE users SET phone_hash = f.phone_hash, phone_enc = f.phone_enc FROM users f WHERE f.id = ? AND users.id = ?', [$from, $to]);
        expect(DB::table('users')->whereIn('id', [$one, $other])->whereNotNull('phone_hash')->count())->toBe(2);
    }

    /** One that waits. */
    public static function waiting(int $stars = 5, ?string $words = 'Clear advice and on time.'): Review
    {
        return Review::factory()->create(['rating' => $stars, 'comment_enc' => $words])->refresh();
    }

    /**
     * Reviews of one doctor, each of another patient, published by $office.
     *
     * @param  list<int>  $stars
     * @return list<Review>
     */
    public static function published(User $office, string $doctorId, array $stars, ?string $words = null): array
    {
        return array_map(function (int $rating) use ($office, $doctorId, $words): Review {
            $consult = Consult::factory()->closed()->create(['booking_id' => Booking::factory()->create(['slot_id' => self::slot($doctorId)])->id]);

            return Review::factory()->approvedBy($office)->create(['consult_id' => $consult->id, 'rating' => $rating, 'comment_enc' => $words])->refresh();
        }, $stars);
    }

    /** A quarter hour of this doctor that no other call of a test has: live slots of one doctor may not overlap. */
    private static function slot(string $doctorId): string
    {
        static $made = 0;

        return Slot::factory()->at(now()->startOfHour()->addDays(20)->addMinutes(15 * $made++))->create(['doctor_id' => $doctorId])->id;
    }

    /** What $moderator would write when they publish it. @return array<string, mixed> */
    public static function approval(User $moderator, ?string $words = null): array
    {
        return ['status' => 'approved', 'moderated_by' => $moderator->id, 'moderated_at' => DB::raw('now()'), 'comment' => $words, ...($words === null ? ['words_left_out' => 'health_detail'] : [])];
    }

    /** @param  array<string, mixed>  $values */
    public static function set(Review $review, array $values): int
    {
        return DB::table('reviews')->where('id', $review->id)->update($values);
    }
}
