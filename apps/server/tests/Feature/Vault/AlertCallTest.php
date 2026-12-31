<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Actions\NoShow\CheckNoShows;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Actions\Room\AskToken;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use App\Modules\Vault\Actions\Alerts\TakeOverAlert;
use App\Modules\Vault\Actions\Alerts\WriteAlertOutcome;
use App\Modules\Vault\Support\AlertOutcome;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AlertFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FakeCallServer;
use Tests\Support\FlowsFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;

/* plan-WP-19 decision 21: a doctor calls the patient of a dangerous value in the app, free, and gets no record by it before the patient says yes. */

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    MessageFixtures::setting('calls.enabled', true);
    $this->server = FakeCallServer::bind();
    [$this->user, $this->person] = PeopleFixtures::patient();
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
    // What it answered: 'ok', the code of the refusal, or 'not found'.
    $this->try = function (User $user, Closure $do): string {
        app()->forgetScopedInstances();
        app(AuditContext::class)->setActorRole('DUT');
        $this->actingAs($user);
        try {
            return AlertFixtures::refused($do) ?? 'ok';
        } catch (NotFoundHttpException) {
            return 'not found';
        } catch (BookingProblem|CallProblem $refused) {
            return $refused->problem;
        }
    };
    $this->take = fn (User $user): string => ($this->try)($user, fn () => app(AcknowledgeAlert::class)->handle($user, $this->alert->id));
    $this->call = fn (User $user): string => ($this->try)($user, function () use ($user): void {
        $this->consult = app(CallAfterAlert::class)->handle($user, $this->alert->id);
    });
    $this->write = fn (User $user, string $outcome): string => ($this->try)($user, fn () => app(WriteAlertOutcome::class)->handle($user, $this->alert->id, AlertOutcome::from($outcome), null));
    $this->calls = fn (): array => Booking::query()->where('critical_alert_id', $this->alert->id)->orderBy('id')->get()->all();
    $this->agree = function (): void {
        app()->forgetScopedInstances();
        app(GiveBookingConsent::class)->handle($this->user, $this->person->id, ($this->calls)()[0]->id, 1, 'en');
    };
    $this->talk = fn (Booking $booking) => DB::transaction(fn () => app(CallBooking::class)->begin($booking->id));
});

it('opens one free consult with the doctor who has the alert, and the second press finds the same one', function (): void {
    ($this->take)($this->doctor);
    expect(($this->call)($this->doctor))->toBe('ok');
    $first = $this->consult;
    expect(($this->call)($this->doctor))->toBe('ok')->and($this->consult)->toBe($first)->and(($this->calls)())->toHaveCount(1);

    $booking = ($this->calls)()[0];
    $doctorId = AlertFixtures::doctorId($this->doctor);
    $consult = DB::table('consults')->where('id', $first)->first();
    expect($booking->only(['kind', 'status', 'fee_taka', 'doctor_id', 'slot_id', 'person_id', 'booked_by_user_id', 'acting_for']))->toBe([
        'kind' => 'alert_followup', 'status' => 'confirmed', 'fee_taka' => 0, 'doctor_id' => $doctorId, 'slot_id' => null, 'person_id' => $this->person->id,
        'booked_by_user_id' => $this->doctor->id, 'acting_for' => false])
        ->and([$consult->booking_id, $consult->status, $consult->doctor_id, $consult->duty_shift_id, $consult->doctor_changed_at])
        ->toBe([$booking->id, 'waiting', $doctorId, $this->shift->id, null])
        ->and($this->alert->refresh()->followup_booking_id)->toBe($booking->id)
        ->and(DB::table('audit_logs')->where('action', 'vault.alert.called')->count())->toBe(1);
});

it('is for the doctor who has the alert, on duty, while it is open', function (): void {
    $second = AlertFixtures::also($this->shift);
    [$stranger] = PeopleFixtures::patient();
    expect(($this->call)($this->doctor))->toBe('409 acknowledge_first')->and(($this->call)($stranger))->toBe('not found');
    ($this->take)($this->doctor);
    expect(($this->call)($second))->toBe('409 alert_of_another_doctor');
    ($this->write)($this->doctor, 'contacted_patient');
    expect(($this->call)($this->doctor))->toBe('409 alert_finished')->and(($this->calls)())->toBe([]);
});

it('ends with the shift', function (): void {
    ($this->take)($this->doctor);
    AlertFixtures::endShift($this->shift);

    expect(($this->call)($this->doctor))->toBe('not found')->and(($this->calls)())->toBe([]);
});

it('is no consult of a doctor with the own side', function (): void {
    // The doctor's second login, with the same phone, has the care of the patient.
    $carer = BookingFixtures::caregiver($this->person, ['consults']);
    $this->doctor->forceFill(['phone_hash' => $carer->phone_hash, 'phone_enc' => $carer->phone_enc])->save();
    ($this->take)($this->doctor);

    expect(($this->call)($this->doctor))->toBe('own_doctor')->and(($this->calls)())->toBe([])->and($this->alert->refresh()->followup_booking_id)->toBeNull();
});

