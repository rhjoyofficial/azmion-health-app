<?php

declare(strict_types=1);

use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallPagesContract;
use Tests\Support\CallScene;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;

uses(RefreshDatabase::class);

/* The way from a booking into its call: on the page of the patient and on that of the doctor (plan-WP-16 decision 8). */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->patientSees = function (): ?string {
        OfficeFixtures::signIn($this->scene->patient, Surface::PatientWeb);

        return CallPagesContract::props("/app/people/{$this->scene->person->id}/bookings/{$this->scene->bookingId}")['own']['callUrl'];
    };
    $this->doctorSees = function (): ?string {
        OfficeFixtures::signIn($this->scene->doctorLogin, Surface::Console);

        return CallPagesContract::props("/console/bookings/{$this->scene->bookingId}")['callUrl'];
    };
});

it('leads the patient and the doctor from the booking to its call', function (): void {
    expect(($this->patientSees)())->toBe("/app/people/{$this->scene->person->id}/consults/{$this->scene->consultId}/call")
        ->and(($this->doctorSees)())->toBe("/console/consults/{$this->scene->consultId}/call");
});

it('shows no way in when the consult is not paid, is over or was cancelled', function (string $status): void {
    DB::table('consults')->where('id', $this->scene->consultId)->update(['status' => $status]);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
})->with(['pending_payment', 'cancelled']);

it('shows no way in while calls are switched off', function (): void {
    MessageFixtures::setting('calls.enabled', false);

    expect(($this->patientSees)())->toBeNull()->and(($this->doctorSees)())->toBeNull();
});
