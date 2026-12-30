<?php

declare(strict_types=1);

use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Foundation\SignIn\Surface;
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

it('shows no way in when the consult was cancelled', function (): void {
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => 'cancelled']);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
});

it('gives no address for a time that is held and not paid', function (): void {
    [$patient, $person] = BookingFixtures::signedUp();
    $held = BookingFixtures::held($patient, $person->id, BookingFixtures::slot($this->scene->doctor->id, '2027-01-15 15:00'));

    expect(app(CallDoor::class)->forPatient($held->id, $person->id))->toBeNull()->and(app(CallDoor::class)->forDoctor($held->id))->toBeNull();
});

it('shows no way in while calls are switched off', function (): void {
    MessageFixtures::setting('calls.enabled', false);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
});