it('opens nothing of the record before the patient has said yes', function (): void {
    ($this->take)($this->doctor);
    ($this->call)($this->doctor);
    $booking = ($this->calls)()[0];
    $doctorId = AlertFixtures::doctorId($this->doctor);
    app()->forgetScopedInstances();
    expect(app(BookingAccess::class)->isTheirs($doctorId, $booking->id))->toBeTrue()
        ->and(app(BookingAccess::class)->doctorServesId($doctorId, $booking->id))->toBeFalse()
        ->and(app(BookingAccess::class)->doctorReadsPerson($doctorId, $this->person->id))->toBeFalse();

    $this->clock->advance('PT5S');
    ($this->agree)();
    app()->forgetScopedInstances();
    expect(app(BookingAccess::class)->doctorServesId($doctorId, $booking->id))->toBeTrue();
});

it('rings the patient, who says yes before they come in', function (): void {
    ($this->take)($this->doctor);
    ($this->call)($this->doctor);
    expect(($this->try)($this->doctor, fn () => app(StartCall::class)->handle($this->doctor, $this->consult)))->toBe('ok')
        ->and(DB::table('call_rings')->whereNull('ended_at')->count())->toBe(1);

    $enter = fn (): string => ($this->try)($this->user, fn () => app(AskToken::class)->handle($this->user, $this->consult));
    expect($enter())->toBe('consent_required');
    $this->clock->advance('PT5S');
    ($this->agree)();
    expect($enter())->toBe('ok');
});

it('ends a call that nobody took without a word to the patient, and the next press is a new one', function (): void {
    ($this->take)($this->doctor);
    ($this->call)($this->doctor);
    $told = DB::table('notifications')->count();
    ($this->write)($this->doctor, 'not_reached');
    [$first] = ($this->calls)();
    $new = DB::table('notifications')->orderByDesc('id')->limit(DB::table('notifications')->count() - $told)->pluck('template_key')->all();
    expect([$first->status, $first->refund_decided_at, DB::table('consults')->where('booking_id', $first->id)->value('status')])->toBe(['cancelled', null, 'cancelled'])
        ->and(array_filter($new, fn (string $key): bool => str_starts_with($key, 'booking.')))->toBe([]);

    expect(($this->call)($this->doctor))->toBe('ok')->and(array_column(($this->calls)(), 'status'))->toBe(['cancelled', 'confirmed'])
        ->and($this->alert->refresh()->followup_booking_id)->toBe(($this->calls)()[1]->id);
});

it('is no missed consult of the patient, however long it waits', function (): void {
    ($this->take)($this->doctor);
    ($this->call)($this->doctor);
    $this->clock->advance('PT3H');
    app()->forgetScopedInstances();
    app(CheckNoShows::class)->handle();

    expect(($this->calls)()[0]->status)->toBe('confirmed')->and(DB::table('no_show_records')->count())->toBe(0);
});

it('is "called in the app" only after the two have heard each other', function (): void {
    ($this->take)($this->doctor);
    expect(($this->write)($this->doctor, 'called_in_app'))->toBe('409 alert_call_not_held');
    ($this->call)($this->doctor);
    expect(($this->write)($this->doctor, 'called_in_app'))->toBe('409 alert_call_not_held');
    ($this->talk)(($this->calls)()[0]);

    expect(($this->write)($this->doctor, 'called_in_app'))->toBe('ok')->and($this->alert->refresh()->outcome)->toBe('called_in_app')
        ->and(($this->calls)()[0]->status)->toBe('in_call');
});

it('goes to the doctor who takes the alert over, unless the first one has talked', function (bool $talked): void {
    ($this->take)($this->doctor);
    ($this->call)($this->doctor);
    if ($talked) {
        ($this->talk)(($this->calls)()[0]);
    }
    $this->alert->refresh()->update(['escalated_at' => now(), 'escalation' => 'no_outcome']);
    $second = AlertFixtures::also($this->shift);
    expect(($this->try)($second, fn () => app(TakeOverAlert::class)->handle($second, $this->alert->id, AlertFixtures::doctorId($this->doctor))))->toBe('ok');

    expect(($this->call)($second))->toBe($talked ? '409 alert_call_held' : 'ok')
        ->and(array_column(($this->calls)(), 'status'))->toBe($talked ? ['in_call'] : ['cancelled', 'confirmed']);
})->with(['not yet' => false, 'they have' => true]);

it('stands on the page of the doctor who has it, and leads to the work on the consult', function (): void {
    $url = "/console/critical-alerts/{$this->alert->id}";
    $props = fn (User $who): array => json_decode((string) json_encode(ShareFixtures::console($who, $url)->assertOk()->viewData('page')), true)['props'];
    expect($props($this->doctor)['callUrl'])->toBeNull();
    ($this->take)($this->doctor);
    $second = AlertFixtures::also($this->shift);
    expect($props($this->doctor)['callUrl'])->toBe("{$url}/call")->and($props($second)['callUrl'])->toBeNull();

    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    $answer = $this->actingAs($this->doctor)->withSession(FlowsFixtures::webSession($this->doctor, Surface::Console))
        ->post("{$url}/call", [], ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url($url)]);
    $consult = DB::table('consults')->where('booking_id', ($this->calls)()[0]->id)->value('id');
    $answer->assertStatus(303)->assertRedirect("/console/consults/{$consult}/work");
    ShareFixtures::console($this->doctor, "/console/consults/{$consult}/work")->assertOk();
});
