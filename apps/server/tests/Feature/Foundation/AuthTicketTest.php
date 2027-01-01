<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Foundation\Models\AuthEvent;
use App\Modules\Foundation\Models\AuthTicket;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\IssuedTicket;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonInterval;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;

// plan-WP-07 decision 9, R12, R13: the state between sign-in steps.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->issue = app(IssueTicket::class);
    $this->consume = app(ConsumeTicket::class);
    $this->user = User::factory()->withPhone('+8801712345678')->create();
    $this->hash = BlindIndex::of(BlindIndex::PHONE, '+8801712345678');
});

function codesTicketFor(object $test, TicketKind $kind, Surface $surface = Surface::PatientWeb): IssuedTicket
{
    return $test->issue->handle($kind, $surface, $test->hash, 'patient', $kind === TicketKind::SignUp ? null : $test->user->id);
}

function codesTicketRefusal(Closure $call): CodeProblem
{
    try {
        $call();
    } catch (CodeProblem $problem) {
        return $problem;
    }

    throw new RuntimeException('expected a refusal');
}

it('issues 32 random bytes and stores only their SHA-256, bound to kind, surface, phone and user', function (): void {
    $issued = codesTicketFor($this, TicketKind::SecondStep, Surface::Console);
    $row = AuthTicket::query()->sole();

    expect($issued->ticket)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and($issued->model->is($row))->toBeTrue()
        ->and($row->ticket_hash)->toBe(hash('sha256', $issued->ticket, true))
        ->and(DB::table('auth_tickets')->whereRaw('position(?::bytea in ticket_hash) > 0', [$issued->ticket])->count())->toBe(0)
        ->and($row->kind)->toBe('second_step')
        ->and($row->surface)->toBe('console')
        ->and($row->account_kind)->toBe('patient')
        ->and($row->phone_hash)->toBe($this->hash)
        ->and($row->user_id)->toBe($this->user->id)
        ->and($row->consumed_at)->toBeNull()
        ->and(codesTicketFor($this, TicketKind::SecondStep)->ticket)->not->toBe($issued->ticket);
});

it('gives each kind its own life (R13)', function (TicketKind $kind, string $life): void {
    $issued = codesTicketFor($this, $kind);

    expect($issued->model->expires_at->equalTo($this->clock->now()->add(CarbonInterval::fromString($life))))->toBeTrue();
})->with([
    'second step: otp.valid_minutes' => [TicketKind::SecondStep, '5 minutes'],
    'PIN reset: otp.valid_minutes' => [TicketKind::PinReset, '5 minutes'],
    'sign-up: auth.ticket_minutes' => [TicketKind::SignUp, '30 minutes'],
    'phone move: auth.ticket_minutes' => [TicketKind::PhoneChange, '30 minutes'],
    'freeze link: 72 hours' => [TicketKind::Freeze, '72 hours'],
]);

it('reads the life settings at each issue', function (): void {
    DB::table('setting_definitions')->where('key', 'auth.ticket_minutes')->update(['default_value' => json_encode(45)]);
    DB::table('setting_definitions')->where('key', 'otp.valid_minutes')->update(['default_value' => json_encode(3)]);
    app(SettingsService::class)->forget(['auth.ticket_minutes', 'otp.valid_minutes']);

    expect(codesTicketFor($this, TicketKind::SignUp)->model->expires_at->equalTo($this->clock->now()->addMinutes(45)))->toBeTrue()
        ->and(codesTicketFor($this, TicketKind::SecondStep)->model->expires_at->equalTo($this->clock->now()->addMinutes(3)))->toBeTrue();
});

it('renews a flow ticket per finished step up to auth.ticket_max_minutes from its start (R13)', function (TicketKind $kind): void {
    $issued = codesTicketFor($this, $kind);
    $start = $this->clock->now();

    // Within the first life (a second-step ticket lives 5 minutes): renewed to 30 minutes from now.
    $this->clock->advance('4 minutes');
    expect($this->issue->renew($issued->model))->toBeTrue()
        ->and($issued->model->fresh()->expires_at->equalTo($start->addMinutes(34)))->toBeTrue();

    $this->clock->advance('25 minutes');
    expect($this->issue->renew($issued->model))->toBeTrue()
        ->and($issued->model->fresh()->expires_at->equalTo($start->addMinutes(59)))->toBeTrue();

    // The cap: 60 minutes from the start, whatever the renewals.
    $this->clock->advance('20 minutes');
    expect($this->issue->renew($issued->model))->toBeTrue()
        ->and($issued->model->fresh()->expires_at->equalTo($start->addMinutes(60)))->toBeTrue();

    $this->clock->advance('11 minutes 1 second');
    expect($this->issue->renew($issued->model))->toBeFalse()
        ->and($issued->model->fresh()->expires_at->equalTo($start->addMinutes(60)))->toBeTrue();
})->with([
    'sign-up' => [TicketKind::SignUp],
    'phone move' => [TicketKind::PhoneChange],
    'second step entering the gates' => [TicketKind::SecondStep],
]);

