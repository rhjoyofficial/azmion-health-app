<?php

declare(strict_types=1);

use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Seven pots, each with its own ceiling per Dhaka day (plan-WP-15 decision 6): the parts are taken by one statement, one pot never
 * takes from another, and the codes of staff only alarm.
 */

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    // 12:00 in Dhaka.
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->pots = app(Pots::class);
});

/** @param array<string, int> $over */
function potCeilings(array $over): void
{
    $parts = ['code_staff' => 300, 'code_known' => 2000, 'code_new' => 700, 'critical' => 200, 'urgent' => 500, 'night_alarm' => 100, 'normal' => 2000];
    DB::table('setting_definitions')->where('key', 'sms.daily_parts')->update(['default_value' => json_encode($over + $parts)]);
    app(SettingsService::class)->forget(['sms.daily_parts']);
}

function potRow(string $pot, string $day = '2027-01-15'): ?object
{
    return DB::table('sms_day_pots')->where('day', $day)->where('pot', $pot)->first(['parts', 'messages', 'refused']);
}

it('gives the parts of the day and not one more', function (): void {
    potCeilings(['normal' => 5]);

    expect($this->pots->take(Pot::Normal, 2))->toBeTrue()
        ->and($this->pots->take(Pot::Normal, 2))->toBeTrue()
        // One part is left: a message of two does not go, a message of one does.
        ->and($this->pots->take(Pot::Normal, 2))->toBeFalse()
        ->and($this->pots->take(Pot::Normal, 1))->toBeTrue()
        ->and($this->pots->take(Pot::Normal, 1))->toBeFalse()
        ->and(potRow('normal'))->toEqual((object) ['parts' => 5, 'messages' => 3, 'refused' => 2]);
});

it('refuses the first message of a day that is larger than the pot, and remembers that', function (): void {
    potCeilings(['normal' => 1]);

    expect($this->pots->take(Pot::Normal, 2))->toBeFalse()
        ->and(potRow('normal'))->toEqual((object) ['parts' => 0, 'messages' => 0, 'refused' => 1]);
});

it('never takes from another pot', function (): void {
    potCeilings(['normal' => 1, 'urgent' => 1]);
    $this->pots->take(Pot::Normal, 1);
    $this->pots->take(Pot::Urgent, 1);

    expect($this->pots->take(Pot::Normal, 1))->toBeFalse()->and($this->pots->take(Pot::Urgent, 1))->toBeFalse();
    foreach ([Pot::CodeStaff, Pot::CodeKnown, Pot::CodeNew, Pot::Critical, Pot::NightAlarm] as $other) {
        expect($this->pots->take($other, 1))->toBeTrue($other->value);
    }
});

it('begins again at midnight in Dhaka, not at midnight of London', function (): void {
    potCeilings(['normal' => 1]);
    $this->clock->set('2027-01-15 17:59:59');
    $this->pots->take(Pot::Normal, 1);
    expect($this->pots->take(Pot::Normal, 1))->toBeFalse();

    $this->clock->set('2027-01-15 18:00:00');
    expect($this->pots->take(Pot::Normal, 1))->toBeTrue()
        ->and(potRow('normal', '2027-01-16')?->parts)->toBe(1);
});

it('never refuses a code for staff, and counts what goes over', function (): void {
    potCeilings(['code_staff' => 1]);

    expect($this->pots->take(Pot::CodeStaff, 1))->toBeTrue()
        ->and($this->pots->take(Pot::CodeStaff, 2))->toBeTrue()
        ->and(potRow('code_staff'))->toEqual((object) ['parts' => 3, 'messages' => 2, 'refused' => 0]);
});

it('lets a message through that is counted and not refused', function (): void {
    potCeilings(['urgent' => 1]);
    $this->pots->take(Pot::Urgent, 1);

    expect($this->pots->take(Pot::Urgent, 1, mayExceed: true))->toBeTrue()
        ->and(potRow('urgent')?->parts)->toBe(2)
        ->and($this->pots->take(Pot::Urgent, 1))->toBeFalse();
});

it('says when a pot is at 80 percent, also when it is over', function (): void {
    potCeilings(['code_new' => 10]);
    expect($this->pots->isNearlyFull(Pot::CodeNew))->toBeFalse();
    $this->pots->take(Pot::CodeNew, 7);
    expect($this->pots->isNearlyFull(Pot::CodeNew))->toBeFalse();
    $this->pots->take(Pot::CodeNew, 1);
    expect($this->pots->isNearlyFull(Pot::CodeNew))->toBeTrue()->and($this->pots->isNearlyFull(Pot::CodeKnown))->toBeFalse();
    $this->pots->take(Pot::CodeNew, 5);

    expect($this->pots->today()['code_new'])->toBe(['parts' => 8, 'messages' => 2, 'refused' => 1, 'ceiling' => 10]);
});
