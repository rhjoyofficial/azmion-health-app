<?php

declare(strict_types=1);

use App\Core\Http\StaleWrite;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\AddShiftMember;
use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Roster\Swap\AnswerShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\DecideShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\RequestShiftSwap;
use App\Modules\Doctors\Actions\Roster\Swap\WithdrawShiftSwap;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Enums\SwapKind;
use App\Modules\Doctors\Events\DutyMemberReplaced;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SwapFixtures;

/*
 * A doctor hands a seat to a colleague or gives it up (plan-WP-11 decision 45; Joy, CR-32: a seat given up always needs a
 * replacement). The shift is on 17 January 2027, 8 am to 12 noon in Dhaka; now is two days before.
 */

beforeEach(function (): void {
    $this->clock = SwapFixtures::boot();
    $this->ops = AccessFixtures::actor(['OPS']);
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
});

/** @return list<string> the doctors in the seats of a shift, the supervisor first */
function wp11e2_seats(DutyShift $shift): array
{
    return DB::table('duty_shift_members')->where('duty_shift_id', $shift->id)->whereNull('checked_out_at')->orderByDesc('role')->orderBy('id')->pluck('doctor_id')->all();
}

/** @return array{string, int} */
function wp11e2_refused(Closure $call): array
{
    return array_slice(RosterFixtures::refused($call), 0, 2);
}

/** The status a Policy refuses with: 404 for a row one has no part in, 403 for the rest. */
function wp11e2_denied(Closure $call): int
{
    try {
        $call();
    } catch (AuthorizationException $e) {
        return $e->status() ?? 403;
    }

    throw new RuntimeException('nothing was refused');
}

function wp11e2_now(string $moment): void
{
    test()->clock->set(CarbonImmutable::parse($moment, 'UTC'));
}

