<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassMoneyStandIn;

uses(RefreshDatabase::class);

/*
 * DC-21, the page and its order over HTTP (plan-WP-19 decisions 12 to 19): who may open it, what stands on it, and where the reason is
 * read. The rules themselves are in ActForDoctorTest.
 */

beforeEach(function (): void {
    // 12:00 on 15 January in Dhaka; the consult is on the 18th at 09:00.
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    Queue::fake();
    $this->money = PassMoneyStandIn::bind();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->office = OfficeFixtures::office();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = DoctorOutFixtures::login($this->doctor);
    DoctorOutFixtures::works($this->doctor);
    $this->slot = BookingFixtures::slot($this->doctor, DoctorOutFixtures::AT);
    $this->booking = MyBookingFixtures::paid($this->user, $this->person->id, $this->slot);
    $this->console = "/console/bookings/{$this->booking->id}";
    $this->admin = "/admin/bookings/{$this->booking->id}";
    $this->asDoctor = fn () => OfficeFixtures::signIn($this->login, Surface::Console);
    $this->order = fn (array $data = []): array => [
        'action' => 'cancel', 'reason' => DoctorOutFixtures::REASON, 'once_key' => (string) Str::uuid7(), 'version' => MyBookingFixtures::version($this->booking->id), ...$data,
    ];
});

it('shows the doctor who is free then with their price, the own free times, and nothing of the health of the patient', function (): void {
    $same = DoctorOutFixtures::colleague($this->doctor, 500);
    $dearer = DoctorOutFixtures::colleague($this->doctor, 800);
    $away = DoctorOutFixtures::colleague($this->doctor, 500, '2027-01-18 10:00');
    ($this->asDoctor)();
    $props = OfficeFixtures::props("{$this->console}/pass-doctors");

    expect(BookingPagesContract::mismatchesFor('console/bookings/cannot-come', $props))->toBe([])
        ->and($props['booking'])->toBe(['startsAt' => '2027-01-18T03:00:00Z', 'endsAt' => '2027-01-18T03:30:00Z', 'mode' => 'video', 'number' => null, 'patientName' => 'Rahima Begum'])
        ->and([$props['doctor'], $props['closed'], $props['offer'], $props['actUrl']])->toBe([null, null, null, "{$this->console}/cannot-come"])
        ->and($props['pass']['isOpen'])->toBeTrue()->and($props['pass']['nextUrl'])->toBeNull();
    $found = array_column($props['pass']['doctors'], null, 'slotId');
    expect(array_keys($found))->toEqualCanonicalizing([DoctorOutFixtures::slotOf($same), DoctorOutFixtures::slotOf($dearer)])
        ->and($found[DoctorOutFixtures::slotOf($dearer)])->toMatchArray(['feeTaka' => 800, 'differenceTaka' => 300])
        ->and($found[DoctorOutFixtures::slotOf($same)])->toMatchArray(['feeTaka' => 500, 'differenceTaka' => 0]);
});

it('goes on after twenty doctors, and offers nobody twice', function (): void {
    foreach (range(1, 22) as $_) {
        DoctorOutFixtures::colleague($this->doctor, 500);
    }
    ($this->asDoctor)();
    $first = OfficeFixtures::props("{$this->console}/pass-doctors")['pass'];
    $second = OfficeFixtures::props((string) $first['nextUrl'])['pass'];

    expect($first['doctors'])->toHaveCount(20)->and($second['doctors'])->toHaveCount(2)->and($second['nextUrl'])->toBeNull()
        ->and(array_unique(array_column([...$first['doctors'], ...$second['doctors']], 'slotId')))->toHaveCount(22);
});

it('opens for the doctor, the supervisor of now and the office, and is an unknown address for everybody else', function (string $who, string $on, int $status): void {
    $as = [
        'the doctor' => fn (): User => $this->login,
        'another doctor' => fn (): User => DoctorOutFixtures::login(CalendarFixtures::doctor()),
        'a supervisor without a shift' => fn (): User => DoctorOutFixtures::login(CalendarFixtures::doctor(), 'SUP'),
        'the office' => fn (): User => $this->office,
        'finance' => fn (): User => AccessFixtures::staff(['FIN']),
        'the first doctor after a pass' => function (): User {
            DoctorOutFixtures::pass($this->login, $this->booking, DoctorOutFixtures::colleague($this->doctor, 500), 500);

            return $this->login;
        },
        'the office for its own side' => function (): User {
            DB::table('bookings')->where('id', $this->booking->id)->update(['booked_by_user_id' => $this->office->id]);

            return $this->office;
        },
    ][$who]();
    OfficeFixtures::signIn($as, $on === 'console' ? Surface::Console : Surface::Admin);
    $url = $on === 'console' ? $this->console : $this->admin;
    $before = MyBookingFixtures::picture();

    expect(OfficeFixtures::visit("{$url}/pass-doctors")->status())->toBe($status);
    if ($status !== 200) {
        expect(OfficeFixtures::post("{$url}/cannot-come", ($this->order)())->status())->toBe($status)
            ->and(MyBookingFixtures::picture())->toEqual($before);
    }
})->with([
    ['the doctor', 'console', 200], ['another doctor', 'console', 404], ['a supervisor without a shift', 'console', 404], ['the first doctor after a pass', 'console', 404],
    ['the office', 'admin', 200], ['the office for its own side', 'admin', 404], ['finance', 'admin', 403],
]);

