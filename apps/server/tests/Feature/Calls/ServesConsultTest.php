<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Calls\Contracts\ServesConsult;
use App\Modules\Calls\Support\DoctorOfConsult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CallScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;

uses(RefreshDatabase::class);

/*
 * Is this login the doctor of this consult now (plan-WP-12 decision 43)? One rule for "reads the person" and "serves the consult":
 * the class behind ConsultAccessResolver answers both.
 */

function w12c_serves(User $user, string $consultId): bool
{
    app()->forgetScopedInstances();

    return app(ServesConsult::class)->serves($user->refresh(), $consultId);
}

it('says yes to the doctor of the consult, and no to everybody else and about every other consult', function (): void {
    $scene = CallScene::booked();
    $other = $scene->another();

    expect(app(ServesConsult::class))->toBeInstanceOf(DoctorOfConsult::class)
        ->and(w12c_serves($scene->doctorLogin, $scene->consultId))->toBeTrue()
        ->and(w12c_serves($scene->doctorLogin, $other->consultId))->toBeFalse()
        ->and(w12c_serves($other->doctorLogin, $scene->consultId))->toBeFalse()
        ->and(w12c_serves($scene->patient, $scene->consultId))->toBeFalse()
        ->and(w12c_serves(OfficeFixtures::office(), $scene->consultId))->toBeFalse()
        ->and(w12c_serves($scene->doctorLogin, (string) Str::uuid7()))->toBeFalse()
        ->and(w12c_serves($scene->doctorLogin, 'no id'))->toBeFalse();
});

it('asks about this consult, not about another one of the two', function (): void {
    $scene = CallScene::booked();
    DB::table('bookings')->where('id', $scene->bookingId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'patient']);

    expect(w12c_serves($scene->doctorLogin, $scene->consultId))->toBeFalse();
});

it('goes to the new doctor with a pass, once the patient has agreed to them', function (): void {
    $scene = CallScene::booked();
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $scene->passTo($next);
    expect(w12c_serves($scene->doctorLogin, $scene->consultId))->toBeFalse()->and(w12c_serves(RosterFixtures::login($next), $scene->consultId))->toBeFalse();

    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    expect(w12c_serves(RosterFixtures::login($next), $scene->consultId))->toBeTrue()->and(w12c_serves($scene->doctorLogin, $scene->consultId))->toBeFalse();
});