describe('asking', function (): void {
    it('asks a named colleague and tells only that colleague, with the time and nothing else', function (): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other, '  My exam  ');

        expect($request->only(['kind', 'note', 'to_doctor_id', 'colleague_answer', 'status', 'requested_by']))->toBe([
            'kind' => 'swap', 'note' => 'My exam', 'to_doctor_id' => $this->other->id, 'colleague_answer' => 'waiting', 'status' => 'open', 'requested_by' => $this->duty->user_id,
        ])
            ->and($request->duty_shift_member_id)->toBe(RosterFixtures::seat($this->shift, $this->duty)?->id)
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_swap_asked'))->toBe(1)
            ->and(Crypt::decryptString((string) DB::table('notifications')->where('template_key', 'doctor.shift_swap_asked')->value('body_enc')))->toContain('17/01/2027')->toContain('8:00 am')->not->toContain('Duty')->not->toContain('My exam')
            // Nothing can be decided before the colleague answers.
            ->and(DB::table('notifications')->where('template_key', 'staff.shift_swap_waiting')->count())->toBe(0)
            ->and(AccessFixtures::audits('duty_swap.requested'))->toHaveCount(1)
            ->and(AccessFixtures::audits('duty_swap.requested')[0]->after)->not->toContain('My exam');
    });

    it('gives a seat up with nobody named, and tells those who may decide: operations and the supervisor', function (): void {
        $finance = AccessFixtures::staff(['FIN']);
        $request = SwapFixtures::ask($this->shift, $this->duty);

        expect([$request->kind, $request->to_doctor_id, $request->colleague_answer])->toBe(['give_up', null, null])
            ->and(AccessFixtures::notices($this->ops, 'staff.shift_swap_waiting'))->toBe(1)
            ->and(RosterFixtures::notices($this->boss, 'staff.shift_swap_waiting'))->toBe(1)
            ->and(RosterFixtures::notices($this->duty, 'staff.shift_swap_waiting'))->toBe(0)
            ->and(AccessFixtures::notices($finance, 'staff.shift_swap_waiting'))->toBe(0);
    });

    it('may name a colleague for a seat that is given up; a supervisor who asks is not told to decide', function (): void {
        $second = RosterFixtures::doctor(['SUP'], 'Second');
        $request = app(RequestShiftSwap::class)->handle(RosterFixtures::login($this->boss), $this->shift, SwapKind::GiveUp, $second->id, null);
        SwapFixtures::answer($request, $second);

        expect([$request->kind, $request->colleague_answer])->toBe(['give_up', 'waiting'])
            ->and(RosterFixtures::notices($this->boss, 'staff.shift_swap_waiting'))->toBe(0)
            ->and(AccessFixtures::notices($this->ops, 'staff.shift_swap_waiting'))->toBe(1);
    });

    it('is only for the own seat of a published shift', function (): void {
        $draft = RosterFixtures::draft($this->boss, [$this->duty], '2027-01-18 08:00', '2027-01-18 12:00');
        $ask = fn (Doctor $by, DutyShift $shift) => fn () => SwapFixtures::ask($shift, $by);

        expect(wp11e2_denied($ask($this->other, $this->shift)))->toBe(404)
            ->and(wp11e2_denied($ask($this->duty, $draft)))->toBe(404)
            ->and(DutyShiftSwapRequest::query()->count())->toBe(0);
    });

    it('needs a colleague for a swap', function (): void {
        $ask = fn () => app(RequestShiftSwap::class)->handle(RosterFixtures::login($this->duty), $this->shift, SwapKind::Swap, null, null);

        expect(wp11e2_refused($ask))->toBe(['colleague_needed', 422]);
    });

    it('has one open request per seat', function (): void {
        $first = SwapFixtures::ask($this->shift, $this->duty);
        expect(wp11e2_refused(fn () => SwapFixtures::ask($this->shift, $this->duty, $this->other)))->toBe(['swap_open', 409]);

        app(WithdrawShiftSwap::class)->handle(RosterFixtures::login($this->duty), $first);
        expect(SwapFixtures::ask($this->shift, $this->duty, $this->other)->status)->toBe('open');
    });

    it('ends at the start by the clock, with the tick stopped, and for a cancelled shift', function (): void {
        wp11e2_now('2027-01-17 02:00:00');
        expect(wp11e2_refused(fn () => SwapFixtures::ask($this->shift, $this->duty)))->toBe(['shift_started', 409])
            ->and($this->shift->refresh()->status)->toBe('planned');

        wp11e2_now('2027-01-15 06:00:00');
        DB::table('duty_shifts')->where('id', $this->shift->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 05:00:00+00', 'cancelled_by' => $this->ops->id]);
        expect(wp11e2_refused(fn () => SwapFixtures::ask($this->shift, $this->duty)))->toBe(['shift_cancelled', 409]);
    });

    it('gives one answer about a colleague who cannot come, whatever the cause', function (Closure $why): void {
        $named = $why() ?? $this->other;

        expect(RosterFixtures::refused(fn () => SwapFixtures::ask($this->shift, $this->duty, $named)))->toBe(['colleague_not_available', 422, []])
            ->and(DutyShiftSwapRequest::query()->count())->toBe(0);
    })->with([
        'suspended' => [fn () => (function (): void {
            DB::table('doctors')->where('id', test()->other->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        })()],
        'registration ends before the shift' => [fn () => RosterFixtures::doctor(['DUT'], 'Ended', '2027-01-16')],
        'not the role' => [fn () => RosterFixtures::doctor([], 'Plain')],
        'another shift' => [fn () => (function (): void {
            RosterFixtures::live(RosterFixtures::doctor(['SUP']), [test()->other], '2027-01-17 11:00', '2027-01-17 15:00');
        })()],
        'a booked patient' => [fn () => (function (): void {
            CalendarFixtures::everyDay(test()->other->id, '09:00', '11:00');
            DB::transaction(fn () => app(ReconcileSlots::class)->handle(test()->other->id));
            CalendarFixtures::book(CalendarFixtures::slotAt(test()->other->id, '2027-01-17 09:30'));
        })()],
        'on this shift already' => [fn () => (function (): void {
            CalendarFixtures::seat(test()->shift->id, test()->other->id);
        })()],
        'the one who asks' => [fn () => test()->duty],
        'nobody' => [fn () => (new Doctor)->forceFill(['id' => '01900000-0000-7000-8000-000000000000'])],
    ]);
});

