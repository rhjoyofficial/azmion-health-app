<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Calls\Models\Recording;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/* The way from a booking into its call: on the page of the patient and on that of the doctor (plan-WP-16 decision 8). */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->patientSees = function (): ?string {
        OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);

        return OfficeFixtures::props("/app/people/{$this->scene->person->id}/bookings/{$this->scene->bookingId}")['own']['callUrl'];
    };
    $this->doctorSees = function (): ?string {
        OfficeFixtures::signIn($this->scene->doctorLogin, Surface::Console);

        return OfficeFixtures::props("/console/bookings/{$this->scene->bookingId}")['callUrl'];
    };
});

it('leads the patient and the doctor from the booking to its call', function (): void {
    expect(($this->patientSees)())->toBe("/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call")
        ->and(($this->doctorSees)())->toBe("/console/consults/{$this->scene->consultId}/work");
});

it('shows no way in to a doctor whose roles open no call, and the page of the call agrees', function (): void {
    // A supervisor is a doctor with one role more. Without the role of a doctor they lead a shift and hold no consult (spec/03).
    DB::table('user_roles')->where('user_id', $this->scene->doctorLogin->id)->whereIn('role_id', DB::table('roles')->whereIn('code', ['DOC', 'DUT'])->select('id'))->delete();
    expect(DB::table('user_roles')->where('user_id', $this->scene->doctorLogin->id)->count())->toBe(1);
    app(PermissionSet::class)->flush();

    expect(($this->doctorSees)())->toBeNull();
    $this->get("/console/consults/{$this->scene->consultId}/work")->assertForbidden();
});

it('shows a caregiver the way in only with the right to join calls, and says otherwise who can', function (): void {
    $sees = function (array $scopes): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn(BookingFixtures::caregiver($this->scene->person, $scopes), Surface::PatientWeb);
        $own = OfficeFixtures::props("/app/people/{$this->scene->person->id}/bookings/{$this->scene->bookingId}")['own'];

        return [$own['callUrl'], $own['callClosed']];
    };
    $call = "/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call";

    expect($sees(['bookings', 'consults']))->toBe([$call, null])
        ->and($sees(['bookings']))->toBe([null, __('booking_errors.call_not_yours')]);
    // No address without an open page, and no open page without an address.
    $this->get($call)->assertNotFound();

    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);
    expect($sees(['bookings']))->toBe([null, null]);
});

it('shows no way in when the consult was cancelled', function (): void {
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
});

it('gives no address for a time that is held and not paid', function (): void {
    [$patient, $person] = BookingFixtures::signedUp();
    $held = BookingFixtures::held($patient, $person->id, BookingFixtures::slot($this->scene->doctor->id, '2027-01-15 15:00'));

    expect(app(CallDoor::class)->forPatient($patient, $held->id, $person->id))->toBeNull()->and(app(CallDoor::class)->forDoctor($this->scene->doctorLogin, $held->id))->toBeNull();
});

it('shows no way in while calls are switched off', function (): void {
    MessageFixtures::setting('calls.enabled', false);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
});

it('leads from the booking to the recording, whoever may see it', function (): void {
    $sees = function (): array {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);
        $patient = OfficeFixtures::props("/app/people/{$this->scene->person->id}/bookings/{$this->scene->bookingId}")['own']['recordingUrl'];
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($this->scene->doctorLogin, Surface::Console);

        return [$patient, OfficeFixtures::props("/console/bookings/{$this->scene->bookingId}")['recordingUrl']];
    };
    $this->scene->talking(60);
    expect($sees())->toBe([null, null]);

    $recording = Recording::query()->where('consult_id', $this->scene->consultId)->first()
        ?? Recording::factory()->create(['consult_id' => $this->scene->consultId]);
    $recording->update(['status' => 'ready', 'patient_replay_until' => $this->scene->clock->now()->addDay()]);
    $both = ["/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/recording", "/console/consults/{$this->scene->consultId}/recording"];
    expect($sees())->toBe($both);

    // After the time the patient's side still finds the page, where they may ask for it.
    $recording->update(['patient_replay_until' => $this->scene->clock->now()->subDay()]);
    expect($sees())->toBe($both);
    $recording->update(['status' => 'deleted', 'deleted_at' => $this->scene->clock->now()]);
    expect($sees())->toBe([null, null]);
});
