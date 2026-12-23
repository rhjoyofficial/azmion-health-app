<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Doctors\Actions\Application\RegisterDoctorApplicant;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Http\Request;
use Tests\Support\FlowsFixtures;
use Tests\Support\RacePair;

/*
 * Two sign-ups at one time (plan-WP-11 races, decision 6): one ticket sent twice, or two tickets of one number, end in one
 * account. Two connections that commit, in an order fixed without a clock (RacePair).
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    $this->phone = FlowsFixtures::phone();
    $this->ticket = fn (): string => $this->pair->committed(fn (): string => app(IssueTicket::class)
        ->handle(TicketKind::SignUp, Surface::Console, BlindIndex::of(BlindIndex::PHONE, $this->phone), 'doctor', null, state: ['phone' => $this->phone])->ticket);
    $this->register = fn (string $ticket): Closure => fn (): string => (string) app(RegisterDoctorApplicant::class)->handle($ticket, [
        'full_name' => 'Sample Nasrin Akter', 'sex' => 'female', 'languages' => ['bn'], 'bmdc_number' => 'SAMPLE-90210',
        'pin' => FlowsFixtures::PIN, 'pin_confirmation' => FlowsFixtures::PIN,
    ], DeviceInfo::fromRequest(Request::create('/console/sign-up/account', 'POST'), Surface::Console))->user?->account_kind;
    $this->made = fn (): array => $this->pair->on(fn (): array => [
        User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $this->phone)))->count(),
        Doctor::query()->where('full_name', 'Sample Nasrin Akter')->count(),
    ]);
});

afterEach(function (): void {
    $this->pair->down();
});

it('makes one account of one ticket that is sent twice', function (string $level): void {
    $ticket = ($this->ticket)();

    $answer = $this->pair->raceThenAgain($level, ($this->register)($ticket), ($this->register)($ticket));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => CodeProblem::class.': ticket_used'])->and(($this->made)())->toBe([1, 1]);
})->with(RacePair::LEVELS);

it('makes one account of two tickets of one number', function (string $level): void {
    [$one, $two] = [($this->ticket)(), ($this->ticket)()];

    $answer = $this->pair->raceThenAgain($level, ($this->register)($one), ($this->register)($two));

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'number_taken'])->and(($this->made)())->toBe([1, 1]);
})->with(RacePair::LEVELS);