describe('the answer of the colleague', function (): void {
    it('is a yes: the one who asked and those who may decide are told', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);

        expect([$request->status, $request->colleague_answer])->toBe(['open', 'accepted'])
            ->and($request->colleague_answered_at?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_swap_answered'))->toBe(1)
            ->and(AccessFixtures::notices($this->ops, 'staff.shift_swap_waiting'))->toBe(1)
            ->and(AccessFixtures::audits('duty_swap.answered'))->toHaveCount(1)
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id]);
    });

    it('is a no: the request ends and the seat is free for a new one at once', function (): void {
        $request = SwapFixtures::answer(SwapFixtures::ask($this->shift, $this->duty, $this->other), $this->other, false);

        expect([$request->status, $request->colleague_answer])->toBe(['colleague_declined', 'declined'])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_swap_answered'))->toBe(1)
            ->and(DB::table('notifications')->where('template_key', 'staff.shift_swap_waiting')->count())->toBe(0)
            ->and(SwapFixtures::ask($this->shift, $this->duty)->status)->toBe('open');
    });

    it('counts once: a second answer changes nothing', function (bool $first): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);
        $page = SwapFixtures::version($request);
        $done = SwapFixtures::answer($request, $this->other, $first);
        $again = fn (?string $version) => fn () => app(AnswerShiftSwap::class)->handle(RosterFixtures::login($this->other), $request, ! $first, $version);

        expect(wp11e2_refused($again($page)))->toBe(['swap_already_answered', 409])
            ->and(wp11e2_refused($again(SwapFixtures::version($request))))->toBe(['swap_already_answered', 409])
            ->and($request->refresh()->only(['status', 'colleague_answer']))->toBe($done->only(['status', 'colleague_answer']))
            ->and(AccessFixtures::audits('duty_swap.answered'))->toHaveCount(1);
    })->with(['yes, then no' => true, 'no, then yes' => false]);

    it('is of the named colleague only, on a request that is open, before the start', function (): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);
        expect(wp11e2_denied(fn () => SwapFixtures::answer($request, $this->duty)))->toBe(404)
            ->and(wp11e2_denied(fn () => SwapFixtures::answer($request, $this->boss)))->toBe(404);

        wp11e2_now('2027-01-17 02:00:00');
        expect(wp11e2_refused(fn () => SwapFixtures::answer($request, $this->other)))->toBe(['shift_started', 409]);

        wp11e2_now('2027-01-15 06:00:00');
        app(WithdrawShiftSwap::class)->handle(RosterFixtures::login($this->duty), $request);
        expect(wp11e2_refused(fn () => SwapFixtures::answer($request, $this->other)))->toBe(['swap_already_decided', 409]);
    });
});

describe('what the yes was for', function (): void {
    it('asks the colleague again when the hours change, and refuses a yes from the older page', function (bool $answered): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);
        $page = SwapFixtures::version($request);
        if ($answered) {
            SwapFixtures::answer($request, $this->other);
        }
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 04:00'), RosterFixtures::version($this->shift), 'Night');

        expect($request->refresh()->only(['status', 'colleague_answer', 'colleague_answered_at']))->toBe(['status' => 'open', 'colleague_answer' => 'waiting', 'colleague_answered_at' => null])
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_swap_asked'))->toBe(2)
            ->and(fn () => app(AnswerShiftSwap::class)->handle(RosterFixtures::login($this->other), $request, true, $page))->toThrow(StaleWrite::class)
            ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['swap_not_accepted', 409])
            ->and(SwapFixtures::answer($request, $this->other)->colleague_answer)->toBe('accepted');
    })->with(['after a yes' => true, 'before an answer' => false]);

    it('leaves the yes alone when a save changes nothing', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, $this->shift->starts_at, $this->shift->ends_at, RosterFixtures::version($this->shift), 'Same');

        expect($request->refresh()->colleague_answer)->toBe('accepted');
    });

    it('asks again when the duty doctor becomes the supervisor of the shift', function (): void {
        $duty = RosterFixtures::doctor(['DUT', 'SUP'], 'Both');
        $shift = RosterFixtures::live($this->boss, [$duty], '2027-01-19 08:00', '2027-01-19 12:00');
        $request = SwapFixtures::accepted($shift, $duty, $this->other);
        app(AddShiftMember::class)->handle($this->ops, $shift, $duty->id, MemberRole::Supervisor, RosterFixtures::version($shift), 'Ill');

        expect($request->refresh()->only(['status', 'colleague_answer']))->toBe(['status' => 'open', 'colleague_answer' => 'waiting']);
    });
});

