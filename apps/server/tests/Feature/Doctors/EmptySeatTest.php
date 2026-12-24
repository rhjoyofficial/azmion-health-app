<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\ExpireCredentials;
use App\Modules\Doctors\Actions\Review\SetDoctorStatus;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Http\Support\DoctorDutyTab;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\SignIn\Surface;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\ReviewFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;

/*
 * A seat whose doctor cannot work is an empty seat (plan-WP-11 decisions 23, 40 and 42): the queue finds nobody there. So
 * operations get one notice when a published shift loses its last working duty doctor or its supervisor, whatever took them
 * away, and the pages of the staff count that seat as empty.
 */

const WP11R4_EMPTY = 'staff.duty_seat_empty';

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RosterFixtures::boot();
    (new NotificationTemplateSeeder)->run();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->lead = AccessFixtures::actor(['ML']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->status = fn (Doctor $doctor, string $action) => app(SetDoctorStatus::class)->handle($this->lead, $doctor->id, $action, 'Complaint in review', ReviewFixtures::version('doctors', $doctor->id));
    $this->told = fn (?User $user = null): int => AccessFixtures::notices($user ?? $this->ops, WP11R4_EMPTY);
    $this->off = fn (User $by, DutyShift $shift, Doctor $doctor) => app(RemoveShiftMember::class)->handle($by, $shift, RosterFixtures::seat($shift, $doctor), RosterFixtures::version($shift), 'Ill');
});

