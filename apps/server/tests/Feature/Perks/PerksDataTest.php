<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Modules\Perks\DataRights\PerksSection;
use App\Modules\Perks\Models\Coupon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PerkFixtures as Perks;

uses(RefreshDatabase::class);

/*
 * The tokens and codes of a login in the copy of their data and at a deletion. A used code is a part of a money record, so it stays as long
 * as one: seven years and not the five of the perks (plan-WP-14, "Where the documents disagree").
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $booking = Pay::booked($this->user, $this->person->id, BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00'));
    Perks::coupon();
    Perks::tokens($this->user->id, 6000, '2027-02-01 00:00:00+00');
    Perks::paid($this->user, $booking->id, 430, 'WELCOME50', 20);
});

it('stands in the copy: tokens with what is left, the code with its sum, and no doctor', function (): void {
    $bundle = new ExportBundle;
    app(PerksSection::class)->export($this->person->id, $bundle);
    $lines = $bundle->sections()[PerksSection::KEY]['lines'];

    // The day of the use is written by the clock of the database, so it is left out here.
    expect(array_column($lines, 'label'))->toBe(['perk_tokens', 'perk_code'])
        ->and($lines[0]['parts'])->toContain('6000', '3600')->and(array_slice($lines[1]['parts'], 1))->toBe(['WELCOME50', '৳50']);
});

it('stays at a deletion as long as the money it belongs to, with the reason', function (): void {
    $run = new ErasureRun('data_rights', 'data_rights.deletion_request', 'request-id', (string) Str::uuid7(), $this->person->id);
    $report = app(PerksSection::class)->erase($this->person->id, new ErasureContext($run, $this->person->id, $this->user->id));
    $map = (new PersonDataMap)->rows();

    expect(array_map(static fn (array $line): string => "{$line['table']}: {$line['rows']} {$line['method']} ({$line['detail']})", $report->lines()))->toBe([
        'token_lots: 1 kept (part of the money records, retention.finance.years, plan-WP-13 decision 48)',
        'coupon_redemptions: 1 kept (part of the money records, retention.finance.years, plan-WP-13 decision 48)',
        'perk_credits: 0 kept (what a paid consult earns, retention.perks.years, plan-WP-14 decision 6)',
    ])->and($map['coupon_redemptions.user_id']['erase'])->toBe('keep_until_retention:retention.finance.years')
        ->and(Coupon::query()->sole()->code)->toBe('WELCOME50');
});
