<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\DangerSignCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures as Q;
use Tests\Support\RosterFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * The pages of "a doctor now" for the patient (plan-WP-12 decisions 34 to 40, route table 12b): what they are given, field by field
 * against types/queue-pages.d.ts, the way from the danger questions to the doctor, and who gets none of it.
 */

beforeEach(function (): void {
    $this->clock = Q::boot();
    Queue::fake();
    BookingFixtures::shop();
    $this->doctor = RosterFixtures::doctor(name: 'Nadia Rahman');
    $this->shift = Q::shift($this->doctor);
    Q::price();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->start = "/app/people/{$this->person->id}/instant";
    PeopleFixtures::web($this->user);
});

/** @return array<string, mixed> the props of an address, which fit the type of the page */
function w12b_page(string $url, string $component, string $type): array
{
    [$name, $all] = PeopleFixtures::page($url);
    expect($name)->toBe($component);
    $props = array_intersect_key($all, array_flip(array_keys((new PagesContract(['types/queue-pages.d.ts', 'types/booking-pages.d.ts'], true))->membersOf($type))));
    expect((new PagesContract(['types/queue-pages.d.ts', 'types/booking-pages.d.ts'], true))->mismatches($type, $props))->toBe([]);

    return $props;
}

/** @return array<string, mixed> */
function w12b_startPage(): array
{
    return w12b_page(test()->start, 'patient/instant/start', 'InstantStartPage');
}

function w12b_ticked(User $user): string
{
    return DangerSignCheck::factory()->create([
        'person_id' => test()->person->id, 'checked_by_user_id' => $user->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
        'outcome' => 'emergency_shown', 'emergency_shown_at' => now(), 'created_at' => now(),
    ])->id;
}

/** A paid place in the line, and its waiting page. @return array{0: Booking, 1: string} */
function w12b_waiting(): array
{
    $booking = Q::paid(Q::unpaid(test()->user, test()->person));

    return [$booking, "/app/people/{$booking->person_id}/bookings/{$booking->id}/queue"];
}

it('asks the danger questions first, and a clear answer leads back here', function (): void {
    expect(w12b_startPage())->dangerUrl->toBe("/app/people/{$this->person->id}/book?to=instant")->joinUrl->toBeNull()->state->toBe('open');

    $list = RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns);
    PeopleFixtures::form('post', "/app/people/{$this->person->id}/danger-checks", ['version' => $list, 'signs' => [], 'to' => 'instant'])->assertSessionHasNoErrors()->assertRedirect($this->start);
    expect(w12b_startPage())->dangerUrl->toBeNull()->joinUrl->toBe($this->start)->isUrgent->toBeFalse()->dangerCheckId->toBe(DangerSignCheck::query()->sole()->id)
        ->modes->toBe([['mode' => 'video', 'feeTaka' => Q::FEE]])->waitMinutes->toBe(8);
});

it('leads whoever ticked a sign from the emergency page to the front of the line', function (): void {
    $check = w12b_ticked($this->user);
    [, $emergency] = PeopleFixtures::page("/app/people/{$this->person->id}/emergency");
    expect($emergency['doctorNowUrl'])->toBe($this->start)->and($emergency['help']['number'])->toBe('999')
        ->and(w12b_startPage())->isUrgent->toBeTrue()->dangerCheckId->toBe($check)->joinUrl->toBe($this->start);

    Q::seats($this->shift, 'away');
    expect(PeopleFixtures::page("/app/people/{$this->person->id}/emergency")[1]['doctorNowUrl'])->toBeNull();
});

it('does not tell a caregiver that somebody else ticked a sign', function (): void {
    w12b_ticked($this->user);
    PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
    expect(w12b_startPage())->isUrgent->toBeFalse()->dangerCheckId->toBeNull()->dangerUrl->not->toBeNull()
        ->and(PeopleFixtures::page("/app/people/{$this->person->id}/emergency")[1]['doctorNowUrl'])->toBeNull();
});

it('says why nothing can be bought', function (string $state, Closure $make): void {
    BookingFixtures::clearCheck($this->user, $this->person->id);
    $make($this);
    expect(w12b_startPage())->state->toBe($state)->joinUrl->toBeNull();
})->with([
    'closed' => ['closed', fn () => DB::table('duty_shifts')->update(['ends_at' => now()])],
    'nobody there' => ['no_doctor', fn (object $test) => Q::seats($test->shift, 'away')],
    'full' => ['busy', fn () => [Q::inLine(), Q::inLine(), Q::inLine()]],
]);

