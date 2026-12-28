<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingsService;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Contracts\PaymentStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/*
 * The free times of one doctor (PA-26, plan-WP-12 decisions 8, 12, 13 and 18): the page of a person and the public answer of the
 * API. Now is Friday 15 January 2027, noon in Dhaka; a time is offered when it starts after the end of a hold taken now.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    $this->check = BookingFixtures::clearCheck($this->user, $this->person->id);
    $this->page = "/app/people/{$this->person->id}/book/doctors/{$this->doctor}";
    PeopleFixtures::web($this->user);
});

/** @return array<string, mixed> */
function wp12a_a_times(string $query = ''): array
{
    [$component, $props] = PeopleFixtures::page(test()->page.$query);
    expect($component)->toBe('patient/booking/times')->and(BookingPagesContract::mismatchesFor($component, $props))->toBe([]);

    return $props;
}

/** A second field of this doctor with prices of its own, and its id. @param  array<string, int>  $prices */
function wp12a_a_field(array $prices): string
{
    $id = CalendarFixtures::speciality();
    DB::table('doctor_specialities')->insert(['doctor_id' => test()->doctor, 'speciality_id' => $id, 'is_primary' => false]);
    foreach ($prices as $mode => $taka) {
        CalendarFixtures::fee($id, $mode, ['fee_taka' => $taka]);
    }

    return $id;
}

/** A free time that belongs to this field. */
function wp12a_a_slotOf(string $specialityId, string $start, string $modes = '{video,audio}'): void
{
    DB::table('slots')->where('id', BookingFixtures::slot(test()->doctor, $start, modes: $modes))->update(['speciality_id' => $specialityId]);
}

