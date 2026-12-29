<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Prescriptions\Support\PrescriptionNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

// The number of a prescription (plan-WP-17 decision 1): letters of the setting, the year in Dhaka, and a counter that never begins again.

beforeEach(function (): void {
    $this->clock = RxFixtures::boot();
    $this->next = fn (string $at): string => app(PrescriptionNumber::class)->next(CarbonImmutable::parse($at));
});

it('takes the year of Dhaka, not of London, and counts on over the new year', function (): void {
    // Midnight in Dhaka is 18:00 the day before in UTC.
    $old = ($this->next)('2026-12-31T17:59:59Z');
    $new = ($this->next)('2026-12-31T18:00:00Z');

    expect($old)->toMatch('/\ARX-2026-\d{6}\z/')->and($new)->toMatch('/\ARX-2027-\d{6}\z/')
        ->and((int) substr($new, -6))->toBe((int) substr($old, -6) + 1);
});

it('does not cut a long number', function (): void {
    DB::statement("SELECT setval('prescription_number_seq', 999999)");

    expect(($this->next)('2027-01-05T06:00:00Z'))->toBe('RX-2027-1000000');
});

it('takes the letters of the setting, and RX for a value saved before prescriptions had letters', function (): void {
    foreach ([['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN'], ['receipt' => 'RCT', 'invoice' => 'INV', 'credit_note' => 'CRN', 'prescription' => 'DORX']] as $i => $letters) {
        DB::table('setting_definitions')->where('key', 'documents.number_prefix')->update(['default_value' => json_encode($letters)]);
        app(SettingsService::class)->forget(['documents.number_prefix']);
        expect(($this->next)('2027-01-05T06:00:00Z'))->toStartWith(['RX-', 'DORX-'][$i]);
    }
});
