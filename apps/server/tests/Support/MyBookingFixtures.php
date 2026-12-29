<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use Illuminate\Support\Facades\DB;

/** Bookings that are paid, for the tests of WP-12a group B: list, page, move, cancel and "the doctor cannot come". */
final class MyBookingFixtures
{
    /** A paid booking, made by the two Actions themselves. */
    public static function paid(User $user, string $personId, string $slotId): Booking
    {
        $booking = BookingFixtures::held($user, $personId, $slotId);
        app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $user);
        app()->forgetScopedInstances();

        return $booking->refresh();
    }

    /** The paid basket behind a booking that was confirmed without a payment, so a cancel has money to give back. */
    public static function basket(Booking $booking): Checkout
    {
        $basket = Checkout::factory()->paid()->create(['person_id' => $booking->person_id, 'payer_user_id' => $booking->booked_by_user_id, 'purpose_id' => $booking->id,
            'subtotal_taka' => $booking->fee_taka, 'total_taka' => $booking->fee_taka]);
        CheckoutLine::factory()->create(['checkout_id' => $basket->id, 'amount_taka' => $booking->fee_taka, 'payee_id' => $booking->doctor_id]);

        return $basket;
    }

    public static function version(string $bookingId): string
    {
        return (string) ETag::of('bookings', $bookingId);
    }

    /** The patient's side cancels, in a request of its own. */
    public static function cancel(User $user, string $bookingId, ?int $shareShown, ?string $refundTo = null, ?string $version = null): Booking
    {
        app()->forgetScopedInstances();

        return app(CancelBooking::class)->handle($bookingId, CancelBy::side($user, $shareShown, $refundTo, $version ?? self::version($bookingId)));
    }

    /** @return array{0: int|null, 1: string|null, 2: string|null} [share, reason, where to] of what is owed back */
    public static function debt(string $bookingId): array
    {
        $row = DB::table('bookings')->where('id', $bookingId)->first(['refund_bp', 'refund_reason', 'refund_to', 'refund_decided_at']);
        expect($row->refund_decided_at === null)->toBe($row->refund_bp === null);

        return [$row->refund_bp, $row->refund_reason, $row->refund_to];
    }

    /**
     * Everything a write of this group may change, for "nothing was changed": the bookings, slots and consults, and how many
     * rows of history, moves, notices and audit there are.
     *
     * @return list<mixed>
     */
    public static function picture(): array
    {
        return [
            DB::table('bookings')->orderBy('id')->get()->toArray(),
            DB::table('slots')->orderBy('id')->get(['id', 'status', 'booking_id', 'hold_expires_at', 'release_to'])->toArray(),
            DB::table('consults')->orderBy('id')->get(['id', 'status'])->toArray(),
            DB::table('booking_status_history')->count(), DB::table('booking_moves')->count(),
            DB::table('notifications')->count(), DB::table('audit_logs')->count(),
        ];
    }

    /** The person hides the consult of this booking from one viewer. */
    public static function hide(Booking $booking, User $from): void
    {
        PrivacyRule::factory()->create([
            'person_id' => $booking->person_id, 'item_type' => 'consult', 'item_id' => DB::table('consults')->where('booking_id', $booking->id)->value('id'),
            'hidden_from_user_id' => $from->id,
        ]);
        app()->forgetScopedInstances();
    }

    /** An adult of the family who was only shown the bookings: reads and never writes. */
    public static function reader(Person $person): User
    {
        [$reader, $theirs] = PeopleFixtures::patient('Salma Khatun');
        PeopleFixtures::adult(PeopleFixtures::group($person), $theirs, manages: false);
        PeopleFixtures::share($person, $reader, ['bookings']);
        app()->forgetScopedInstances();

        return $reader;
    }

    /** The headers of the app of a doctor. @return array<string, string> */
    public static function doctorApp(User $login): array
    {
        if (DB::table('user_roles')->where('user_id', $login->id)->doesntExist()) {
            UserRole::factory()->code('DOC')->create(['user_id' => $login->id]);
        }

        return ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($login, ['app:doctor']), 'Accept-Language' => 'en'];
    }
}