describe('the page', function (): void {
    it('sends exactly what the contract names and opens on the first day with a free time', function (): void {
        $slot = BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
        BookingFixtures::slot($this->doctor, '2027-01-18 09:00', modes: '{audio}');
        $props = wp12a_a_times();

        expect($props['day'])->toBe('2027-01-17')
            ->and($props['times'])->toBe([['id' => $slot, 'startsAt' => '2027-01-17T03:00:00Z', 'endsAt' => '2027-01-17T03:30:00Z', 'modes' => ['video', 'audio'], 'prices' => ['video' => 500, 'audio' => 500]]])
            ->and($props['days'][0])->toBe(['day' => '2027-01-15', 'free' => 0])
            ->and($props['days'][2])->toBe(['day' => '2027-01-17', 'free' => 1])
            ->and(count($props['days']))->toBe(1 + app(SettingsService::class)->int('booking.max_days_ahead'))
            ->and($props['doctor']['id'])->toBe($this->doctor)
            ->and($props['holdMinutes'])->toBe(10)
            ->and($props['bookUrl'])->toBe("/app/people/{$this->person->id}/bookings")
            ->and($props['dangerCheckId'])->toBe($this->check)
            ->and($props['startUrl'])->toBe("/app/people/{$this->person->id}/book?doctor={$this->doctor}")
            ->and($props['doctorsUrl'])->toBe("/app/people/{$this->person->id}/book/doctors")
            ->and($props['emergencyUrl'])->toBe("/app/people/{$this->person->id}/emergency")
            ->and($props['barName'])->toBeNull();
    });

    it('shows the day that was asked for, empty or not, and the first free one for a day it cannot show', function (): void {
        BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
        BookingFixtures::slot($this->doctor, '2027-01-18 23:45');

        expect(array_column(wp12a_a_times('?day=2027-01-18')['times'], 'startsAt'))->toBe(['2027-01-18T17:45:00Z'])
            ->and(wp12a_a_times('?day=2027-01-16')['times'])->toBe([])
            ->and(wp12a_a_times('?day=2027-01-16')['day'])->toBe('2027-01-16');
        foreach (['?day=2027-01-14', '?day=2029-01-01', '?day=2027-02-31', '?day=tomorrow', '?day=', '?day[]=x'] as $day) {
            expect(wp12a_a_times($day)['day'])->toBe('2027-01-17');
        }
    });

    it('shows today when nothing is free at all', function (): void {
        $props = wp12a_a_times();

        expect([$props['day'], $props['times']])->toBe(['2027-01-15', []]);
    });

    it('leads to the list where the unpaid bookings of this login stand, also when they are of a child', function (): void {
        $own = "/app/people/{$this->person->id}/bookings";
        expect(wp12a_a_times()['bookingsUrl'])->toBe($own);

        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        app()->forgetScopedInstances();
        $held = BookingFixtures::held($this->user, $child->id, BookingFixtures::slot($this->doctor, '2027-01-18 09:00'));
        expect(wp12a_a_times()['bookingsUrl'])->toBe("/app/people/{$child->id}/bookings");

        // Ran out, so there is nothing to pay there any more.
        $this->clock->advance('11 minutes');
        expect(wp12a_a_times()['bookingsUrl'])->toBe($own)->and($held->refresh()->status)->toBe('pending_payment');
    });

    it('names the price of the field of each time, and offers no type without a price', function (): void {
        $second = wp12a_a_field(['audio' => 300]);
        BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
        wp12a_a_slotOf($second, '2027-01-17 10:00');
        wp12a_a_slotOf($second, '2027-01-17 11:00', '{video}');
        $props = wp12a_a_times();

        expect(array_map(fn (array $time): array => [$time['modes'], $time['prices']], $props['times']))->toBe([
            [['video', 'audio'], ['video' => 500, 'audio' => 500]],
            [['audio'], ['video' => null, 'audio' => 300]],
        ])->and($props['days'][2]['free'])->toBe(2);
    });

    it('names the price of now, never one that begins later', function (): void {
        CalendarFixtures::fee(CalendarFixtures::primary($this->doctor), 'video', ['doctor_id' => $this->doctor, 'fee_taka' => 900, 'valid_from' => '2027-01-16 00:00+00']);
        BookingFixtures::slot($this->doctor, '2027-01-17 09:00');

        expect(wp12a_a_times()['times'][0]['prices']['video'])->toBe(500);
    });

    it('gives no way to book while something is missing, and still shows the times', function (Closure $missing): void {
        BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
        $missing();
        $props = wp12a_a_times();

        expect($props['bookUrl'])->toBeNull()->and($props['times'])->not->toBe([]);
    })->with([
        'no answer to the questions' => [fn (): int => DB::table('danger_sign_checks')->delete()],
        'an answer that is too old' => [fn () => test()->clock->advance('30 minutes')],
        'an area that is not served' => [fn (): string => BookingFixtures::upazila(covered: false)],
        'no area' => [fn (): int => DB::table('persons')->where('id', test()->person->id)->update(['upazila_id' => null])],
        'terms that are not accepted' => [fn () => FlowsFixtures::consent(test()->user, test()->person->id, 'withdrawn')],
        'booking is not open' => [fn () => app()->bind(PaymentDoor::class, fn (): PaymentDoor => new class implements PaymentDoor
        {
            public function isOpen(): bool
            {
                return false;
            }

            public function next(string $bookingId): PaymentStep
            {
                return PaymentStep::redirect('/not-asked');
            }
        })],
    ]);

    it('lets a person book without an answer while no list is published', function (): void {
        DB::table('danger_sign_checks')->delete();
        DB::table('rule_sets')->where(['kind' => RuleSetKind::DangerSigns->value, 'status' => 'active'])->update(['status' => 'retired']);
        $props = wp12a_a_times();

        expect($props['bookUrl'])->not->toBeNull()->and($props['dangerCheckId'])->toBeNull();
    });

    it('is the same 404 for a doctor nobody can book and for an unknown one', function (): void {
        $sent = function (string $id): array {
            $answer = PeopleFixtures::visit("/app/people/{$this->person->id}/book/doctors/{$id}");

            return [$answer->status(), str_replace($id, '<id>', (string) $answer->getContent())];
        };
        DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false]);

        expect($sent($this->doctor)[0])->toBe(404)->and($sent($this->doctor))->toBe($sent((string) Str::uuid7()));
    });
});

