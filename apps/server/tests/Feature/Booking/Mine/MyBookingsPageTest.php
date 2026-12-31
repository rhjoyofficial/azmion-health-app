<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * "My consults" (plan-WP-12, FR-BKG-02): the list and the page of one booking on the website. Who sees what (decisions 2 and 6), what a
 * move and a cancel offer before the button (decisions 28 to 30), and "your doctor cannot come" (decision 31). The clock stands at
 * Friday 15 January 2027, noon in Dhaka.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->base = "/app/people/{$this->person->id}/bookings";
});

/** A paid booking of the test's patient at this Dhaka time. */
function wp12a_b_paid(string $start, ?string $doctorId = null): Booking
{
    return MyBookingFixtures::paid(test()->user, test()->person->id, BookingFixtures::slot($doctorId ?? test()->doctor, $start));
}

/** @return array<string, mixed> the props of the list for this viewer */
function wp12a_b_list(User $viewer, string $query = ''): array
{
    PeopleFixtures::web($viewer);
    [$component, $props] = PeopleFixtures::page(test()->base.$query);
    expect($component)->toBe('patient/booking/list');

    return $props;
}

/** @return array<string, mixed> the props of the page of one booking for this viewer */
function wp12a_b_page(User $viewer, Booking $booking, string $query = ''): array
{
    PeopleFixtures::web($viewer);
    [$component, $props] = PeopleFixtures::page(test()->base."/{$booking->id}{$query}");
    expect($component)->toBe('patient/booking/show');

    return $props;
}

/** @return list<string> the numbers of the bookings of a list */
function wp12a_b_numbers(array $props): array
{
    return array_map(fn (array $row): string => $row['booking']['number'], $props['bookings']['data']);
}

/** How often somebody else's reading was written down, with its basis. @return list<string> */
function wp12a_b_reads(User $viewer): array
{
    return DB::table('access_logs')->where('user_id', $viewer->id)->where('person_id', test()->person->id)
        ->whereIn('subject_type', ['bookings', 'persons'])->orderBy('occurred_at')->orderBy('id')
        ->get()->map(fn (object $row): string => "{$row->subject_type}:{$row->basis}")->all();
}

