<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Contracts\BookableCheck;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Payments\Contracts\FeeQuote;
use Carbon\CarbonImmutable;
use Tests\Support\AccessFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FakeFeeLookup;

/*
 * The small shared rules of the doctors module (plan-WP-11 decisions 8, 22, 27, 28, 47, 53; piece 1K-b): the number, the
 * name shown to others, may this doctor practise, a price, and the two checks between settings.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

describe('the BMDC number', function (): void {
    it('is kept trimmed and in upper case, and refused when it is no number', function (string $typed, ?string $kept): void {
        expect(BmdcNumber::tryFrom($typed)?->value)->toBe($kept);
    })->with([
        'as printed' => ['A-12345', 'A-12345'],
        'typed small, with spaces around' => ["  a12345\n", 'A12345'],
        'three characters' => ['123', '123'],
        'twenty characters' => [str_repeat('9', 20), str_repeat('9', 20)],
        'two characters' => ['12', null],
        'twenty-one characters' => [str_repeat('9', 21), null],
        'nothing' => ['   ', null],
        'dashes only' => ['---', null],
        'a space inside' => ['A 12345', null],
        'Bangla digits' => ['A-১২৩৪৫', 'A-12345'],
        'Bangla letters' => ['ক-১২৩৪৫', null],
        'a line break and more' => ["A-1\nB-2", null],
    ]);

    it('is compared exactly as the database compares it', function (string $typed): void {
        $number = BmdcNumber::tryFrom($typed);
        $doctor = Doctor::factory()->create(['bmdc_number' => 'SAMPLE-'.$number?->value]);

        expect('SAMPLE'.$number?->key())->toBe($doctor->fresh()?->bmdc_number_key);
    })->with(['A-12345', 'a12345', 'A--1-2-3']);
});

describe('the name shown to others', function (): void {
    it('is the title and the full name once the doctor was approved, the name alone before', function (string $status, string $name): void {
        $doctor = Doctor::factory()->create(['title' => 'Dr.', 'full_name' => 'Karim Uddin', 'status' => $status, 'is_bookable' => false]);

        expect(app(AccountDisplayName::class)->for($doctor->user))->toBe($name);
    })->with([
        'an applicant' => ['applied', 'Karim Uddin'],
        'rejected' => ['rejected', 'Karim Uddin'],
        'approved' => ['approved', 'Dr. Karim Uddin'],
        'suspended' => ['suspended', 'Dr. Karim Uddin'],
        'left' => ['left', 'Dr. Karim Uddin'],
    ]);
});

describe('may this doctor practise', function (): void {
    it('asks the status and the end of the registration', function (array $values, bool $may): void {
        $doctor = Doctor::factory()->create(['is_bookable' => false, ...$values]);

        expect(app(BookableCheck::class)->mayPractise($doctor->id))->toBe($may);
    })->with([
        'approved, registration runs' => [['credentials_valid_until' => '2030-12-31'], true],
        'hidden from patients' => [['credentials_valid_until' => '2030-12-31', 'is_hidden' => true], true],
        'suspended' => [['credentials_valid_until' => '2030-12-31', 'status' => 'suspended'], false],
        'an applicant' => [['credentials_valid_until' => '2030-12-31', 'status' => 'applied'], false],
        'no registration' => [['credentials_valid_until' => null], false],
    ]);

    it('counts the last day of a registration as a day in Dhaka', function (): void {
        $doctor = Doctor::factory()->create(['is_bookable' => false, 'credentials_valid_until' => '2027-01-15']);
        $check = app(BookableCheck::class);

        $this->clock->set(CarbonImmutable::parse('2027-01-15 17:59:59.999999', 'UTC'));
        expect($check->mayPractise($doctor->id))->toBeTrue();
        $this->clock->set(CarbonImmutable::parse('2027-01-15 18:00:00', 'UTC'));
        expect($check->mayPractise($doctor->id))->toBeFalse();
    });

    it('answers no for an unknown doctor', function (): void {
        expect(app(BookableCheck::class)->mayPractise('00000000-0000-7000-8000-000000000001'))->toBeFalse();
    });
});

describe('a price', function (): void {
    it('is whole taka with a share between nothing and all of it', function (int $taka, int $basisPoints, bool $good): void {
        $make = fn (): FeeQuote => new FeeQuote('f', $taka, $basisPoints);

        $good ? expect($make()->feeTaka)->toBe($taka) : expect($make)->toThrow(InvalidArgumentException::class);
    })->with([[0, 0, true], [600, 10000, true], [-1, 0, false], [600, -1, false], [600, 10001, false]]);

    it('comes from the fake as from the real reader: the own one first, then the speciality, else none', function (): void {
        $fees = (new FakeFeeLookup)->set('s1', 600)->set('s1', 900, doctorId: 'd1');
        $now = app(Clock::class)->now();

        expect($fees->for('d1', 's1', 'scheduled', 'video', $now)?->feeTaka)->toBe(900)
            ->and($fees->for('d2', 's1', 'scheduled', 'video', $now)?->feeTaka)->toBe(600)
            ->and($fees->for('d1', 's1', 'scheduled', 'audio', $now))->toBeNull();
    });
});

describe('the checks between two settings', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create());
        FactorsFixtures::allowSettings();
        $this->save = fn (string $key, int $value) => app(SettingsService::class)->set($key, $value, SettingScope::global(), 'test');
    });

    it('never leaves the smallest fee above the largest', function (): void {
        ($this->save)('payments.fee.max_taka', 1000);
        expect(fn () => ($this->save)('payments.fee.min_taka', 1001))->toThrow(InvalidSettingValue::class, 'above the largest fee (1000 taka)');
        ($this->save)('payments.fee.min_taka', 1000);
        expect(fn () => ($this->save)('payments.fee.max_taka', 999))->toThrow(InvalidSettingValue::class, 'smallest fee (1000 taka)')
            ->and(app(SettingsService::class)->fresh('payments.fee.max_taka'))->toBe(1000);
    });

    it('never lets patients book further ahead than free times are made', function (): void {
        expect(fn () => ($this->save)('booking.max_days_ahead', 31))->toThrow(InvalidSettingValue::class, 'made 30 days ahead while patients may book 31');
        ($this->save)('slots.generate_ahead_days', 40);
        ($this->save)('booking.max_days_ahead', 40);
        expect(fn () => ($this->save)('slots.generate_ahead_days', 39))->toThrow(InvalidSettingValue::class, 'patients may book 40')
            ->and(app(SettingsService::class)->fresh('slots.generate_ahead_days'))->toBe(40);
    });

    it('never makes a rejected doctor wait longer than the application is kept', function (): void {
        expect(fn () => ($this->save)('doctors.reapply_after_days', 181))->toThrow(InvalidSettingValue::class, 'wait 181 days while the application is erased after 180 days');
        ($this->save)('doctors.reapply_after_days', 180);
        expect(fn () => ($this->save)('retention.doctor_applications.rejected_days', 179))->toThrow(InvalidSettingValue::class, 'erased after 179 days')
            ->and(app(SettingsService::class)->fresh('retention.doctor_applications.rejected_days'))->toBe(180);
        // With a longer retention the wait may go to its own top.
        ($this->save)('retention.doctor_applications.rejected_days', 365);
        ($this->save)('doctors.reapply_after_days', 365);
        expect(app(SettingsService::class)->fresh('doctors.reapply_after_days'))->toBe(365);
    });
});