it('never renews a PIN reset or a freeze ticket, nor a spent one', function (): void {
    expect(fn () => $this->issue->renew(codesTicketFor($this, TicketKind::PinReset)->model))->toThrow(LogicException::class)
        ->and(fn () => $this->issue->renew(codesTicketFor($this, TicketKind::Freeze)->model))->toThrow(LogicException::class);

    $spent = codesTicketFor($this, TicketKind::SignUp);
    $this->consume->consume($spent->ticket, TicketKind::SignUp, Surface::PatientWeb);
    expect($this->issue->renew($spent->model))->toBeFalse();
});

it('consumes a ticket once; the second use gets 409 ticket_used (decision 9, R15)', function (): void {
    $issued = codesTicketFor($this, TicketKind::SecondStep);

    $ticket = $this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::PatientWeb, $this->hash, $this->user->id);
    expect($ticket->id)->toBe($issued->model->id)
        ->and($ticket->fresh()->consumed_at?->equalTo($this->clock->now()))->toBeTrue();

    $again = codesTicketRefusal(fn () => $this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::PatientWeb));
    expect($again->status)->toBe(409)->and($again->problemCode)->toBe('ticket_used');
});

it('reads a ticket without spending it (multi-step flows)', function (): void {
    $issued = codesTicketFor($this, TicketKind::SignUp);

    expect($this->consume->find($issued->ticket, TicketKind::SignUp, Surface::PatientWeb, $this->hash)->id)->toBe($issued->model->id)
        ->and($this->consume->find($issued->ticket, TicketKind::SignUp, Surface::PatientWeb)->consumed_at)->toBeNull()
        ->and($this->consume->consume($issued->ticket, TicketKind::SignUp, Surface::PatientWeb)->id)->toBe($issued->model->id);
});

it('refuses a ticket used on another surface, for another kind, phone or user, and leaves it unspent (decision 9)', function (string $case): void {
    $issued = codesTicketFor($this, TicketKind::SecondStep, Surface::Console);
    $other = User::factory()->create();

    $call = match ($case) {
        'surface' => fn () => $this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::Admin),
        'kind' => fn () => $this->consume->consume($issued->ticket, TicketKind::PinReset, Surface::Console),
        'phone' => fn () => $this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::Console, BlindIndex::of(BlindIndex::PHONE, '+8801812345678')),
        'user' => fn () => $this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::Console, null, $other->id),
        'find on another surface' => fn () => $this->consume->find($issued->ticket, TicketKind::SecondStep, Surface::DoctorApp),
    };

    $problem = codesTicketRefusal($call);
    expect($problem->status)->toBe(422)
        ->and($problem->problemCode)->toBe('ticket_invalid')
        ->and($issued->model->fresh()->consumed_at)->toBeNull();
})->with(['surface', 'kind', 'phone', 'user', 'find on another surface']);

it('refuses an expired, unknown or malformed ticket with 422 ticket_invalid', function (): void {
    $issued = codesTicketFor($this, TicketKind::SecondStep);
    $this->clock->advance('5 minutes');

    foreach ([$issued->ticket, str_repeat('A', 43), '', 'short', str_repeat('x', 600), "bad\0ticket"] as $presented) {
        $problem = codesTicketRefusal(fn () => $this->consume->consume($presented, TicketKind::SecondStep, Surface::PatientWeb));
        expect($problem->status)->toBe(422)->and($problem->problemCode)->toBe('ticket_invalid');
    }

    expect($issued->model->fresh()->consumed_at)->toBeNull();
});