describe('the list', function (): void {
    it('shows the coming consults, soonest first, with exactly what the contract names', function (): void {
        $later = wp12a_b_paid('2027-01-19 09:00');
        $sooner = wp12a_b_paid('2027-01-17 09:00');
        $unpaid = BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $props = wp12a_b_list($this->user);

        expect(BookingPagesContract::mismatchesFor('patient/booking/list', $props))->toBe([])
            ->and($props['tab'])->toBe('upcoming')
            ->and($props['bookUrl'])->toBe("/app/people/{$this->person->id}/book")
            ->and(wp12a_b_numbers($props))->toBe([$sooner->number, $unpaid->number, $later->number])
            ->and($props['bookings']['data'][0]['url'])->toBe("{$this->base}/{$sooner->id}")
            ->and($props['bookings']['data'][0]['own'])->toBe(['payBy' => null, 'checkedUntil' => null, 'alertCallNotHeld' => false])
            ->and($props['bookings']['data'][1]['own'])->toBe(['payBy' => $unpaid->pay_by?->toIso8601ZuluString(), 'checkedUntil' => null, 'alertCallNotHeld' => false])
            ->and($props['bookings']['links']['next'])->toBeNull();
    });

    it('keeps a consult among the coming ones until its time is over, and one that runs until it ends', function (): void {
        $first = wp12a_b_paid('2027-01-15 13:00');
        $running = wp12a_b_paid('2027-01-15 14:00');
        DB::table('bookings')->where('id', $running->id)->update(['status' => 'in_call']);
        $tabs = fn (): array => [wp12a_b_numbers(wp12a_b_list($this->user)), wp12a_b_numbers(wp12a_b_list($this->user, '?tab=past'))];

        $this->clock->set('2027-01-15 07:29:59');
        expect($tabs())->toBe([[$first->number, $running->number], []]);
        $this->clock->set('2027-01-15 07:30:00');
        expect($tabs())->toBe([[$running->number], [$first->number]]);
        $this->clock->set('2027-01-15 10:00:00');
        expect($tabs())->toBe([[$running->number], [$first->number]]);
    });

    it('shows what is over, newest first, and an unknown tab as the coming ones', function (): void {
        $near = wp12a_b_paid('2027-01-17 09:00');
        $far = wp12a_b_paid('2027-01-19 09:00');
        MyBookingFixtures::cancel($this->user, $near->id, 10_000);
        MyBookingFixtures::cancel($this->user, $far->id, 10_000);
        $props = wp12a_b_list($this->user, '?tab=past');

        expect($props['tab'])->toBe('past')->and(wp12a_b_numbers($props))->toBe([$far->number, $near->number])
            ->and(wp12a_b_list($this->user, '?tab=everything')['tab'])->toBe('upcoming')
            ->and(wp12a_b_list($this->user, '?tab[]=past')['tab'])->toBe('upcoming');
    });

    it('goes on with a cursor after twenty rows, and no row is lost or shown twice', function (): void {
        $start = $this->clock->now()->addDay();
        $made = [];
        foreach (range(0, 22) as $i) {
            $slot = BookingFixtures::slot($this->doctor, $start->addMinutes(30 * $i)->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'));
            $made[] = Booking::factory()->create(['person_id' => $this->person->id, 'booked_by_user_id' => $this->user->id, 'doctor_id' => $this->doctor, 'status' => 'cancelled',
                'speciality_id' => CalendarFixtures::primary($this->doctor), 'slot_id' => $slot, 'scheduled_start' => $start->addMinutes(30 * $i)])->number;
        }
        $first = wp12a_b_list($this->user, '?tab=past');
        expect($first['bookings']['data'])->toHaveCount(20)->and($first['bookings']['meta']['has_more'])->toBeTrue()
            ->and($first['bookings']['links']['next'])->toContain('tab=past');
        $second = wp12a_b_list($this->user, '?'.parse_url((string) $first['bookings']['links']['next'], PHP_URL_QUERY));

        expect([...wp12a_b_numbers($first), ...wp12a_b_numbers($second)])->toBe(array_reverse($made));
    });

    it('asks the same number of questions for one row and for eight', function (): void {
        $ask = function (): int {
            PeopleFixtures::web($this->user);
            DB::flushQueryLog();
            DB::enableQueryLog();
            PeopleFixtures::visit($this->base)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        wp12a_b_paid('2027-01-17 09:00');
        $ask();
        $one = $ask();
        foreach (range(10, 16) as $hour) {
            wp12a_b_paid("2027-01-17 {$hour}:00", CalendarFixtures::doctor());
        }

        expect($ask())->toBe($one);
    });

    it('says on the row that the doctor cannot come, asked now', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        expect(wp12a_b_list($this->user)['bookings']['data'][0]['doctorCannotCome'])->toBeFalse();
        DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);

        expect(wp12a_b_list($this->user)['bookings']['data'][0]['doctorCannotCome'])->toBeTrue()
            ->and($booking->refresh()->doctor_out_since)->toBeNull();
    });

    it('shows somebody the bookings were shared with what was confirmed, and nothing of the side', function (): void {
        $paid = wp12a_b_paid('2027-01-17 09:00');
        BookingFixtures::held($this->user, $this->person->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        $reader = MyBookingFixtures::reader($this->person);
        $props = wp12a_b_list($reader);

        expect($props['bookUrl'])->toBeNull()->and(wp12a_b_numbers($props))->toBe([$paid->number])
            ->and($props['bookings']['data'][0])->not->toHaveKey('own')
            ->and(wp12a_b_reads($reader))->toBe(['bookings:share']);
    });

    it('writes down the reading of a caregiver and not of the person', function (): void {
        wp12a_b_paid('2027-01-17 09:00');
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        expect(wp12a_b_list($caregiver)['bookings']['data'][0])->toHaveKey('own');
        wp12a_b_list($this->user);

        expect(wp12a_b_reads($caregiver))->toBe(['bookings:acting_for'])->and(wp12a_b_reads($this->user))->toBe([]);
    });

    it('leaves out a consult the person hid from this viewer, and is a 404 for a stranger', function (): void {
        $hidden = wp12a_b_paid('2027-01-17 09:00');
        $seen = wp12a_b_paid('2027-01-18 09:00');
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        MyBookingFixtures::hide($hidden, $caregiver);
        expect(wp12a_b_numbers(wp12a_b_list($caregiver)))->toBe([$seen->number])
            ->and(wp12a_b_numbers(wp12a_b_list($this->user)))->toBe([$hidden->number, $seen->number]);

        [$stranger] = BookingFixtures::signedUp();
        PeopleFixtures::web($stranger);
        PeopleFixtures::visit($this->base)->assertNotFound();
        PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['vault_all']));
        PeopleFixtures::visit($this->base)->assertNotFound();
    });
});