describe('the public answer', function (): void {
    beforeEach(function (): void {
        $this->ask = function (string $query = '', ?string $doctor = null): TestResponse {
            $answer = PeopleFixtures::api('get', '/api/v1/doctors/'.($doctor ?? $this->doctor)."/slots{$query}");
            OpenApiAnswer::assertMatches('/doctors/{id}/slots', 'get', $answer);

            return $answer;
        };
        $this->starts = fn (string $query = ''): array => array_column(($this->ask)($query)->assertOk()->json('data'), 'starts_at');
    });

    it('offers what starts after the end of a hold taken now, for seven days when nothing is asked', function (): void {
        BookingFixtures::slot($this->doctor, '2027-01-15 12:10');
        $first = BookingFixtures::slot($this->doctor, '2027-01-15 12:45');
        BookingFixtures::slot($this->doctor, '2027-01-21 23:30');
        BookingFixtures::slot($this->doctor, '2027-01-22 00:00');
        $answer = ($this->ask)()->assertOk();

        expect($answer->json('data.0'))->toBe(['id' => $first, 'starts_at' => '2027-01-15T06:45:00Z', 'ends_at' => '2027-01-15T07:15:00Z', 'modes' => ['video', 'audio']])
            ->and(BookingPagesContract::typeMismatches('ApiFreeSlot', $answer->json('data.0')))->toBe([])
            ->and(array_column($answer->json('data'), 'starts_at'))->toBe(['2027-01-15T06:45:00Z', '2027-01-21T17:30:00Z'])
            ->and($answer->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('takes days in Bangladesh, both ends included, and a type', function (): void {
        BookingFixtures::slot($this->doctor, '2027-01-17 00:00');
        BookingFixtures::slot($this->doctor, '2027-01-18 23:30', modes: '{audio}');
        BookingFixtures::slot($this->doctor, '2027-01-19 00:00');

        expect(($this->starts)('?from=2027-01-17&to=2027-01-18'))->toBe(['2027-01-16T18:00:00Z', '2027-01-18T17:30:00Z'])
            ->and(($this->starts)('?from=2027-01-17&to=2027-01-18&mode=video'))->toBe(['2027-01-16T18:00:00Z'])
            ->and(($this->starts)('?from=2027-01-19'))->toBe(['2027-01-18T18:00:00Z'])
            ->and(($this->starts)('?from=2026-12-20&to=2027-01-17'))->toBe(['2027-01-16T18:00:00Z']);
    });

    it('refuses a day it cannot read, days the wrong way round, more than 31 days and another type', function (string $query): void {
        expect(($this->ask)($query)->assertStatus(422)->json('errors'))->not->toBe([]);
    })->with(['?from=tomorrow', '?from=2027-02-31', '?from=2027-01-20&to=2027-01-19', '?from=2027-01-15&to=2027-02-15', '?to=2027-03-01', '?mode=chat', '?from[]=x']);

    it('takes 31 days', function (): void {
        ($this->ask)('?from=2027-01-15&to=2027-02-14')->assertOk();
    });

    it('offers no type without a price, and no time that has none left', function (): void {
        $second = wp12a_a_field(['audio' => 300]);
        wp12a_a_slotOf($second, '2027-01-17 09:00');
        wp12a_a_slotOf($second, '2027-01-17 10:00', '{video}');

        expect(array_column(($this->ask)()->json('data'), 'modes'))->toBe([['audio']])
            ->and(($this->starts)('?mode=video'))->toBe([]);
    });

    it('is an empty list for a doctor nobody can book, an unknown one and what is no id', function (): void {
        BookingFixtures::slot($this->doctor, '2027-01-17 09:00');
        DB::table('doctors')->where('id', $this->doctor)->update(['is_bookable' => false]);

        foreach ([$this->doctor, (string) Str::uuid7(), 'nobody'] as $id) {
            expect(($this->ask)('', $id)->assertOk()->json())->toBe(['data' => []]);
        }
    });
});
