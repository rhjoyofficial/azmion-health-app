<?php

declare(strict_types=1);

use App\Modules\Payments\Models\DoctorFeeOffer;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FeeFixtures;
use Tests\Support\JourneyFixtures as Journey;

/*
 * A talk about a fee until a patient sees the new price (plan-WP-11 decisions 26 to 30): offered, countered, accepted, and
 * live from its day and not a minute before. The free times stay what they were.
 */

beforeEach(function (): void {
    $this->clock = Journey::boot();
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    $this->ops = AccessFixtures::staff(['OPS'], 'Planner One');
    $this->doctor = Journey::doctor('Dear Doctor');
    Journey::savePlan($this->doctor, Journey::everyDay('18:00', '19:00'));
});

/** The fees tab, as the admin has it open. @return array<string, mixed> */
function wp11js_fees(): array
{
    Journey::asStaff(test()->admin);

    return Journey::open('/admin/doctors/'.test()->doctor->id.'?tab=fees', 'admin/doctors/show')['fees'];
}

/** @return array<string, mixed> */
function wp11js_offers(): array
{
    Journey::asDoctor(test()->doctor);

    return Journey::open('/console/fee-offers', 'console/fee-offers/index');
}

it('talks about a fee until both agree, and the public pays it from its day', function (): void {
    $free = CalendarFixtures::starts($this->doctor->id);
    $page = wp11js_offers();
    expect([$page['canAccept'], $page['threads']])->toBe([true, []]);
    Journey::press('POST', $page['actions']['propose'], ['mode' => 'video', 'fee_taka' => 800, 'note' => 'Ten years of work']);
    Journey::refused('offer_open', 'POST', $page['actions']['propose'], ['mode' => 'video', 'fee_taka' => 850]);
    expect(Journey::told($this->admin))->toBe(['staff.fee_offer_waiting'])
        ->and(Journey::told($this->ops))->toBe([]);

    $tab = wp11js_fees();
    expect($tab['threads'][0]['steps'][0])->toMatchArray(['madeBy' => 'doctor', 'feeTaka' => 800, 'note' => 'Ten years of work', 'status' => 'open'])
        ->and($tab['actions']['makeOffer'])->toBeNull();
    $first = $tab['actions']['answerOffer']['url'];
    Journey::press('POST', $first, ['answer' => 'counter', 'fee_taka' => 700, 'applies_from' => '2027-02-01', 'reason' => 'Within the budget']);
    Journey::refused('offer_already_answered', 'POST', $first, ['answer' => 'accept', 'applies_from' => '2027-02-01', 'reason' => 'Second window']);

    $page = wp11js_offers();
    expect(array_column($page['threads'][0]['steps'], 'status'))->toBe(['countered', 'open'])
        ->and($page['threads'][0]['steps'][1])->toMatchArray(['madeBy' => 'admin', 'feeTaka' => 700, 'appliesFrom' => '2027-02-01'])
        // Why the office said so is for the office.
        ->and(json_encode($page))->not->toContain('Within the budget')->not->toContain('Admin One')
        ->and(Journey::told($this->doctor))->toBe(['doctor.fee_offer_countered']);
    Journey::press('POST', $page['actions']['answer'], ['answer' => 'accept']);
    Journey::refused('offer_already_answered', 'POST', $page['actions']['answer'], ['answer' => 'accept']);
    Journey::refused('offer_already_answered', 'POST', $page['actions']['answer'], ['answer' => 'decline']);
    expect(DoctorFeeOffer::query()->where('status', 'open')->count())->toBe(0)
        ->and(Journey::told($this->admin))->toBe(['staff.fee_offer_waiting', 'staff.fee_offer_waiting']);

    // Agreed and not yet in force; one chain without a gap.
    $row = collect(wp11js_fees()['specialities'])->firstWhere('isPrimary', true)['ownFees'];
    expect($row)->toHaveCount(1)->and([$row[0]['feeTaka'], $row[0]['mode'], $row[0]['isFuture'], $row[0]['withdraw'] !== null])->toBe([700, 'video', true, true])
        ->and(FeeFixtures::isUnbroken(FeeFixtures::chain(CalendarFixtures::primary($this->doctor->id), $this->doctor->id)))->toBeTrue()
        ->and(Journey::publicFees($this->doctor))->toBe(['video' => 500, 'audio' => 500]);

    Journey::at('2027-01-31 23:59');
    expect(Journey::publicFees($this->doctor)['video'])->toBe(500);
    Journey::at('2027-02-01 00:00');
    expect(Journey::publicFees($this->doctor))->toBe(['video' => 700, 'audio' => 500])
        ->and(Journey::card($this->doctor)['fee_from_taka'])->toBe(500)
        ->and(collect(wp11js_fees()['specialities'])->firstWhere('isPrimary', true)['ownFees'][0]['withdraw'])->toBeNull();

    // A price moves no free time.
    expect(array_values(array_diff($free, CalendarFixtures::starts($this->doctor->id))))->toBe([]);
    Journey::keepsPrivate('Ten years of work', '1700999888');
});

it('keeps the price of today when the agreed one is withdrawn before its day', function (): void {
    // Far ahead: the database lets only a price go that has not begun, and it asks its own clock.
    $tab = wp11js_fees();
    Journey::press('POST', $tab['actions']['makeOffer']['url'], ['mode' => 'audio', 'fee_taka' => 650, 'applies_from' => '2028-01-10', 'note' => 'We like your work', 'reason' => 'Yearly talk']);
    Journey::press('POST', wp11js_offers()['actions']['answer'], ['answer' => 'accept']);
    $fee = collect(wp11js_fees()['specialities'])->firstWhere('isPrimary', true)['ownFees'][0];
    Journey::press('DELETE', $fee['withdraw']['url'], ['reason' => 'Typed the wrong month']);

    $page = wp11js_offers();
    expect($page['threads'][0]['steps'][0]['feeWithdrawnAt'])->not->toBeNull()
        ->and($page['actions']['propose'])->not->toBeNull()
        ->and(json_encode($page))->not->toContain('Typed the wrong month')
        ->and(Journey::told($this->doctor))->toBe(['doctor.fee_offer_made', 'doctor.fee_future_withdrawn']);
    Journey::at('2028-01-10 00:01');
    expect(Journey::publicFees($this->doctor))->toBe(['video' => 500, 'audio' => 500]);
});