describe('what the decider saw', function (): void {
    it('refuses a decision from a page with the old hours, also when nobody is named', function (bool $named): void {
        $request = $named ? SwapFixtures::accepted($this->shift, $this->duty, $this->other) : SwapFixtures::ask($this->shift, $this->duty);
        $to = $named ? null : $this->other;
        $page = SwapFixtures::version($request);
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 04:00'), RosterFixtures::version($this->shift), 'Night');
        $asked = RosterFixtures::notices($this->other, 'doctor.shift_swap_asked');

        expect(fn () => SwapFixtures::approve($this->ops, $request, $to, version: $page))->toThrow(StaleWrite::class)
            ->and(fn () => SwapFixtures::decline($this->ops, $request, version: $page))->toThrow(StaleWrite::class)
            ->and(fn () => SwapFixtures::approve(RosterFixtures::login($this->boss), $request, $to, null, $page))->toThrow(StaleWrite::class)
            ->and($request->refresh()->status)->toBe('open')
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id])
            // Nobody is named: nobody is asked, and operations are not told a second time.
            ->and($asked)->toBe($named ? 2 : 0)
            ->and(AccessFixtures::notices($this->ops, 'staff.shift_swap_waiting'))->toBe(1);

        if (! $named) {
            expect(SwapFixtures::approve($this->ops, $request, $to)->status)->toBe('approved');
        }
    })->with(['nobody is named' => false, 'after the yes of the colleague' => true]);

    it('refuses it when the seat became the seat of the supervisor, and without a version', function (): void {
        $duty = RosterFixtures::doctor(['DUT', 'SUP'], 'Both');
        $shift = RosterFixtures::live($this->boss, [$duty], '2027-01-19 08:00', '2027-01-19 12:00');
        $request = SwapFixtures::ask($shift, $duty);
        $page = SwapFixtures::version($request);
        app(AddShiftMember::class)->handle($this->ops, $shift, $duty->id, MemberRole::Supervisor, RosterFixtures::version($shift), 'Ill');

        expect(fn () => SwapFixtures::approve($this->ops, $request, $this->other, version: $page))->toThrow(StaleWrite::class)
            ->and(fn () => app(DecideShiftSwap::class)->handle($this->ops, $request, true, $this->other->id, 'Fits', null))->toThrow(StaleWrite::class)
            ->and($request->refresh()->status)->toBe('open');
    });

    it('takes a decision after a save that changed nothing, and says who was first when it is decided', function (): void {
        $request = SwapFixtures::ask($this->shift, $this->duty);
        $page = SwapFixtures::version($request);
        app(SaveShift::class)->handle($this->ops, $this->shift, ShiftKind::InstantGp, null, $this->shift->starts_at, $this->shift->ends_at, RosterFixtures::version($this->shift), 'Same');

        expect(SwapFixtures::approve($this->ops, $request, $this->other, version: $page)->status)->toBe('approved')
            ->and(wp11e2_refused(fn () => SwapFixtures::decline($this->ops, $request, version: $page)))->toBe(['swap_already_decided', 409]);
    });
});

describe('taking it back', function (): void {
    it('is for the one who asked, while it is open; the colleague is told', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        $withdraw = fn (Doctor $by) => fn () => app(WithdrawShiftSwap::class)->handle(RosterFixtures::login($by), $request);
        expect(wp11e2_denied($withdraw($this->other)))->toBe(404);

        $withdraw($this->duty)();
        expect($request->refresh()->status)->toBe('withdrawn')
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_swap_closed'))->toBe(1)
            ->and(AccessFixtures::audits('duty_swap.withdrawn'))->toHaveCount(1)
            ->and(wp11e2_refused($withdraw($this->duty)))->toBe(['swap_already_decided', 409])
            ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['swap_already_decided', 409]);
    });
});