it('names the person a helper acts for on both pages, and says why the form is closed to one with the older agreement', function (): void {
    $booking = wp12a_b_paid('2027-01-17 09:00');
    $closed = Words::get('booking_errors.form_not_agreed');
    $viewers = [
        'the person' => [$this->user, null, null],
        'a caregiver' => [BookingFixtures::caregiver($this->person, ['bookings']), $this->person->display_name, null],
        'a caregiver of before the form' => [BookingFixtures::caregiver($this->person, ['bookings'], 1), $this->person->display_name, $closed],
    ];
    foreach ($viewers as [$viewer, $name, $why]) {
        $page = wp12a_b_page($viewer, $booking);
        expect(wp12a_b_list($viewer)['barName'])->toBe($name)->and($page['barName'])->toBe($name)
            ->and($page['own']['formClosed'])->toBe($why)
            ->and(BookingPagesContract::mismatchesFor('patient/booking/show', $page))->toBe([]);
        if ($why !== null) {
            expect([$page['own']['intake'], $page['own']['voice']])->toBe([null, null])->and($page['own']['cancel'])->not->toBeNull();
        }
    }
    $reader = MyBookingFixtures::reader($this->person);
    expect(wp12a_b_page($reader, $booking))->not->toHaveKey('own')->toHaveKey('barName', null);
});