it('accepts a ticket until its last second', function (): void {
    $issued = codesTicketFor($this, TicketKind::SecondStep);
    $this->clock->advance('4 minutes 59 seconds');

    expect($this->consume->consume($issued->ticket, TicketKind::SecondStep, Surface::PatientWeb)->id)->toBe($issued->model->id);
});

it('keeps the step state encrypted and a sign-up ticket without a user', function (): void {
    $issued = $this->issue->handle(TicketKind::PhoneChange, Surface::PatientApp, $this->hash, 'patient', $this->user->id,
        state: ['new_phone_hash' => bin2hex($this->hash), 'old_passed' => true]);

    expect($issued->model->fresh()->state_enc)->toBe(['new_phone_hash' => bin2hex($this->hash), 'old_passed' => true])
        ->and(DB::table('auth_tickets')->where('id', $issued->model->id)->value('state_enc'))->not->toContain('old_passed')
        ->and(fn () => $this->issue->handle(TicketKind::SecondStep, Surface::PatientWeb, $this->hash, 'patient', null))->toThrow(LogicException::class)
        ->and(fn () => $this->issue->handle(TicketKind::SignUp, Surface::PatientWeb, $this->hash, 'patient', $this->user->id))->toThrow(LogicException::class);
});

it('prunes codes 24 hours after expiry, and tickets and events by retention.auth_events.days (R26)', function (): void {
    $phoneHash = $this->hash;
    $code = fn (string $expires): string => OtpCode::factory()->create(['phone_hash' => $phoneHash,
        'expires_at' => $this->clock->now()->sub(CarbonInterval::fromString($expires))])->id;
    $event = fn (string $age): string => AuthEvent::query()->create(['user_id' => $this->user->id,
        'event' => 'pin_failed', 'factor' => 'pin', 'occurred_at' => $this->clock->now()->sub(CarbonInterval::fromString($age))])->id;

    $oldCode = $code('24 hours 1 second');
    $recentCode = $code('23 hours');
    $oldTicket = codesTicketFor($this, TicketKind::SecondStep)->model;
    $recentTicket = codesTicketFor($this, TicketKind::SecondStep)->model;
    DB::table('auth_tickets')->where('id', $oldTicket->id)->update(['expires_at' => $this->clock->now()->subDays(90)->subSecond()->format('Y-m-d H:i:s.uP')]);
    DB::table('auth_tickets')->where('id', $recentTicket->id)->update(['expires_at' => $this->clock->now()->subDays(89)->format('Y-m-d H:i:s.uP')]);
    $oldEvent = $event('90 days 1 second');
    $recentEvent = $event('89 days');

    app()->call((new PruneAuthRecords)->handle(...));

    expect(DB::table('otp_codes')->pluck('id')->all())->toBe([$recentCode])
        ->and(DB::table('auth_tickets')->pluck('id')->all())->toBe([$recentTicket->id])
        ->and(DB::table('auth_events')->pluck('id')->all())->toBe([$recentEvent])
        ->and(DB::table('otp_codes')->where('id', $oldCode)->exists())->toBeFalse()
        ->and(DB::table('auth_events')->where('id', $oldEvent)->exists())->toBeFalse();

    // A second run finds nothing more.
    app()->call((new PruneAuthRecords)->handle(...));
    expect(DB::table('auth_events')->count())->toBe(1);
});

it('keeps the sign-ins and the tickets of somebody under a legal hold, also of a staff login with their number, and a try without a login', function (): void {
    [$held, $free] = [AccessFixtures::staff(['OPS'], 'Rahima Khatun'), AccessFixtures::staff(['OPS'], 'Karim Ali')];
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($held);
    LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->sole()->id]);
    $old = $this->clock->now()->subYears(2);
    $event = fn (array $of): string => (string) AuthEvent::query()->create(['event' => 'pin_failed', 'factor' => 'pin', 'occurred_at' => $old, ...$of])->id;
    $ticket = function (User $of) use ($old): string {
        $id = (string) $this->issue->handle(TicketKind::SecondStep, Surface::Admin, BlindIndex::of(BlindIndex::PHONE, (string) $of->phone_enc), 'staff', $of->id)->model->id;
        DB::table('auth_tickets')->where('id', $id)->update(['expires_at' => $old->format('Y-m-d H:i:s.uP')]);

        return $id;
    };
    $try = function (User $of) use ($old): string {
        $id = (string) Str::uuid7();
        DB::insert("INSERT INTO auth_events (id, phone_hash, event, factor, occurred_at) SELECT ?, phone_hash, 'pin_failed', 'pin', ? FROM users WHERE id = ?", [$id, $old->format('Y-m-d H:i:s.uP'), $of->id]);

        return $id;
    };
    $stays = [$event(['user_id' => $held->id]), $event(['user_id' => $patient->id]), $try($held)];
    $event(['user_id' => $free->id]);
    $try($free);
    $kept = $ticket($held);
    $ticket($free);

    app()->call((new PruneAuthRecords)->handle(...));

    expect(DB::table('auth_events')->where('occurred_at', '<', $old->addDay())->pluck('id')->all())->toEqualCanonicalizing($stays)
        ->and(DB::table('auth_tickets')->where('expires_at', '<', $old->addDay())->pluck('id')->all())->toBe([$kept]);
});

