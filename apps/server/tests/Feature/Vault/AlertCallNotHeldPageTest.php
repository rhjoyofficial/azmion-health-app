<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FakeCallServer;
use Tests\Support\MessageFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-24 decision D24: the booking of a call after a dangerous value that did not take place ends as cancelled by the doctor. Nobody of the
 * patient's side reads that the doctor cancelled. That there was a dangerous value reads only who may read the value itself, with the way to a
 * doctor and to the emergency page; everybody else reads that the call did not take place, and nothing on the page says that there is more.
 */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    MessageFixtures::setting('calls.enabled', true);
    FakeCallServer::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [, $this->doctor] = AlertFixtures::duty();
    // The doctor who has the alert of this person calls in the app.
    $this->ring = function (User $typed, Person $person): Booking {
        $this->alert = AlertFixtures::danger($typed, $person);
        app()->forgetScopedInstances();
        app(AuditContext::class)->setActorRole('DUT');
        $this->actingAs($this->doctor);
        app(AcknowledgeAlert::class)->handle($this->doctor, $this->alert->id);
        app(CallAfterAlert::class)->handle($this->doctor, $this->alert->id);

        return Booking::query()->where('critical_alert_id', $this->alert->id)->sole();
    };
    $this->notReached = function (User $typed, Person $person): Booking {
        $booking = ($this->ring)($typed, $person);
        app(WriteAlertOutcome::class)->handle($this->doctor, $this->alert->id, AlertOutcome::from('not_reached'), null);
        expect($booking->refresh()->status)->toBe('cancelled');

        return $booking;
    };
    $this->page = function (User $viewer, Person $person, string $address, string $locale = 'en'): array {
        PeopleFixtures::web($viewer);
        $this->withUnencryptedCookie('locale', $locale);

        return PeopleFixtures::page("/app/people/{$person->id}/bookings{$address}")[1];
    };
});

afterEach(fn () => RightsFixtures::cleanFiles());

/** Hidden from this login. */
function wp24_c_hide(string $personId, string $observationId, User $from): void
{
    PrivacyRule::factory()->create(['person_id' => $personId, 'item_type' => 'observation', 'item_id' => $observationId, 'hidden_from_user_id' => $from->id]);
    app()->forgetScopedInstances();
}

/** @return array{title: string, body: string, emergencyUrl: string} */
function wp24_c_told(Person $person, string $locale): array
{
    return ['title' => (string) __('booking_mine.alert_call.title', [], $locale), 'body' => (string) __('booking_mine.alert_call.body', [], $locale), 'emergencyUrl' => "/app/people/{$person->id}/emergency"];
}

it('tells whoever answers for the person and whoever may read the value', function (string $who, string $locale): void {
    $person = $this->person;
    $viewer = $this->user;
    if ($who === 'manager') {
        // A child without a login: the second adult of the family answers for them too, and did not type the value.
        $group = PeopleFixtures::group($this->person);
        [$viewer, $theirs] = PeopleFixtures::patient('Salma Khatun');
        PeopleFixtures::adult($group, $theirs);
        $person = PeopleFixtures::dependant($group);
    }
    if ($who === 'caregiver') {
        $viewer = BookingFixtures::caregiver($this->person, ['bookings', 'vault_all']);
    }
    $booking = ($this->notReached)($this->user, $person);
    $props = ($this->page)($viewer, $person, "/{$booking->id}", $locale);

    expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props))->toBe([])
        ->and($props['callNotHeld'])->toBe(wp24_c_told($person, $locale))
        ->and($props['own']['cancelledBy'])->toBeNull()
        // To the list of the doctors: the doctor of an alert may have no times at all.
        ->and($props['own']['bookAgainUrl'])->toBe("/app/people/{$person->id}/book");
})->with(['holder', 'manager', 'caregiver'])->with(['bn', 'en']);

it('says to everybody else that the call did not take place, and nothing that leads to the value', function (string $who, string $locale): void {
    $viewer = match ($who) {
        'bookings only' => BookingFixtures::caregiver($this->person, ['bookings']),
        'value hidden' => BookingFixtures::caregiver($this->person, ['bookings', 'vault_all']),
        'shown the bookings' => MyBookingFixtures::reader($this->person),
    };
    $booking = ($this->notReached)($this->user, $this->person);
    if ($who === 'value hidden') {
        wp24_c_hide($this->person->id, $this->alert->observation_id, $viewer);
    }
    $isSide = $who !== 'shown the bookings';
    $props = ($this->page)($viewer, $this->person, "/{$booking->id}", $locale);

    expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props, $isSide))->toBe([])
        ->and($props['callNotHeld'])->toBe(['title' => __('booking_mine.not_held.title', [], $locale), 'body' => null, 'emergencyUrl' => null])
        ->and($props['own']['cancelledBy'] ?? null)->toBeNull();
    $said = strtolower((string) json_encode([$props, ($this->page)($viewer, $this->person, '?tab=past', $locale)], JSON_UNESCAPED_UNICODE));
    foreach (['alert', 'critical', 'danger', 'সতর্ক', 'বিপ', $this->alert->id, $this->alert->observation_id] as $word) {
        expect($said)->not->toContain($word);
    }
})->with(['bookings only', 'value hidden', 'shown the bookings'])->with(['bn', 'en']);

