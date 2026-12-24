<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Roster\SetDutyStatus;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\RosterFixtures;

/*
 * A doctor who loses the right to work goes off duty, and that is told like every other change of the switch (plan-WP-11
 * decisions 23 and 44): an audit row and DutyStatusChanged after the commit. The instant queue re-routes a waiting offer
 * by that event (WP-12).
 */

beforeEach(function (): void {
    $this->clock = RosterFixtures::boot();
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty', '2027-01-17');
    // Sunday 20:00 to Monday 04:00 in Dhaka; the registration ends at midnight.
    $this->shift = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Boss'), [$this->duty], '2027-01-17 20:00', '2027-01-18 04:00');
    $this->seat = RosterFixtures::seat($this->shift, $this->duty);
    $this->clock->set('2027-01-17 15:00:00');
    $this->lead = AccessFixtures::actor(['ML']);
    Event::fake([DutyStatusChanged::class]);
    $this->suspend = fn () => app(SetDoctorStatus::class)->handle($this->lead, $this->duty->id, 'suspend', 'Complaint in review', ReviewFixtures::version('doctors', $this->duty->id));
    $this->expire = function (): void {
        $this->clock->set('2027-01-17 18:05:00'); // 00:05 on the 18th in Dhaka
        app(ExpireCredentials::class)->handle($this->duty->id);
    };
});

function wp11r4_onDuty(DutyAvailability $as): void
{
    app(SetDutyStatus::class)->handle(RosterFixtures::login(test()->duty), DutyAvailability::Available);
    if ($as !== DutyAvailability::Available) {
        DB::table('duty_shift_members')->where('id', test()->seat->id)->update(['availability' => $as->value]);
    }
    Event::fake([DutyStatusChanged::class]);
}

it('tells the change of the switch once, with an audit row that names the cause', function (string $how, string $cause, DutyAvailability $was): void {
    wp11r4_onDuty($was);
    $before = count(AccessFixtures::audits('duty_status.changed'));
    ($this->{$how})();

    expect(DutyShiftMember::query()->findOrFail($this->seat->id)->availability)->toBe('off');
    Event::assertDispatchedTimes(DutyStatusChanged::class, 1);
    Event::assertDispatched(DutyStatusChanged::class, fn (DutyStatusChanged $e): bool => [$e->memberId, $e->from, $e->to] === [$this->seat->id, $was->value, 'off']);
    $rows = array_slice(AccessFixtures::audits('duty_status.changed'), $before);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->subject_id)->toBe($this->seat->id)
        ->and($rows[0]->reason)->toBe($cause);
})->with([
    'suspended' => ['suspend', 'suspended'],
    'the registration ended' => ['expire', 'expired'],
])->with([
    'on duty' => [DutyAvailability::Available],
    'with a patient' => [DutyAvailability::Busy],
    'on a break' => [DutyAvailability::Away],
]);

it('says nothing about a doctor who was off already', function (string $how): void {
    ($this->{$how})();

    Event::assertNotDispatched(DutyStatusChanged::class);
    expect(AccessFixtures::audits('duty_status.changed'))->toBe([]);
})->with(['suspend', 'expire']);

it('waits for the commit, and a change that is rolled back tells nobody', function (): void {
    wp11r4_onDuty(DutyAvailability::Available);
    $inside = null;
    try {
        DB::transaction(function () use (&$inside): void {
            ($this->suspend)();
            $inside = count(Event::dispatched(DutyStatusChanged::class));
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
        // The point of the test.
    }

    expect($inside)->toBe(0)
        ->and(DutyShiftMember::query()->findOrFail($this->seat->id)->availability)->toBe('available');
    Event::assertNotDispatched(DutyStatusChanged::class);
});
