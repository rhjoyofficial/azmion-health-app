<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Actions\Room\StartCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Foundation\SignIn\Surface;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\CallScene;
use Tests\Support\DoctorOutFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PassMoneyStandIn;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/*
 * A doctor who takes over a consult that waits (plan-WP-19 decision 16) reads and writes no prescription before the patient has said yes to
 * them. RxAccess asks for a call that has begun, and no call begins without that yes: this holds the two together.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->scene = CallScene::booked();
    PassMoneyStandIn::bind();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    DoctorOutFixtures::works($this->scene->doctor->id);
    $second = DoctorOutFixtures::colleague($this->scene->doctor->id, 500, CallScene::AT);
    DoctorConsentRecord::factory()->create(['doctor_id' => $second]);
    $this->second = DoctorOutFixtures::login($second);
    DoctorOutFixtures::pass($this->scene->doctorLogin, $this->scene->bookingRow(), $second, 500, at: CallScene::AT);
    // A yes that is not later than the pass does not count.
    $this->scene->clock->advance('1 second');
    expect($this->scene->consultRow()->only(['doctor_id', 'status']))->toBe(['doctor_id' => $second, 'status' => 'waiting']);

    $this->address = "/console/consults/{$this->scene->consultId}/prescription";
    $this->as = function (User $doctor): void {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($doctor, Surface::Console);
    };
    $this->start = function (): void {
        app()->forgetScopedInstances();
        app(StartCall::class)->handle($this->second, $this->scene->consultId);
    };
});

it('opens nothing and saves nothing for the second doctor before the yes, and their call does not begin', function (): void {
    $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $this->scene->enter($this->second);
    expect($this->start)->toThrow(CallProblem::class, 'consent_due');
    $this->scene->run(60);

    ($this->as)($this->second);
    $this->getJson($this->address)->assertNotFound();
    RxFixtures::save($this->scene->consultRow(), [RxFixtures::lineInput()])->assertNotFound();
    RxFixtures::post("/console/consults/{$this->scene->consultId}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertNotFound();

    expect($this->scene->consultRow()->status)->toBe('waiting')->and(DB::table('prescriptions')->count())->toBe(0);
});

it('opens for the second doctor once the patient has said yes and the call has begun, and not for the first one', function (): void {
    app(GiveBookingConsent::class)->handle($this->scene->patient, $this->scene->person->id, $this->scene->bookingId, 1, 'en');
    ($this->as)($this->second);
    $this->getJson($this->address)->assertNotFound();

    $this->scene->clock->set(CalendarFixtures::at(CallScene::AT));
    $this->scene->enter($this->second);
    $this->scene->enter($this->scene->patient);
    $this->scene->run(15);
    ($this->start)();
    $this->scene->run(15);
    expect($this->scene->consultRow()->status)->toBe('in_progress');

    ($this->as)($this->second);
    $this->getJson($this->address)->assertOk();
    RxFixtures::save($this->scene->consultRow(), [RxFixtures::lineInput()])->assertOk();
    ($this->as)($this->scene->doctorLogin);
    $this->getJson($this->address)->assertNotFound();
});
