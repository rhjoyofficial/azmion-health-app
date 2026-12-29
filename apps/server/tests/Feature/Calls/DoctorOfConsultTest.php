<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Support\DoctorOfConsult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * RL-01: a doctor reads a person through a consult of theirs, and through nothing else. The question every policy asks
 * (Core\Auth\BasePolicy) is answered by the bookings of this doctor (plan-WP-16, carried over from plans 12 and 18).
 */

function call16_reads(CallScene $scene, ?string $personId = null): bool
{
    app()->forgetScopedInstances();

    return app(ConsultAccessResolver::class)->hasConsultWith($scene->doctorLogin->refresh(), $personId ?? $scene->person->id);
}

it('is bound, and says yes to the doctor of a paid consult', function (): void {
    $scene = CallScene::booked();

    expect(app(ConsultAccessResolver::class))->toBeInstanceOf(DoctorOfConsult::class)->and(call16_reads($scene))->toBeTrue();
});

it('says no about anybody else, and to anybody else', function (): void {
    $scene = CallScene::booked();
    $other = $scene->another();
    $ask = app(ConsultAccessResolver::class);

    expect(call16_reads($scene, $other->person->id))->toBeFalse()
        ->and($ask->hasConsultWith($other->doctorLogin, $scene->person->id))->toBeFalse()
        ->and($ask->hasConsultWith(PeopleFixtures::patient()[0], $scene->person->id))->toBeFalse()
        ->and($ask->hasConsultWith(OfficeFixtures::office(), $scene->person->id))->toBeFalse();
});

it('says no when the consult was called off, and to a doctor who may not practise', function (): void {
    $scene = CallScene::booked();
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'patient']);
    expect(call16_reads($scene))->toBeFalse();
    $second = $scene->another();
    DB::table('doctors')->where('id', $second->doctor->id)->update(['is_bookable' => false, 'status' => 'suspended']);

    expect(call16_reads($second))->toBeFalse();
});

it('says no to the next doctor until the patient has said yes to them (plan-WP-19 decision 16)', function (): void {
    $scene = CallScene::booked();
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    DB::table('slots')->where('booking_id', $scene->bookingId)->update(['doctor_id' => $next->id]);
    DB::table('bookings')->where('id', $scene->bookingId)->update(['doctor_id' => $next->id]);
    DB::table('consults')->where('id', $scene->consultId)->update(['doctor_id' => $next->id, 'consent_record_id' => null]);
    $login = RosterFixtures::login($next);
    app()->forgetScopedInstances();
    expect(app(ConsultAccessResolver::class)->hasConsultWith($login, $scene->person->id))->toBeFalse()->and(call16_reads($scene))->toBeFalse();

    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    app()->forgetScopedInstances();
    expect(app(ConsultAccessResolver::class)->hasConsultWith($login, $scene->person->id))->toBeTrue();
});
