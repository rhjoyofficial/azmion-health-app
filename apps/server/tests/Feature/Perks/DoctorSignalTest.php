<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Modules\Payments\Support\DoctorSignal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * What finance sees beside a withdrawal (plan-WP-14 decision 8): consults of 30 days of which our discounts paid half or more. Red from 5 of
 * them and a fifth of all. The numbers are a setting.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->doctor = CalendarFixtures::doctor();
    Perks::coupon(['value_taka' => 400, 'max_uses' => 5, 'max_uses_per_user' => 5]);
    /** Consults of 500 taka that are paid: these with the code, those without. */
    $this->consults = function (int $withCode, int $without, int $from = 17): void {
        for ($i = 0; $i < $withCode + $without; $i++) {
            $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot($this->doctor, sprintf('2027-01-%02d 09:00', $from + $i)));
            $i < $withCode ? Perks::paid($this->user, $booking->id, 100, 'WELCOME50') : Pay::paid($this->user, $booking->id);
        }
    };
    $this->signal = function (): ?array {
        app()->forgetScopedInstances();

        return app(DoctorSignal::class)->of([$this->doctor])[$this->doctor] ?? null;
    };
});

it('counts the consults that our discounts paid, their sum and who paid', function (): void {
    ($this->consults)(4, 1);
    expect(($this->signal)())->toBe(['consults' => 4, 'ofConsults' => 5, 'taka' => 1600, 'payers' => 1, 'days' => 30, 'isRed' => false]);
});

it('is red from the fifth one, and follows its setting', function (): void {
    ($this->consults)(5, 0);
    expect(($this->signal)()['isRed'])->toBeTrue();
    Pay::set('perks.doctor_signal', ['share_bp' => 5000, 'consults' => 6, 'all_bp' => 2000, 'days' => 30]);
    expect(($this->signal)()['isRed'])->toBeFalse();
    // 400 of 500 is 80 %: with a higher bar none of them counts.
    Pay::set('perks.doctor_signal', ['share_bp' => 8001, 'consults' => 5, 'all_bp' => 2000, 'days' => 30]);
    expect(($this->signal)())->toBeNull();
});

it('says nothing about a doctor whose patients paid themselves, and forgets after its days', function (): void {
    ($this->consults)(0, 2);
    expect(($this->signal)())->toBeNull();
    ($this->consults)(1, 0, 20);
    expect(($this->signal)()['consults'])->toBe(1);
    $this->clock->set('2027-03-20 06:00:00');
    expect(($this->signal)())->toBeNull();
});

it('takes exactly its four numbers', function (array $value): void {
    expect(fn () => Pay::set('perks.doctor_signal', $value))->toThrow(InvalidSettingValue::class);
})->with([
    'one more' => [['share_bp' => 5000, 'consults' => 5, 'all_bp' => 2000, 'days' => 30, 'more' => 1]],
    'one missing' => [['share_bp' => 5000, 'consults' => 5, 'all_bp' => 2000]],
    'no day' => [['share_bp' => 5000, 'consults' => 5, 'all_bp' => 2000, 'days' => 0]],
]);
