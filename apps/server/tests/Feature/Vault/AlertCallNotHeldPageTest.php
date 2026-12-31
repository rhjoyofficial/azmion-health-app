<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Support\Facades\DB;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FakeCallServer;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-24 decision D24: the booking of a call after a dangerous value that did not take place ends as cancelled by the doctor. The patient's
 * side reads on its pages and in the copy of the data that the doctor tried to reach them, that nobody is to blame, and the way to a doctor
 * and to the emergency page; never that the doctor cancelled.
 */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    MessageFixtures::setting('calls.enabled', true);
    FakeCallServer::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
    app(AuditContext::class)->setActorRole('DUT');
    $this->actingAs($this->doctor);
    app(AcknowledgeAlert::class)->handle($this->doctor, $this->alert->id);
    app(CallAfterAlert::class)->handle($this->doctor, $this->alert->id);
    $this->booking = Booking::query()->where('critical_alert_id', $this->alert->id)->sole();
    $this->notReached = function (): void {
        app(WriteAlertOutcome::class)->handle($this->doctor, $this->alert->id, AlertOutcome::from('not_reached'), null);
        expect($this->booking->refresh()->status)->toBe('cancelled');
    };
    $this->page = function (string $address = ''): array {
        app()->forgetScopedInstances();
        PeopleFixtures::web($this->user);

        return PeopleFixtures::page("/app/people/{$this->person->id}/bookings{$address}")[1];
    };
});

afterEach(fn () => RightsFixtures::cleanFiles());

it('tells the patient on the page of the booking, with the way to a doctor and to the emergency page', function (): void {
    ($this->notReached)();
    $props = ($this->page)("/{$this->booking->id}");

    expect(BookingPagesContract::mismatchesFor('patient/booking/show', $props))->toBe([])
        ->and($props['own']['alertCallNotHeld'])->toBe(['emergencyUrl' => "/app/people/{$this->person->id}/emergency"])
        ->and($props['own']['cancelledBy'])->toBeNull()
        // To the list of the doctors: the doctor of an alert may have no times at all.
        ->and($props['own']['bookAgainUrl'])->toBe("/app/people/{$this->person->id}/book");
});

it('tells it in the list of the bookings', function (): void {
    ($this->notReached)();
    $props = ($this->page)('?tab=past');

    expect(BookingPagesContract::mismatchesFor('patient/booking/list', $props))->toBe([])
        ->and(array_column(array_column($props['bookings']['data'], 'own'), 'alertCallNotHeld'))->toBe([true]);
});

it('says nothing of it while the call waits, and nothing when the call was called off for another reason', function (): void {
    expect(($this->page)("/{$this->booking->id}")['own']['alertCallNotHeld'])->toBeNull();
    DB::transaction(fn () => app(CallBooking::class)->callOff($this->booking->id, 'consent_refused'));
    $own = ($this->page)("/{$this->booking->id}")['own'];

    expect($own['alertCallNotHeld'])->toBeNull()->and($own['cancelledBy'])->toBe(['who' => 'system', 'name' => null]);
});

it('tells it in the copy of the data, in the language of the person', function (string $locale, string $says, string $state, string $never): void {
    ($this->notReached)();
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