describe('the decision', function (): void {
    it('puts the colleague in the seat once: roster, free times, notices, audit, event', function (Closure $by): void {
        Event::fake([DutyMemberReplaced::class]);
        foreach ([$this->duty, $this->other] as $doctor) {
            CalendarFixtures::everyDay($doctor->id, '09:00', '11:00');
            DB::transaction(fn () => app(ReconcileSlots::class)->handle($doctor->id));
        }
        $page = RosterFixtures::version($this->shift);
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        $done = SwapFixtures::approve($by(), $request);

        expect($done->only(['status', 'replaced_by_doctor_id', 'colleague_answer', 'decided_by']))->toBe([
            'status' => 'approved', 'replaced_by_doctor_id' => $this->other->id, 'colleague_answer' => 'accepted', 'decided_by' => $by()->id,
        ])
            ->and($done->decided_at?->format('Y-m-d H:i:s'))->toBe('2027-01-15 06:00:00')
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->other->id])
            ->and(RosterFixtures::seat($this->shift, $this->other)?->role)->toBe('duty_doctor')
            ->and(CalendarFixtures::starts($this->duty->id, '2027-01-17'))->toBe(['09:00', '09:30', '10:00', '10:30'])
            ->and(CalendarFixtures::starts($this->other->id, '2027-01-17'))->toBe([])
            // An older page of the shift is stale now.
            ->and(RosterFixtures::version($this->shift))->not->toBe($page)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_swap_decided'))->toBe(1)
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_cancelled'))->toBe(1)
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_swap_decided'))->toBe(1)
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_published'))->toBe(1)
            ->and(DB::table('notifications')->where('template_key', 'doctor.shift_swap_closed')->count())->toBe(0)
            ->and(AccessFixtures::audits('duty_swap.decided'))->toHaveCount(1)
            ->and(AccessFixtures::audits('duty_member.removed'))->toHaveCount(1)
            ->and(AccessFixtures::audits('duty_member.added'))->toHaveCount(1)
            ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['swap_already_decided', 409])
            ->and(wp11e2_refused(fn () => SwapFixtures::decline($this->ops, $request)))->toBe(['swap_already_decided', 409]);
        Event::assertDispatchedTimes(DutyMemberReplaced::class, 1);
        Event::assertDispatched(fn (DutyMemberReplaced $e): bool => [$e->shiftId, $e->fromDoctorId, $e->toDoctorId] === [$this->shift->id, $this->duty->id, $this->other->id]);
    })->with(['operations' => [fn (): User => test()->ops], 'the supervisor' => [fn (): User => RosterFixtures::login(test()->boss)]]);

    it('needs a named colleague for an open request, also when another duty doctor stays', function (): void {
        CalendarFixtures::seat($this->shift->id, $this->other->id);
        $free = RosterFixtures::doctor(['DUT'], 'Free');
        $request = SwapFixtures::ask($this->shift, $this->duty);

        expect(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['colleague_needed', 422])
            ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request, $this->other)))->toBe(['already_on_shift', 422])
            ->and($request->refresh()->status)->toBe('open')
            ->and(SwapFixtures::approve($this->ops, $request, $free)->replaced_by_doctor_id)->toBe($free->id)
            ->and(wp11e2_seats($this->shift))->toEqualCanonicalizing([$this->boss->id, $this->other->id, $free->id])
            // Never asked before: the notice of the duty is enough.
            ->and(RosterFixtures::notices($free, 'doctor.shift_published'))->toBe(1)
            ->and(RosterFixtures::notices($free, 'doctor.shift_swap_decided'))->toBe(0);
    });

    it('waits for the yes, and gives the seat to nobody but the colleague of the request', function (): void {
        $free = RosterFixtures::doctor(['DUT'], 'Free');
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);

        expect(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['swap_not_accepted', 409])
            ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, SwapFixtures::answer($request, $this->other), $free)))->toBe(['colleague_named', 422])
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id]);
    });

    it('asks again whether the colleague may take the seat, and then nothing has changed', function (Closure $why, string $forStaff, string $forSupervisor): void {
        Event::fake([DutyMemberReplaced::class]);
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        $why();
        $staff = RosterFixtures::refused(fn () => SwapFixtures::approve($this->ops, $request));
        $boss = RosterFixtures::refused(fn () => SwapFixtures::approve(RosterFixtures::login($this->boss), $request));

        expect(array_slice($staff, 0, 2))->toBe([$forStaff, 422])
            ->and($staff[2]['doctorId'])->toBe($this->other->id)
            ->and($boss)->toBe([$forSupervisor, 422, []])
            ->and($request->refresh()->only(['status', 'replaced_by_doctor_id', 'decided_by']))->toBe(['status' => 'open', 'replaced_by_doctor_id' => null, 'decided_by' => null])
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id])
            ->and(AccessFixtures::audits('duty_swap.decided'))->toBe([])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_swap_decided'))->toBe(0);
        Event::assertNotDispatched(DutyMemberReplaced::class);
    })->with([
        'suspended' => [fn () => DB::table('doctors')->where('id', test()->other->id)->update(['status' => 'suspended', 'is_bookable' => false]), 'not_approved', 'doctor_not_available'],
        'registration ends before the shift' => [fn () => DB::table('doctor_credentials')->where('doctor_id', test()->other->id)->update(['expires_on' => '2027-01-16']), 'credentials_end', 'doctor_not_available'],
        'the role was taken' => [fn () => DB::table('user_roles')->where('user_id', test()->other->user_id)->whereIn('role_id', DB::table('roles')->where('code', 'DUT')->select('id'))->update(['revoked_at' => '2027-01-15 05:00:00+00']), 'role_missing', 'doctor_not_available'],
        'another shift' => [fn () => RosterFixtures::live(RosterFixtures::doctor(['SUP']), [test()->other], '2027-01-17 11:00', '2027-01-17 15:00'), 'shift_overlap', 'shift_overlap'],
        'a booked patient' => [function (): void {
            CalendarFixtures::everyDay(test()->other->id, '09:00', '11:00');
            DB::transaction(fn () => app(ReconcileSlots::class)->handle(test()->other->id));
            CalendarFixtures::book(CalendarFixtures::slotAt(test()->other->id, '2027-01-17 09:30'));
        }, 'slot_clash', 'slot_clash'],
    ]);

    it('lets a doctor go who may not work any more: the seat is handed over', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        DB::table('doctors')->where('id', $this->duty->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        expect(SwapFixtures::approve($this->ops, $request)->status)->toBe('approved')
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->other->id]);
    });

    it('is a no only with a reason, which goes to the one who asked and into no notice', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        expect(fn () => SwapFixtures::decline($this->ops, $request, ' '))->toThrow(ValidationException::class)
            ->and(wp11e2_refused(fn () => SwapFixtures::decline(RosterFixtures::login($this->boss), $request, null)))->toBe(['reason_needed', 422]);

        $done = SwapFixtures::decline(RosterFixtures::login($this->boss), $request, 'MARKER too few doctors');
        expect($done->only(['status', 'decided_reason', 'replaced_by_doctor_id']))->toBe(['status' => 'declined', 'decided_reason' => 'MARKER too few doctors', 'replaced_by_doctor_id' => null])
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id])
            ->and(RosterFixtures::notices($this->duty, 'doctor.shift_swap_decided'))->toBe(1)
            ->and(RosterFixtures::notices($this->other, 'doctor.shift_swap_decided'))->toBe(1)
            ->and(DB::table('notifications')->pluck('body_enc')->filter(fn (string $body): bool => str_contains(Crypt::decryptString($body), 'MARKER'))->all())->toBe([])
            ->and(SwapFixtures::ask($this->shift, $this->duty)->status)->toBe('open');
    });

    it('is never about the own request, also for one person with two logins', function (): void {
        $second = RosterFixtures::doctor(['SUP'], 'Second');
        $own = SwapFixtures::accepted($this->shift, $this->boss, $second);
        expect(wp11e2_denied(fn () => SwapFixtures::approve(RosterFixtures::login($this->boss), $own)))->toBe(403);

        // The staff login of the same person: the same phone number.
        DB::update("UPDATE users SET phone_hash = sha256('one person'), phone_enc = ? WHERE id IN (?, ?)", [Crypt::encryptString('+8801300000077'), $this->ops->id, $this->boss->user_id]);
        expect(wp11e2_denied(fn () => SwapFixtures::approve($this->ops, $own)))->toBe(403)
            ->and($own->refresh()->status)->toBe('open');
    });

    it('is not for a supervisor of another shift, a duty doctor or the colleague', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        $stranger = RosterFixtures::doctor(['SUP'], 'Stranger');
        RosterFixtures::live($stranger, [], '2027-01-19 08:00', '2027-01-19 12:00');

        foreach ([$stranger, $this->duty, $this->other] as $doctor) {
            expect(wp11e2_denied(fn () => SwapFixtures::approve(RosterFixtures::login($doctor), $request)))->toBe(404);
        }
    });

    it('changes the supervisor in one step: the shift is never without one', function (): void {
        $second = RosterFixtures::doctor(['SUP'], 'Second');
        SwapFixtures::approve($this->ops, SwapFixtures::accepted($this->shift, $this->boss, $second));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        expect(DB::table('duty_shift_members')->where('duty_shift_id', $this->shift->id)->where('role', 'supervisor')->pluck('doctor_id')->all())->toBe([$second->id])
            ->and($this->shift->refresh()->isLive())->toBeTrue();
    });

    it('is too late one second after the start, with the tick stopped', function (): void {
        $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        wp11e2_now('2027-01-17 02:00:01');

        expect(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $request)))->toBe(['shift_started', 409])
            ->and(wp11e2_refused(fn () => SwapFixtures::decline($this->ops, $request)))->toBe(['shift_started', 409])
            ->and($request->refresh()->status)->toBe('open')
            ->and(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->duty->id]);

        app(TickShifts::class)->handle();
        expect($request->refresh()->status)->toBe('expired');
    });

    it('lets two swaps cross in two shifts that do not overlap, and none in shifts that do', function (bool $overlap): void {
        $second = $overlap ? RosterFixtures::live(RosterFixtures::doctor(['SUP']), [], '2027-01-17 10:00', '2027-01-17 14:00') : RosterFixtures::live($this->boss, [$this->other], '2027-01-17 13:00', '2027-01-17 17:00');
        $there = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
        if ($overlap) {
            CalendarFixtures::seat($second->id, $this->other->id);
            expect(wp11e2_refused(fn () => SwapFixtures::ask($second, $this->other, $this->duty)))->toBe(['colleague_not_available', 422])
                ->and(wp11e2_refused(fn () => SwapFixtures::approve($this->ops, $there)))->toBe(['shift_overlap', 422]);

            return;
        }
        $back = SwapFixtures::accepted($second, $this->other, $this->duty);
        SwapFixtures::approve($this->ops, $there);
        SwapFixtures::approve($this->ops, $back);

        expect(wp11e2_seats($this->shift))->toBe([$this->boss->id, $this->other->id])
            ->and(wp11e2_seats($second))->toBe([$this->boss->id, $this->duty->id]);
    })->with(['apart' => false, 'overlapping' => true]);
});

it('closes the request of a doctor who is taken off, and an approval finds nothing to decide', function (): void {
    $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
    app(RemoveShiftMember::class)->handle($this->ops, $this->shift, RosterFixtures::seat($this->shift, $this->duty), RosterFixtures::version($this->shift), 'Ill');

    expect($request->refresh()->only(['status', 'decided_reason', 'duty_shift_member_id']))->toBe(['status' => 'closed', 'decided_reason' => 'seat removed', 'duty_shift_member_id' => null])
        ->and(wp11e2_refused(fn () => app(DecideShiftSwap::class)->handle($this->ops, $request, true, null, 'Fits', SwapFixtures::version($request))))->toBe(['swap_already_decided', 409])
        ->and(RosterFixtures::seat($this->shift, $this->other))->toBeNull();
});