describe('the page of a booking', function (): void {
    it('shows the side everything the contract names, and the offers before their buttons', function (): void {
        MyBookingFixtures::basket($booking = wp12a_b_paid('2027-01-17 09:00'));
        $free = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
        BookingFixtures::slot($this->doctor, '2027-01-19 11:00', modes: '{audio}');
        BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-19 12:00');
        $props = wp12a_b_page($this->user, $booking);
        $own = $props['own'];

        expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props))->toBe([])
            ->and($props['booking']['number'])->toBe($booking->number)
            ->and($props['listUrl'])->toBe($this->base)
            ->and([$props['doctorCannotCome'], $props['earlier']])->toBe([false, []])
            ->and($own['version'])->toBe(MyBookingFixtures::version($booking->id))
            ->and($own['bookedBy'])->toBe(['who' => 'viewer', 'name' => null])
            ->and([$own['movedBy'], $own['cancelledBy'], $own['refund'], $own['bookAgainUrl']])->toBe([null, null, null, null])
            ->and($own['cancel'])->toBe(['url' => "{$this->base}/{$booking->id}/cancel", 'shareBp' => 10_000, 'shareTaka' => 500, 'dueTaka' => 0, 'asksRefundTo' => true,
                'paidBy' => ['who' => 'viewer', 'name' => null]])
            ->and($own['move']['url'])->toBe("{$this->base}/{$booking->id}/move")
            ->and($own['move']['movesLeft'])->toBe(2)
            ->and($own['move']['until'])->toBe('2027-01-16T21:00:00Z')
            ->and($own['move']['day'])->toBe('2027-01-19')
            ->and($own['move']['days'][0])->toBe(['day' => '2027-01-15', 'free' => 0])
            ->and($own['move']['days'][4])->toBe(['day' => '2027-01-19', 'free' => 1])
            ->and(array_column($own['move']['times'], 'id'))->toBe([$free])
            ->and($own['consent']['state'])->toBe('due');
    });

    it('shows the day that was asked for, and the first free one for a day it cannot show', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        BookingFixtures::slot($this->doctor, '2027-01-18 10:00');
        $second = BookingFixtures::slot($this->doctor, '2027-01-20 10:00');
        $move = fn (string $day): array => wp12a_b_page($this->user, $booking, $day)['own']['move'];

        expect(array_column($move('?day=2027-01-20')['times'], 'id'))->toBe([$second])
            ->and([$move('?day=2027-01-16')['day'], $move('?day=2027-01-16')['times']])->toBe(['2027-01-16', []]);
        foreach (['?day=2027-01-14', '?day=2029-01-01', '?day=2027-02-31', '?day=tomorrow', '?day[]=x'] as $day) {
            expect($move($day)['day'])->toBe('2027-01-18');
        }
    });

    it('offers no time of another field of the same doctor', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        $other = BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
        DB::table('slots')->where('id', $other)->update(['speciality_id' => CalendarFixtures::primary(CalendarFixtures::doctor())]);

        expect(array_sum(array_column(wp12a_b_page($this->user, $booking)['own']['move']['days'], 'free')))->toBe(0);
    });

    it('says less comes back and that it is too late to move, as the hours go by', function (string $now, int $share, int $taka, bool $asks, bool $moves): void {
        MyBookingFixtures::basket($booking = wp12a_b_paid('2027-01-17 09:00'));
        BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
        $this->clock->set($now);
        $own = wp12a_b_page($this->user, $booking)['own'];

        expect([$own['cancel']['shareBp'], $own['cancel']['shareTaka'], $own['cancel']['asksRefundTo']])->toBe([$share, $taka, $asks])
            ->and($own['move']['url'] !== null)->toBe($moves)
            ->and($own['move']['times'] !== [])->toBe($moves);
    })->with([
        'exactly 24 hours before' => ['2027-01-16 03:00:00', 10_000, 500, true, true],
        'a second later' => ['2027-01-16 03:00:01', 5_000, 250, true, true],
        'exactly 6 hours before' => ['2027-01-16 21:00:00', 5_000, 250, true, true],
        'in the last 6 hours' => ['2027-01-16 21:00:01', 0, 0, false, false],
    ]);

    it('offers neither once the consult has begun', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        $this->clock->set('2027-01-17 03:00:00');
        $own = wp12a_b_page($this->user, $booking)['own'];

        expect([$own['cancel'], $own['move'], $own['bookAgainUrl']])->toBe([null, null, null]);
        $this->clock->set('2027-01-17 03:30:00');
        expect(wp12a_b_page($this->user, $booking)['own']['bookAgainUrl'])->toBe("/app/people/{$this->person->id}/book?doctor={$this->doctor}");
    });

    it('shows a cancelled booking with what comes back, who did it and the way to book again', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        // The moment after the press: the job has not settled it yet.
        Queue::fake([SettleBookingDebtsJob::class]);
        MyBookingFixtures::cancel($caregiver, $booking->id, 10_000, 'wallet');
        $props = wp12a_b_page($this->user, $booking);

        expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props))->toBe([])
            ->and($props['own']['refund'])->toBe(['state' => 'not_yet', 'taka' => null, 'walletTaka' => 0, 'nettedTaka' => 0, 'reason' => 'patient_cancel', 'decidedAt' => '2027-01-15T06:00:00Z'])
            ->and($props['own']['cancelledBy'])->toBe(['who' => 'helper', 'name' => 'Karim Uddin'])
            ->and([$props['own']['move'], $props['own']['cancel'], $props['own']['consent']])->toBe([null, null, null])
            ->and($props['own']['bookAgainUrl'])->toBe("/app/people/{$this->person->id}/book?doctor={$this->doctor}");
    });

    it('says that the doctor cannot come: a move that does not count, and everything back', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 08:00', '2027-01-17 12:00');
        BookingFixtures::slot($this->doctor, '2027-01-19 10:00');
        $this->clock->set('2027-01-17 02:00:00');
        $props = wp12a_b_page($this->user, $booking);

        expect($props['doctorCannotCome'])->toBeTrue()
            ->and($props['own']['cancel']['shareBp'])->toBe(10_000)
            ->and([$props['own']['move']['movesLeft'], $props['own']['move']['until']])->toBe([null, null])
            ->and($props['own']['move']['url'])->not->toBeNull()
            ->and($props['own']['move']['times'])->toHaveCount(1);
    });

    it('shows a reader the consult and its earlier times, without the group of the side', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        PeopleFixtures::web($this->user);
        PeopleFixtures::form('post', "{$this->base}/{$booking->id}/move", ['slot_id' => BookingFixtures::slot($this->doctor, '2027-01-19 09:00'), 'version' => MyBookingFixtures::version($booking->id)])->assertStatus(303);
        $reader = MyBookingFixtures::reader($this->person);
        $props = wp12a_b_page($reader, $booking);

        expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props, side: false))->toBe([])
            ->and($props)->not->toHaveKey('own')
            ->and($props['earlier'])->toBe([['from' => '2027-01-17T03:00:00Z', 'to' => '2027-01-19T03:00:00Z', 'movedAt' => '2027-01-15T06:00:00Z', 'doctorCouldNotCome' => false]])
            ->and(wp12a_b_reads($reader))->toBe(['bookings:share']);
    });

    it('writes down who opened it for somebody else, and nothing for the person', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        wp12a_b_page($caregiver, $booking);
        wp12a_b_page($this->user, $booking);

        expect(wp12a_b_reads($caregiver))->toBe(['bookings:acting_for'])->and(wp12a_b_reads($this->user))->toBe([]);
    });

    it('is a 404 below another person, for a stranger and for an id nobody has', function (): void {
        $booking = wp12a_b_paid('2027-01-17 09:00');
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        PeopleFixtures::visit("/app/people/{$child->id}/bookings/{$booking->id}")->assertNotFound();
        PeopleFixtures::visit("{$this->base}/".Str::uuid7())->assertNotFound();
        [$stranger] = BookingFixtures::signedUp();
        PeopleFixtures::web($stranger);
        PeopleFixtures::visit("{$this->base}/{$booking->id}")->assertNotFound();
    });
});
