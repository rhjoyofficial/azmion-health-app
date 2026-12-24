<?php

declare(strict_types=1);

use App\Modules\Doctors\Jobs\GenerateSlotsJob;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Actions\Fees\AnswerFeeOffer;
use App\Modules\Payments\Actions\Fees\ProposeFee;
use App\Modules\Payments\Actions\Fees\SetFee;
use App\Modules\Payments\Contracts\FeeLookup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\OfferTemplates;

/*
 * A booking made before a new price begins keeps the amount it was made with (plan-WP-11, Proof, FeeOfferTest: "a booking
 * stand-in created before that day keeps the old amount"; decision 27). CalendarFixtures::book() stands in for WP-12, which
 * asks FeeLookup at the instant of the booking and writes the amount down.
 */

it('keeps the amount of a booking when an agreed price or a new list price begins', function (bool $byOffer): void {
    $clock = AccessFixtures::boot();
    OfferTemplates::add();
    $admin = AccessFixtures::actor(['ADM']);
    $speciality = Speciality::factory()->create();
    $doctor = FeeFixtures::doctor(speciality: $speciality, login: FactorsFixtures::user(['DOC'], kind: 'doctor'));
    CalendarFixtures::registration($doctor->id, '2030-12-31');
    FeeFixtures::price($speciality->id, 500);
    CalendarFixtures::everyDay($doctor->id, '09:00', '10:00');
    GenerateSlotsJob::dispatchSync();
    $quote = fn (string $at) => app(FeeLookup::class)->for($doctor->id, $speciality->id, 'scheduled', 'video', CarbonImmutable::parse($at, 'UTC'));

    // Booked on 15 January for a time on 3 February, after the new price begins.
    $slot = CalendarFixtures::slotAt($doctor->id, '2027-02-03 09:00');
    $booking = CalendarFixtures::book($slot);
    $booked = ['created_at' => '2027-01-15 06:00:00+00', 'fee_taka' => $quote('2027-01-15 06:00:00')?->feeTaka];
    DB::table('bookings')->where('id', $booking)->update($booked);
    $promised = CalendarFixtures::promise($slot);

    if ($byOffer) {
        $offer = app(ProposeFee::class)->byAdmin($admin, $doctor->id, 'video', 800, '2027-02-01', null, 'Office reason');
        app(AnswerFeeOffer::class)->byDoctor($doctor->user, $offer->id, 'accept');
    } else {
        app(SetFee::class)->handle(actor: $admin, specialityId: $speciality->id, bookingKind: 'scheduled', mode: 'video', doctorId: null, feeTaka: 800, startsOn: '2027-02-01', reason: 'New list');
    }
    $clock->set(CarbonImmutable::parse('2027-02-01 19:00:00', 'UTC'));
    GenerateSlotsJob::dispatchSync();

    $row = DB::table('bookings')->where('id', $booking)->first(['fee_taka', 'created_at', 'status']);
    expect($row->fee_taka)->toBe(500)
        ->and($quote((string) $row->created_at)?->feeTaka)->toBe(500)
        ->and($quote('2027-02-01 19:00:00')?->feeTaka)->toBe(800)
        ->and($row->status)->toBe('confirmed')
        ->and(CalendarFixtures::promise($slot))->toBe($promised);
})->with(['an offer the doctor accepted' => true, 'a new price of the speciality' => false]);
