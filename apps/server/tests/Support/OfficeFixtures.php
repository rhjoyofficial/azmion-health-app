<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Staff and doctors who look at bookings, for the tests of WP-12a group D. A class, not Pest helper functions, so every test
 * file can use it (CLAUDE.md trap). A request is a real one: the session of its surface, every middleware, the real Gate.
 */
final class OfficeFixtures
{
    public const string LIST = '/admin/bookings';

    public const string SEARCH = 'X-Dorodi-Search';

    /**
     * A booking that is paid, made by the Actions. The start is Dhaka wall clock. With $clock a second goes by before it is paid: two steps
     * at one frozen moment stand in the order of their ids, and the first of these ids holds the real time.
     */
    public static function confirmed(User $booker, string $personId, string $doctorId, string $start, ?TestClock $clock = null): Booking
    {
        // A request binds itself to one person; each booking here is a request of its own.
        app()->forgetScopedInstances();
        // Who books for a child holds the role of the family first.
        PeopleFixtures::sync(Person::query()->where('user_id', $booker->id)->firstOrFail());
        $booking = BookingFixtures::held($booker, $personId, BookingFixtures::slot($doctorId, $start));
        $clock?->advance('1 second');
        app(ConfirmBooking::class)->handle($booking->id, PaidBy::free(), $booker);

        return $booking->refresh();
    }

    /** The yes to the consult, past the page that asks for it: without one the doctor reads nothing (ConsentHolds). */
    public static function agreed(Booking $booking): void
    {
        $yes = ConsentRecord::factory()->create(['person_id' => $booking->person_id, 'given_by_user_id' => $booking->booked_by_user_id, 'context' => 'consult']);
        DB::table('consults')->where('booking_id', $booking->id)->update(['consent_record_id' => $yes->id]);
    }

    /** The same past the Actions: any state at any time, for what the clock or another package would bring. @param  array<string, mixed>  $values */
    public static function row(string $personId, string $bookerId, string $doctorId, string $status, string $start, array $values = []): Booking
    {
        $slotId = BookingFixtures::slot($doctorId, $start);
        $holds = in_array($status, ['confirmed', 'assigned', 'in_call', 'completed'], true);
        $booking = Booking::factory()->create([
            'person_id' => $personId, 'booked_by_user_id' => $bookerId, 'acting_for' => false, 'doctor_id' => $doctorId, 'slot_id' => $slotId,
            'speciality_id' => CalendarFixtures::primary($doctorId), 'scheduled_start' => CalendarFixtures::at($start), 'status' => 'pending_payment', 'fee_taka' => 500, ...$values,
        ]);
        if ($holds) {
            DB::table('slots')->where('id', $slotId)->update(['status' => 'booked', 'booking_id' => $booking->id]);
        }
        DB::table('bookings')->where('id', $booking->id)->update(['status' => $status]);

        return $booking->refresh();
    }

    /** Leave of the staff over this time, and the mark the reconcile of WP-11 leaves on it. */
    public static function leave(Booking $booking): string
    {
        $id = CalendarFixtures::exception((string) $booking->doctor_id, 'leave', $booking->scheduled_start->subHour()->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'), $booking->scheduled_start->addHours(2)->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
        DB::table('slots')->where('id', $booking->slot_id)->update(['release_to' => 'blocked']);

        return $id;
    }

    public static function office(array $roles = ['OPS'], ?string $name = 'Nadia Office'): User
    {
        return AccessFixtures::staff($roles, $name, $roles === ['PU'] ? 'partner' : 'staff');
    }

    public static function signIn(User $user, Surface $surface = Surface::Admin): void
    {
        app('auth')->forgetGuards();
        test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, $surface));
    }

    /** @param  array<string, string>  $headers */
    public static function visit(string $url, array $headers = []): TestResponse
    {
        app()->forgetScopedInstances();

        return test()->flushHeaders()->get($url, $headers);
    }

    /** What the page was given, and nothing the whole site shares. @param  array<string, string>  $headers @return array<string, mixed> */
    public static function props(string $url, array $headers = [], string $only = 'bookings'): array
    {
        $page = json_decode((string) json_encode(self::visit($url, $headers)->assertOk()->viewData('page')), true);
        $names = array_map(fn (string $name): string => rtrim($name, '?'), array_keys(BookingPagesContract::fields(BookingPagesContract::components()[$page['component']])));

        return array_intersect_key($page['props'], array_flip($names));
    }

    /** The rows of the office list. @return list<array<string, mixed>> */
    public static function rows(string $query = '', ?string $search = null): array
    {
        return self::props(self::LIST.$query, $search === null ? [] : [self::SEARCH => rawurlencode($search)])['bookings']['data'];
    }

    /** @return list<string> the numbers of the bookings, in the order of the list */
    public static function numbers(string $query = '', ?string $search = null): array
    {
        return array_column(self::rows($query, $search), 'number');
    }

    /** @param  array<string, mixed>  $data */
    public static function post(string $url, array $data = [], string $from = self::LIST): TestResponse
    {
        app()->forgetScopedInstances();

        return test()->flushHeaders()->post($url, $data, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url($from)]);
    }

    /** What the access log holds of the staff and the doctors, oldest first. @return list<array{0: string, 1: string, 2: string, 3: string}> [person, basis, role, subject] */
    public static function reads(?User $by = null): array
    {
        return array_map(fn (object $row): array => [$row->person_id, $row->basis, $row->role, $row->subject_id], DB::table('access_logs')
            ->whereIn('basis', ['staff_permission', 'consult'])->when($by !== null, fn ($query) => $query->where('user_id', $by?->id))
            ->orderBy('occurred_at')->orderBy('id')->get()->all());
    }

    /**
     * Group B builds the cancel. The stand-in takes the same two values, writes down what it was told, and answers as told.
     *
     * @return object{asked: list<array{0: string, 1: CancelBy}>}
     */
    public static function standInCancel(?\Throwable $refusal = null): object
    {
        $stand = new class($refusal)
        {
            /** @var list<array{0: string, 1: CancelBy}> */
            public array $asked = [];

            public function __construct(private readonly ?\Throwable $refusal) {}

            public function handle(string $bookingId, CancelBy $by): Booking
            {
                $this->asked[] = [$bookingId, $by];

                return $this->refusal === null ? Booking::query()->findOrFail($bookingId) : throw $this->refusal;
            }
        };
        app()->instance(CancelBooking::class, $stand);

        return $stand;
    }

    /** Group C builds the reading of the form. @param  array<string, mixed>|null  $voice */
    public static function standInIntake(bool $filled = true, ?array $voice = null): void
    {
        app()->instance(ReadIntake::class, new class($filled, $voice)
        {
            /** @param  array<string, mixed>|null  $voice */
            public function __construct(private readonly bool $filled, private readonly ?array $voice) {}

            /** @return array<string, mixed> */
            public function handle(Booking $booking): array
            {
                return [
                    'questions' => [['id' => 'wrong', 'type' => 'long_text', 'labelBn' => 'কী সমস্যা?', 'labelEn' => 'What is wrong?', 'required' => true, 'options' => []]],
                    'answers' => $this->filled ? [['question' => 'wrong', 'answer' => 'Jhor and kashi since Monday']] : [],
                    'version' => $this->filled ? 'W/"1"' : null,
                    'voice' => $this->voice,
                ];
            }
        });
    }
}