it('takes the order once, tells how it went, and goes back to the list', function (): void {
    ($this->asDoctor)();
    $order = ($this->order)();
    OfficeFixtures::post("{$this->console}/cannot-come", $order, "{$this->console}/pass-doctors")->assertStatus(303)->assertRedirect('/console/bookings');
    expect($this->booking->refresh()->status)->toBe('cancelled');

    // The answer was lost and they tap again.
    OfficeFixtures::post("{$this->console}/cannot-come", $order, "{$this->console}/pass-doctors")->assertStatus(303);
    expect(DB::table('booking_interventions')->count())->toBe(1);
});

it('waits for the patient on the page when the doctor is dearer', function (): void {
    $dearer = DoctorOutFixtures::colleague($this->doctor, 800);
    ($this->asDoctor)();
    OfficeFixtures::post("{$this->console}/cannot-come", ($this->order)(['action' => 'pass', 'slot_id' => DoctorOutFixtures::slotOf($dearer), 'fee_taka' => 800]))
        ->assertRedirect("{$this->console}/pass-doctors");
    $props = OfficeFixtures::props("{$this->console}/pass-doctors");

    expect($props['offer'])->toMatchArray(['differenceTaka' => 300, 'until' => '2027-01-15T06:30:00Z'])->and(BookingPagesContract::mismatchesFor('console/bookings/cannot-come', $props))->toBe([]);
});

it('refuses an order without a reason, without a time or of an unknown kind, and says it beside the field', function (array $data, string $field): void {
    ($this->asDoctor)();
    $before = MyBookingFixtures::picture();
    OfficeFixtures::post("{$this->console}/cannot-come", ($this->order)($data), "{$this->console}/pass-doctors")->assertSessionHasErrors($field);

    expect(MyBookingFixtures::picture())->toEqual($before);
})->with([
    'no reason' => [['reason' => ''], 'reason'], 'four letters' => [['reason' => ' ill '], 'reason'], 'too long' => [['reason' => str_repeat('a', 501)], 'reason'],
    'no time' => [['action' => 'reschedule'], 'slot_id'], 'no price' => [['action' => 'pass', 'slot_id' => '01945f3e-0000-7000-8000-000000000000'], 'fee_taka'],
    'unknown' => [['action' => 'sell'], 'action'], 'no key' => [['once_key' => ''], 'once_key'],
]);

it('says why nothing can be done any more, and offers nothing', function (Closure $what, string $closed): void {
    $what->call($this);
    ($this->asDoctor)();
    $props = OfficeFixtures::props("{$this->console}/pass-doctors");

    expect([$props['closed'], $props['actUrl'], $props['pass'], $props['times'], $props['offer']])->toBe([$closed, null, null, null, null])
        ->and(BookingPagesContract::mismatchesFor('console/bookings/cannot-come', $props))->toBe([]);
})->with([
    'it has begun' => [fn () => test()->clock->set('2027-01-18 03:00:00'), 'too_late'],
    'a doctor now' => [fn () => DB::table('bookings')->where('id', test()->booking->id)->update(['kind' => 'instant']), 'by_the_hour'],
]);

it('gives the reason to whoever may act for a doctor, and to no page of the patient and no list', function (): void {
    ($this->asDoctor)();
    OfficeFixtures::post("{$this->console}/cannot-come", ($this->order)())->assertStatus(303);
    OfficeFixtures::signIn($this->office);
    $page = OfficeFixtures::props($this->admin);

    expect($page['doctorOut'])->toMatchArray(['action' => 'cancel', 'decision' => 'not_needed', 'byStaffName' => null, 'reason' => DoctorOutFixtures::REASON])
        // No empty card of a reason that the office never wrote.
        ->and($page['cancelReason'])->toBeNull()->and($page['cannotComeUrl'])->toBeNull()
        ->and(BookingPagesContract::mismatchesFor('admin/bookings/show', $page))->toBe([]);

    $lists = (string) json_encode([OfficeFixtures::rows('?filter[day]=2027-01-18'), OfficeFixtures::rows()]);
    ($this->asDoctor)();
    $lists .= (string) json_encode(OfficeFixtures::props('/console/bookings?day=2027-01-18'));
    OfficeFixtures::signIn($this->user, Surface::PatientWeb);
    $own = OfficeFixtures::props("/app/people/{$this->person->id}/bookings/{$this->booking->id}");
    $lists .= (string) json_encode([$own, OfficeFixtures::props("/app/people/{$this->person->id}/bookings?tab=past")]);

    expect($lists)->not->toContain('high fever')->not->toContain('eason":""')
        ->and($own['own']['doctorActed'])->toBe(['kind' => 'cancelled', 'url' => null])
        ->and($own['own']['cancelledBy'])->toBe(['who' => 'doctor', 'name' => null]);
});

it('hides form, recording and page from the new doctor until the patient has agreed to them', function (): void {
    $new = DoctorOutFixtures::colleague($this->doctor, 500);
    DoctorOutFixtures::pass($this->login, $this->booking, $new, 500);
    OfficeFixtures::signIn(DoctorOutFixtures::login($new), Surface::Console);
    $row = OfficeFixtures::props('/console/bookings?day=2027-01-18')['bookings']['data'][0];

    expect($row)->toMatchArray(['patientName' => 'Rahima', 'waitsForYes' => true, 'hasForm' => false, 'hasVoice' => false, 'url' => null, 'cannotComeUrl' => "{$this->console}/pass-doctors"])
        ->and(OfficeFixtures::visit($this->console)->status())->toBe(404);
});