it('runs the prune job on the maintenance queue, once per try', function (): void {
    $job = new PruneAuthRecords;

    expect($job->queue)->toBe('maintenance')->and($job->tries)->toBe(1);
});

// plan-WP-08 decision 37: the guest number move gets its own ticket kind (phone_move, no user, not renewable,
// auth.ticket_minutes) and the old owner's objection link its own (move_objection, a user, 14 days: as long as its request can wait).

it('issues the two WP-08 kinds with their own lives and owners (plan-WP-08 decision 37)', function (): void {
    $move = $this->issue->handle(TicketKind::PhoneMove, Surface::PatientWeb, $this->hash, 'patient', null);
    $objection = $this->issue->handle(TicketKind::MoveObjection, Surface::PatientWeb, $this->hash, 'patient', $this->user->id);

    expect($move->model->user_id)->toBeNull()
        ->and($move->model->expires_at->equalTo($this->clock->now()->addMinutes(30)))->toBeTrue()
        ->and($objection->model->user_id)->toBe($this->user->id)
        ->and($objection->model->expires_at->equalTo($this->clock->now()->addDays(14)))->toBeTrue();
});

it('refuses a phone_move ticket for a login and a move_objection ticket without one', function (): void {
    expect(fn () => $this->issue->handle(TicketKind::PhoneMove, Surface::PatientWeb, $this->hash, 'patient', $this->user->id))->toThrow(LogicException::class)
        ->and(fn () => $this->issue->handle(TicketKind::MoveObjection, Surface::PatientWeb, $this->hash, 'patient', null))->toThrow(LogicException::class)
        ->and([TicketKind::PhoneMove->needsUser(), TicketKind::PhoneMove->renewable()])->toBe([false, false])
        ->and([TicketKind::MoveObjection->needsUser(), TicketKind::MoveObjection->renewable()])->toBe([true, false]);
});

it('refuses a phone_move ticket where a user ticket is asked, and a sign-up or phone_change ticket where phone_move is asked', function (TicketKind $issued, TicketKind $asked): void {
    $ticket = $this->issue->handle($issued, Surface::PatientWeb, $this->hash, 'patient', $issued->needsUser() ? $this->user->id : null);

    $problem = codesTicketRefusal(fn () => $this->consume->consume($ticket->ticket, $asked, Surface::PatientWeb));

    expect($problem->problemCode)->toBe('ticket_invalid')
        ->and($ticket->model->fresh()->consumed_at)->toBeNull();
})->with([
    'phone_move at the number-change confirm' => [TicketKind::PhoneMove, TicketKind::PhoneChange],
    'phone_move at the PIN reset' => [TicketKind::PhoneMove, TicketKind::PinReset],
    'phone_move at the second step' => [TicketKind::PhoneMove, TicketKind::SecondStep],
    'sign_up at the guest submit' => [TicketKind::SignUp, TicketKind::PhoneMove],
    'phone_change at the guest submit' => [TicketKind::PhoneChange, TicketKind::PhoneMove],
]);

it('consumes a phone_move ticket once', function (): void {
    $ticket = $this->issue->handle(TicketKind::PhoneMove, Surface::PatientWeb, $this->hash, 'patient', null);
    $this->consume->consume($ticket->ticket, TicketKind::PhoneMove, Surface::PatientWeb, $this->hash);

    expect(codesTicketRefusal(fn () => $this->consume->consume($ticket->ticket, TicketKind::PhoneMove, Surface::PatientWeb, $this->hash))->problemCode)->toBe('ticket_used');
});