it('goes to the payment, and after it to the waiting page', function (): void {
    $sent = ['mode' => 'video', 'fee_shown_taka' => Q::FEE, 'danger_check_id' => BookingFixtures::clearCheck($this->user, $this->person->id)];
    PeopleFixtures::form('post', $this->start, $sent)->assertSessionHasNoErrors()->assertStatus(303);
    $booking = Booking::query()->sole();
    $page = "/app/people/{$this->person->id}/bookings/{$booking->id}";

    // Not paid: the steps, which can be let go of, and the way back leads here and to no doctor.
    PeopleFixtures::visit("{$page}/queue")->assertRedirect($page);
    [$name, $steps] = PeopleFixtures::page($page);
    expect($name)->toBe('patient/booking/steps')->and($steps['timesUrl'])->toBe($this->start)->and($steps['cancel']['url'])->toBe("{$page}/cancel")
        ->and(w12b_startPage())->runningUrl->toBe($page)->joinUrl->toBeNull()
        // The rules of the line and not those of an appointment: nothing here begins at an hour that one could cancel "24 hours before".
        ->and($steps['rules']['line'])->toBe(['beforeDoctorBp' => 10000, 'afterDoctorBp' => 5000, 'noDoctorBp' => 10000]);

    Q::paid($booking);
    expect(PeopleFixtures::page($page)[1]['own']['waitUrl'])->toBe("{$page}/queue")
        ->and(PeopleFixtures::page($page)[1]['own']['rules']['line'])->toBe(['beforeDoctorBp' => 10000, 'afterDoctorBp' => 5000, 'noDoctorBp' => 10000])
        ->and(w12b_startPage())->runningUrl->toBe("{$page}/queue");
});

it('names the fields a refused order was wrong in, and the running one', function (): void {
    PeopleFixtures::form('post', $this->start, ['mode' => 'chat', 'fee_shown_taka' => -1])->assertSessionHasErrors(['mode', 'fee_shown_taka']);
    w12b_waiting();
    PeopleFixtures::form('post', $this->start, ['mode' => 'video', 'fee_shown_taka' => Q::FEE])->assertSessionHasErrors(['running']);
    expect(Booking::query()->count())->toBe(1);
});

it('shows the place, then the doctor with degree and BMDC number, then the end', function (): void {
    Q::inLine();
    $this->clock->advance('1 second');
    [$booking, $url] = w12b_waiting();
    $read = fn (): array => w12b_page($url, 'patient/instant/wait', 'InstantWaitPage');

    expect($read())->state->toBe('waiting')->ahead->toBe(1)->waitMinutes->toBe(16)->doctor->toBeNull()->waitUntil->not->toBeNull()->leave->shareBp->toBe(10_000);

    DB::table('queue_entries')->where('booking_id', '<>', $booking->id)->update(['status' => 'left', 'ended_at' => now()]);
    DB::table('doctor_qualifications')->where('doctor_id', $this->doctor->id)->delete();
    DB::table('doctor_qualifications')->insert(['doctor_id' => $this->doctor->id, 'degree' => 'MBBS', 'sort' => 1]);
    Q::tick();
    expect($read())->state->toBe('waiting')->doctor->toBeNull();

    Q::taken($booking, $this->doctor);
    expect($read())->state->toBe('assigned')->ahead->toBeNull()->waitUntil->toBeNull()->callUrl->toBeNull()->leave->shareBp->toBe(5000)
        ->doctor->degrees->toBe('MBBS')->doctor->bmdcNumber->toBe($this->doctor->bmdc_number)->doctor->name->toContain('Nadia Rahman');

    PeopleFixtures::form('delete', $url, ['share_bp' => 5000])->assertSessionHasNoErrors()->assertRedirect("/app/people/{$this->person->id}/bookings/{$booking->id}");
    expect(Q::state($booking))->toBe(['cancelled', 'left', 'queue_left 5000', 'cancelled'])
        ->and($read())->state->toBe('ended')->leave->toBeNull()->doctor->toBeNull();
});

it('gives nobody less back than the page showed', function (): void {
    [$booking, $url] = w12b_waiting();
    Q::tick();
    Q::taken($booking, $this->doctor);
    PeopleFixtures::form('delete', $url, ['share_bp' => 10_000])->assertSessionHasErrors();
    PeopleFixtures::form('delete', $url, [])->assertSessionHasErrors('share_bp');
    expect(Q::state($booking)[0])->toBe('assigned');
});

it('is not there for whoever does not act for the patient', function (Closure $who): void {
    [$booking, $url] = w12b_waiting();
    PeopleFixtures::web($who($this->person));
    PeopleFixtures::visit($this->start)->assertNotFound();
    PeopleFixtures::form('post', $this->start, ['mode' => 'video', 'fee_shown_taka' => Q::FEE])->assertNotFound();
    PeopleFixtures::visit($url)->assertNotFound();
    PeopleFixtures::form('delete', $url, ['share_bp' => 10_000])->assertNotFound();
    expect(Q::state($booking)[0])->toBe('in_queue');
})->with([
    'a stranger' => [fn () => BookingFixtures::signedUp()[0]],
    'somebody the bookings were only shown to' => [fn ($person) => MyBookingFixtures::reader($person)],
    'a caregiver without the bookings' => [fn ($person) => BookingFixtures::caregiver($person, ['payments'])],
]);

it('has no waiting page for a booked time', function (): void {
    $booking = Booking::factory()->create(['person_id' => $this->person->id, 'booked_by_user_id' => $this->user->id, 'status' => 'confirmed']);
    $url = "/app/people/{$this->person->id}/bookings/{$booking->id}/queue";
    PeopleFixtures::visit($url)->assertNotFound();
    PeopleFixtures::form('delete', $url, ['share_bp' => 10_000])->assertNotFound();
    expect($booking->refresh()->status)->toBe('confirmed');
});

it('leads the menu and the website to the person who was picked', function (): void {
    PeopleFixtures::visit('/app/instant')->assertRedirect($this->start);
});