describe('the notice to operations', function (): void {
    it('comes once for one suspension, however many shifts are empty now, and names the first of them', function (): void {
        $admin = AccessFixtures::actor(['ADM']);
        $finance = AccessFixtures::actor(['FIN']);
        RosterFixtures::live($this->boss, [$this->duty], '2027-01-18 08:00', '2027-01-18 12:00');
        RosterFixtures::live($this->boss, [$this->duty]); // the 17th, 08:00
        ($this->status)($this->duty, 'suspend');

        expect(($this->told)())->toBe(1)
            ->and(($this->told)($admin))->toBe(1)
            ->and(($this->told)($finance))->toBe(0)
            ->and(DB::table('notifications')->where('template_key', WP11R4_EMPTY)->count())->toBe(2);
        $notice = Notification::query()->where('user_id', $this->ops->id)->where('template_key', WP11R4_EMPTY)->sole();
        expect("{$notice->title} {$notice->body_enc}")->toContain('17/01/2027')->not->toContain('18/01/2027')->not->toContain('Dr.')->not->toContain('Complaint');
    });

    it('comes when the last one who can work goes, not before', function (): void {
        RosterFixtures::live($this->boss, [$this->duty, $this->other]);
        ($this->status)($this->duty, 'suspend');
        expect(($this->told)())->toBe(0);
        ($this->status)($this->other, 'suspend');
        expect(($this->told)())->toBe(1);
    });

    it('comes for the supervisor too', function (): void {
        RosterFixtures::live($this->boss, [$this->duty]);
        ($this->status)($this->boss, 'suspend');

        expect(($this->told)())->toBe(1);
    });

    it('comes when a registration ends', function (): void {
        $ends = RosterFixtures::doctor(['DUT'], 'Ends', '2027-01-17');
        RosterFixtures::live($this->boss, [$ends], '2027-01-17 20:00', '2027-01-18 04:00');
        $this->clock->set('2027-01-17 18:05:00'); // 00:05 on the 18th in Dhaka
        app(ExpireCredentials::class)->handle($ends->id);

        expect(($this->told)())->toBe(1);
    });

    it('comes once when a doctor leaves for good', function (bool $hasHistory): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty]);
        if ($hasHistory) {
            DB::table('duty_status_events')->insert(['duty_shift_member_id' => RosterFixtures::seat($shift, $this->duty)->id, 'from_status' => 'off', 'to_status' => 'available', 'changed_at' => '2027-01-15 05:00:00+00']);
        }
        ($this->status)($this->duty, 'mark_left');

        expect(($this->told)())->toBe(1);
    })->with(['the seat goes' => false, 'the seat stays as evidence' => true]);

    it('does not come again for a seat that was empty already', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty, $this->other]);
        ($this->status)($this->duty, 'suspend');
        ($this->status)($this->other, 'suspend');
        ($this->off)(RosterFixtures::login($this->boss), $shift, $this->duty);
        ($this->status)($this->other, 'mark_left');

        expect(($this->told)())->toBe(1);
    });

    it('does not come for a shift nobody is waiting for', function (Closure $shift): void {
        $shift($this);
        ($this->status)($this->duty, 'suspend');

        expect(($this->told)())->toBe(0);
    })->with([
        'a draft' => [fn (object $t) => RosterFixtures::draft($t->boss, [$t->duty])],
        'cancelled' => [function (object $t): void {
            $shift = RosterFixtures::live($t->boss, [$t->duty]);
            DB::table('duty_shifts')->where('id', $shift->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 05:00:00+00', 'cancelled_by' => $t->ops->id]);
        }],
        'over, and the tick is late' => [fn (object $t) => RosterFixtures::live($t->boss, [$t->duty], '2027-01-15 08:00', '2027-01-15 11:00')],
        'no shift at all' => [fn (object $t) => null],
    ]);

    it('comes when a supervisor takes off the last duty doctor, and not when operations do it themselves', function (): void {
        $boss = RosterFixtures::login($this->boss);
        $shift = RosterFixtures::live($this->boss, [$this->duty, $this->other]);
        ($this->off)($boss, $shift, $this->duty);
        expect(($this->told)())->toBe(0);
        ($this->off)($boss, $shift, $this->other);
        expect(($this->told)())->toBe(1);

        ($this->off)($this->ops, $next = RosterFixtures::live($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 12:00'), $this->duty);
        expect($next->members()->count())->toBe(1)
            ->and(($this->told)())->toBe(1);
    });

    it('comes when the one who stays beside cannot work', function (): void {
        $shift = RosterFixtures::live($this->boss, [$this->duty, $this->other]);
        ($this->status)($this->other, 'suspend');
        ($this->off)(RosterFixtures::login($this->boss), $shift, $this->duty);

        expect(($this->told)())->toBe(1);
    });
});

describe('the pages of the staff', function (): void {
    /** @return array<string, string|null> name => why the doctor cannot work */
    function wp11r4_roster(): array
    {
        AccessFixtures::signIn(test()->ops);
        $props = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/roster?week=2027-01-11')->assertOk()->json('props');
        test()->flushHeaders();
        expect(DoctorsPagesContract::typeMismatches('RosterShift', $props['shifts'][0]))->toBe([]);

        return array_column($props['shifts'][0]['seats'], 'cannotWork', 'doctorName');
    }

    it('say on the roster who cannot work and why', function (Closure $change, string $why): void {
        RosterFixtures::live($this->boss, [$this->duty, $this->other]);
        expect(wp11r4_roster())->toEqual(['Dr. Boss' => null, 'Dr. Duty' => null, 'Dr. Other' => null]);
        $change($this->duty);

        expect(wp11r4_roster())->toEqual(['Dr. Boss' => null, 'Dr. Duty' => $why, 'Dr. Other' => null]);
    })->with([
        'suspended' => [fn (Doctor $d) => DB::table('doctors')->where('id', $d->id)->update(['status' => 'suspended', 'is_bookable' => false]), 'not_approved'],
        'the registration ends before the shift' => [fn (Doctor $d) => DB::table('doctor_credentials')->where('doctor_id', $d->id)->update(['expires_on' => '2027-01-16']), 'credentials_end'],
        'the sign-in is locked' => [fn (Doctor $d) => DB::table('users')->where('id', $d->user_id)->update(['status' => 'locked']), 'login_locked'],
    ]);

    it('never tell a supervisor why, nor that it is so', function (): void {
        RosterFixtures::live($this->boss, [$this->duty]);
        DB::table('doctors')->where('id', $this->duty->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        $user = RosterFixtures::login($this->boss);
        $this->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
        $page = $this->withHeaders(SettingsFixtures::inertia())->get('/console/shifts?week=2027-01-11')->assertOk();

        expect($page->json('props.supervised.0.seats'))->toHaveCount(2)
            ->and($page->getContent())->not->toContain('cannotWork')->not->toContain('not_approved');
    });

    it('say on the page of the doctor which coming shifts are left without one', function (): void {
        RosterFixtures::live($this->boss, [$this->duty]);
        RosterFixtures::live($this->boss, [$this->duty, $this->other], '2027-01-18 08:00', '2027-01-18 12:00');
        $rows = function (Doctor $doctor): array {
            $tab = app(DoctorDutyTab::class)->props($this->ops, $doctor->refresh());
            expect(DoctorsPagesContract::typeMismatches('DoctorDutyTab', $tab))->toBe([]);

            return array_map(fn (array $row): array => [$row['cannotWork'], $row['lacks']], $tab['shifts']);
        };
        expect($rows($this->duty))->toBe([[null, []], [null, []]]);

        DB::table('doctors')->where('id', $this->duty->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        expect($rows($this->duty))->toBe([['not_approved', ['duty_doctor']], ['not_approved', []]])
            ->and($rows($this->boss))->toBe([[null, ['duty_doctor']], [null, []]]);

        DB::table('doctors')->where('id', $this->boss->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        expect($rows($this->boss))->toBe([['not_approved', ['supervisor', 'duty_doctor']], ['not_approved', ['supervisor']]]);
    });
});