it('says in the list to everybody the same: the call did not take place', function (string $who): void {
    $viewer = match ($who) {
        'holder' => $this->user,
        'both rights' => BookingFixtures::caregiver($this->person, ['bookings', 'vault_all']),
        'bookings only' => BookingFixtures::caregiver($this->person, ['bookings']),
        'shown the bookings' => MyBookingFixtures::reader($this->person),
    };
    ($this->notReached)($this->user, $this->person);
    $props = ($this->page)($viewer, $this->person, '?tab=past');

    expect(BookingPagesContract::mismatchesFor('patient/booking/list', $props, $who !== 'shown the bookings'))->toBe([])
        ->and(array_column($props['bookings']['data'], 'callNotHeld'))->toBe([true])
        ->and((string) json_encode($props))->not->toContain('lert');
})->with(['holder', 'both rights', 'bookings only', 'shown the bookings']);

it('asks once for a whole page of the list', function (): void {
    $asked = function (): int {
        ($this->page)($this->user, $this->person, '?tab=past');
        DB::flushQueryLog();
        DB::enableQueryLog();
        PeopleFixtures::page("/app/people/{$this->person->id}/bookings?tab=past");
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $first = ($this->notReached)($this->user, $this->person);
    $one = $asked();
    foreach (range(1, 3) as $_) {
        $more = Booking::factory()->create(['person_id' => $this->person->id, 'doctor_id' => $first->doctor_id, 'kind' => 'alert_followup', 'slot_id' => null, 'critical_alert_id' => $this->alert->id,
            'scheduled_start' => now(), 'fee_taka' => 0, 'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $this->doctor->id]);
        DB::table('booking_status_history')->insert(['booking_id' => $more->id, 'from_status' => 'confirmed', 'to_status' => 'cancelled', 'changed_by' => $this->doctor->id, 'reason' => 'alert_call_not_held', 'changed_at' => now()]);
    }

    expect($asked())->toBe($one)
        ->and(array_column(($this->page)($this->user, $this->person, '?tab=past')['bookings']['data'], 'callNotHeld'))->toBe([true, true, true, true]);
});

it('says nothing of it while the call waits, and nothing when the call was called off for another reason', function (): void {
    $booking = ($this->ring)($this->user, $this->person);
    expect(($this->page)($this->user, $this->person, "/{$booking->id}")['callNotHeld'])->toBeNull();
    DB::transaction(fn () => app(CallBooking::class)->callOff($booking->id, 'consent_refused'));
    $props = ($this->page)($this->user, $this->person, "/{$booking->id}");

    expect($props['callNotHeld'])->toBeNull()->and($props['own']['cancelledBy'])->toBe(['who' => 'system', 'name' => null]);
});

it('says to a caregiver who may only see the bookings nothing of an alert while the doctor calls', function (string $locale): void {
    $viewer = BookingFixtures::caregiver($this->person, ['bookings']);
    $booking = ($this->ring)($this->user, $this->person);
    $said = strtolower((string) json_encode([($this->page)($viewer, $this->person, "/{$booking->id}", $locale), ($this->page)($viewer, $this->person, '', $locale)], JSON_UNESCAPED_UNICODE));

    foreach (['alert', 'critical', 'সতর্ক', $this->alert->id] as $word) {
        expect($said)->not->toContain($word);
    }
})->with(['bn', 'en']);

it('tells it in the copy of the data, in the language of the person', function (string $locale, string $says, string $state, string $never): void {
    ($this->notReached)($this->user, $this->person);
    DB::table('persons')->where('id', $this->person->id)->update(['preferred_language' => $locale]);
    app()->forgetScopedInstances();
    [, $job] = RightsFixtures::export($this->user, $this->person);
    $summary = html_entity_decode(RightsFixtures::zip((string) $job->file_id)['summary.html'], ENT_QUOTES | ENT_HTML5);
    preg_match_all('/<dt>(.*?)<\/dt><dd>(.*?)<\/dd>/', $summary, $lines, PREG_SET_ORDER);
    $of = fn (string $label): array => array_values(array_map(fn (array $line): string => $line[2], array_filter($lines, fn (array $line): bool => $line[1] === __("accounts_export.label.{$label}", [], $locale))));

    expect($of('booking_alert_call'))->toHaveCount(1)
        ->and($of('booking_alert_call')[0])->toContain($says)
        ->and($of('booking_cancelled'))->toBe([])
        ->and($of('booking'))->toHaveCount(1)
        ->and($of('booking')[0])->toContain($state)->not->toContain($never);
})->with([
    'English' => ['en', 'The doctor tried to reach you after your alert, but the call did not take place. This is nobody\'s fault. If you still feel unwell, open "Book a consult" or "Emergency help" in the app.', 'did not take place', 'cancelled'],
    'Bangla' => ['bn', 'সতর্কবার্তার পরে ডাক্তার আপনার সাথে কথা বলার চেষ্টা করেছিলেন, কিন্তু কলটি হয়নি। এতে কারও দোষ নেই। এখনো খারাপ লাগলে অ্যাপে "ডাক্তারের সময় নিন" বা "জরুরি সাহায্য" খুলুন।', 'কলটি হয়নি', 'বাতিল'],
]);
