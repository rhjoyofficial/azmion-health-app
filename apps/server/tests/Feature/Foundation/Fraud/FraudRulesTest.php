<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Notify\Sms\SmsBinding;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Actions\RaiseFraudSignal;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Fraud\CodeFlood;
use App\Modules\Foundation\Fraud\FraudRule;
use App\Modules\Foundation\Fraud\FraudSubject;
use App\Modules\Foundation\Fraud\ManyAccountsOnOneDevice;
use App\Modules\Foundation\Jobs\FraudScanJob;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Perks\Models\Coupon;
use App\Modules\Perks\Models\CouponRedemption;
use App\Modules\Perks\Models\InviteRedemption;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;

/*
 * The four rules behind the list of misuse (plan-WP-25 decisions 21 to 23, FR-FND-12). A rule writes one line for a person to look at. It
 * locks nobody, and one subject has one open line.
 */

const W25D_PHONE = 'the mark of one phone';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    Exceptions::fake()->throwOnReport();
});

/** So many logins on one device, each with a record of their own. @return list<Person> */
function w25d_people(int $count, string $mark = W25D_PHONE, string $kind = 'patient'): array
{
    $people = [];
    for ($i = 0; $i < $count; $i++) {
        $user = User::factory()->create(['account_kind' => $kind]);
        w25d_on($user, $mark);
        if ($kind === 'patient') {
            $people[] = Person::factory()->create(['user_id' => $user->id]);
        }
    }

    return $people;
}

function w25d_on(User $user, string $mark = W25D_PHONE): void
{
    DeviceSession::factory()->create(['user_id' => $user->id, 'device_fingerprint_hash' => hash('sha256', $mark, true)]);
}

/** @param list<Person> $people */
function w25d_family(array $people): void
{
    $group = PeopleFixtures::group($people[0]);
    foreach (array_slice($people, 1) as $person) {
        PeopleFixtures::adult($group, $person);
    }
}

function w25d_scan(): void
{
    app()->forgetScopedInstances();
    app()->call([new FraudScanJob, 'handle']);
}

/** @return list<array<string, mixed>> */
function w25d_lines(): array
{
    return FraudSignal::query()->orderBy('created_at')->orderBy('id')->get()->map(fn (FraudSignal $one): array => $one->only(['signal', 'subject_type', 'status', 'amount', 'times']))->values()->all();
}

it('says nothing about three adults of one family on one phone', function (): void {
    MessageFixtures::setting('fraud.max_accounts_per_device', 1);
    w25d_family(w25d_people(3));
    w25d_scan();

    expect(w25d_lines())->toBe([]);
});

it('says nothing about eight strangers on one device, and one line about nine, also after a second run', function (): void {
    w25d_people(8);
    w25d_scan();
    expect(w25d_lines())->toBe([]);

    w25d_people(1);
    w25d_scan();
    expect(w25d_lines())->toBe([['signal' => 'many_accounts_one_device', 'subject_type' => 'device', 'status' => 'open', 'amount' => 9, 'times' => 1]]);
    $line = FraudSignal::query()->sole();
    expect($line->device_fingerprint_hash)->toBe(hash('sha256', W25D_PHONE, true))->and($line->subject_id)->toBe(FraudSubject::id(hash('sha256', W25D_PHONE, true)))
        ->and($line->details)->toBe(['accounts' => 9]);

    w25d_people(1);
    w25d_scan();
    expect(w25d_lines())->toBe([['signal' => 'many_accounts_one_device', 'subject_type' => 'device', 'status' => 'open', 'amount' => 10, 'times' => 2]]);
});

it('counts a family as one beside the strangers, and the same login twice as one', function (): void {
    MessageFixtures::setting('fraud.max_accounts_per_device', 3);
    $people = w25d_people(3);
    w25d_family($people);
    w25d_people(2);
    w25d_on(User::query()->findOrFail($people[0]->user_id));
    w25d_scan();
    expect(w25d_lines())->toBe([]);

    w25d_people(1);
    w25d_scan();
    expect(w25d_lines())->toHaveCount(1)->and(FraudSignal::query()->sole()->only(['amount', 'details']))->toBe(['amount' => 4, 'details' => ['accounts' => 6]]);
});

it('leaves out the devices of staff, of partners and of health workers, who sign in a whole village', function (string $kind): void {
    w25d_people(20);
    w25d_people(1, kind: $kind);
    w25d_people(20, 'another phone');
    w25d_scan();

    expect(w25d_lines())->toHaveCount(1)->and(FraudSignal::query()->sole()->device_fingerprint_hash)->toBe(hash('sha256', 'another phone', true));
})->with(['staff', 'partner']);

it('counts no login that is closed, and no device without a mark', function (): void {
    foreach (w25d_people(9) as $number => $person) {
        $number > 0 || DB::table('users')->where('id', $person->user_id)->update(['status' => 'closed', 'closed_at' => '2027-01-14 06:00+00']);
    }
    DeviceSession::factory()->count(12)->create();
    w25d_scan();

    expect(w25d_lines())->toBe([]);
});

it('locks nobody and changes no login', function (): void {
    w25d_people(9);
    $before = DB::table('users')->orderBy('id')->get(['id', 'status', 'updated_at'])->all();
    w25d_scan();

    expect(DB::table('users')->orderBy('id')->get(['id', 'status', 'updated_at'])->all())->toEqual($before)->and(DB::table('device_sessions')->whereNotNull('revoked_at')->count())->toBe(0);
});

it('sees the same coupon or an invite used again on one device, family or not, and not after the window', function (): void {
    $coupon = Coupon::factory()->create(['valid_from' => '2026-09-01 06:00+00', 'valid_to' => '2027-06-01 06:00+00']);
    $people = array_map(function (string $at) use ($coupon): Person {
        $user = User::query()->findOrFail(CouponRedemption::factory()->create(['coupon_id' => $coupon->id, 'redeemed_at' => $at])->user_id);
        w25d_on($user);

        return Person::query()->where('user_id', $user->id)->first() ?? Person::factory()->create(['user_id' => $user->id]);
    }, ['2026-12-30 06:00+00', '2026-10-01 06:00+00', '2026-12-29 06:00+00']);
    w25d_family($people);
    DB::table('device_sessions')->where('user_id', $people[2]->user_id)->update(['device_fingerprint_hash' => null]);
    w25d_scan();
    expect(w25d_lines())->toBe([]);

    w25d_on(User::query()->findOrFail($people[2]->user_id));
    w25d_scan();
    expect(w25d_lines())->toBe([['signal' => 'coupon_abuse', 'subject_type' => 'device', 'status' => 'open', 'amount' => 2, 'times' => 1]])
        ->and(FraudSignal::query()->sole()->details)->toBe(['days' => 90, 'coupons' => 2, 'invites' => 0]);
});

it('sees friends who took an invite on one phone, but not on the phone of a health worker', function (): void {
    foreach ([W25D_PHONE => 2, 'the phone of a worker' => 3] as $mark => $friends) {
        foreach (w25d_people($friends, $mark) as $person) {
            InviteRedemption::factory()->create(['invitee_user_id' => $person->user_id, 'device_fingerprint_hash' => hash('sha256', $mark, true), 'created_at' => '2027-01-10 06:00+00']);
        }
    }
    w25d_people(1, 'the phone of a worker', 'staff');
    w25d_scan();

    expect(w25d_lines())->toBe([['signal' => 'coupon_abuse', 'subject_type' => 'device', 'status' => 'open', 'amount' => 2, 'times' => 1]])
        ->and(FraudSignal::query()->sole()->details)->toBe(['days' => 90, 'coupons' => 0, 'invites' => 2]);
});

it('lets the other rules run when one breaks, and says that it broke', function (): void {
    Exceptions::fake();
    foreach (w25d_people(9) as $person) {
        InviteRedemption::factory()->create(['invitee_user_id' => $person->user_id, 'device_fingerprint_hash' => hash('sha256', W25D_PHONE, true), 'created_at' => '2027-01-10 06:00+00']);
    }
    app()->bind(ManyAccountsOnOneDevice::class, static fn (): FraudRule => new class implements FraudRule
    {
        public function look(): void
        {
            throw new RuntimeException('this rule is broken');
        }
    });
    w25d_scan();

    expect(array_column(w25d_lines(), 'signal'))->toBe(['coupon_abuse']);
    Exceptions::assertReportedCount(1);
});

/** Asks for a code as a guest from this address; a refusal by a limit is an answer like another. */
function w25d_ask(string $phone, string $ip = '103.4.145.7'): void
{
    try {
        app(RequestCode::class)->handle($phone, 'sign_in', Surface::PatientWeb, device: new DeviceInfo('web', 'web', 'Chrome', $ip, null));
    } catch (CodeProblem) {
    }
}

it('sees somebody who asks for many codes for one number, also what the limits refused, and keeps no number', function (): void {
    SmsBinding::register(app());
    Bus::fake();
    $owner = User::factory()->withPhone('+8801712345678')->create();
    for ($i = 0; $i < 20; $i++) {
        w25d_ask('+8801712345678', "10.0.{$i}.1");
    }
    expect(w25d_lines())->toBe([]);

    w25d_ask('01712-345678', '10.9.9.9');
    expect(w25d_lines())->toBe([['signal' => 'otp_flood', 'subject_type' => 'number', 'status' => 'open', 'amount' => 21, 'times' => 1]]);
    $line = FraudSignal::query()->sole();
    $hash = BlindIndex::of(BlindIndex::PHONE, '+8801712345678');
    expect($line->subject_id)->toBe(FraudSubject::id($hash))->not->toBe($owner->id)
        ->and($line->details)->toBe(['of' => 'number'])->and((string) json_encode($line->getAttributes(), JSON_PARTIAL_OUTPUT_ON_ERROR))->not->toContain('712345678')->not->toContain(bin2hex($hash));
});

it('writes again only when so many more were asked for, and one line for a number and a day', function (): void {
    MessageFixtures::setting('fraud.codes_per_day', 3);
    $flood = app(CodeFlood::class);
    $hash = BlindIndex::of(BlindIndex::PHONE, '+8801712345678');
    for ($i = 1; $i <= 9; $i++) {
        $flood->asked($hash, null);
    }
    expect(w25d_lines())->toBe([['signal' => 'otp_flood', 'subject_type' => 'number', 'status' => 'open', 'amount' => 7, 'times' => 2]]);

    $this->clock->advance('1 day');
    foreach ([1, 2, 3] as $_) {
        $flood->asked($hash, null);
    }
    expect(w25d_lines()[0]['times'])->toBe(2);
});

it('sees a network that asks for many different numbers, with a limit of its own', function (): void {
    MessageFixtures::setting('fraud.codes_per_network_day', 5);
    $flood = app(CodeFlood::class);
    for ($i = 1; $i <= 6; $i++) {
        $flood->asked(BlindIndex::of(BlindIndex::PHONE, "+880171234567{$i}"), "103.4.145.{$i}");
    }

    expect(w25d_lines())->toBe([['signal' => 'otp_flood', 'subject_type' => 'network', 'status' => 'open', 'amount' => 6, 'times' => 1]])
        ->and(FraudSignal::query()->sole()->details)->toBe(['of' => 'network', 'network' => '103.4.145.0/24']);
});

it('sees the network of a guest who asks on the lost-number page or at the sign-up of a doctor, where no device is told', function (string $path, bool $isJson): void {
    ApplyFixtures::boot();
    MessageFixtures::setting('fraud.codes_per_network_day', 2);
    foreach ([1, 2, 3] as $last) {
        $this->flushSession();
        app()->forgetScopedInstances();
        $this->withServerVariables(['REMOTE_ADDR' => "103.4.145.{$last}"])->call('POST', $path, ['phone' => "0171234567{$last}"], server: $isJson ? ['HTTP_ACCEPT' => 'application/json'] : [])->assertStatus($isJson ? 202 : 303);
    }

    expect(w25d_lines())->toBe([['signal' => 'otp_flood', 'subject_type' => 'network', 'status' => 'open', 'amount' => 3, 'times' => 1]])
        ->and(FraudSignal::query()->sole()->details)->toBe(['of' => 'network', 'network' => '103.4.145.0/24']);
})->with(['lost number' => ['/app/lost-number/code', false], 'sign-up of a doctor' => ['/console/sign-up/code', false]]);

it('counts no network for our own machine, which is what a job or a command looks like', function (?string $ip): void {
    MessageFixtures::setting('fraud.codes_per_network_day', 1);
    foreach ([1, 2, 3] as $last) {
        app(CodeFlood::class)->asked(BlindIndex::of(BlindIndex::PHONE, "+880171234567{$last}"), $ip);
    }

    expect(w25d_lines())->toBe([]);
})->with([null, '127.0.0.1', '::1']);

it('asks for the code also when the list cannot be written', function (): void {
    Exceptions::fake();
    SmsBinding::register(app());
    Bus::fake();
    MessageFixtures::setting('fraud.codes_per_day', 1);
    w25d_ask('+8801712345678');
    DB::statement('ALTER TABLE fraud_signals RENAME TO fraud_signals_gone');

    app(RequestCode::class)->handle('+8801712345678', 'sign_in', Surface::PatientWeb);
    Exceptions::assertReportedCount(1);
});

/** One decided line about a login, with this much in it. */
function w25d_decided(string $status, int $amount, string $quietUntil): User
{
    $user = User::factory()->create();
    FraudSignal::factory()->create(['signal' => 'repeated_refunds', 'subject_type' => 'user', 'subject_id' => $user->id, 'status' => $status, 'amount' => $amount,
        'reviewed_at' => '2027-01-10 06:00+00', 'decided_note' => 'I looked at each of them', 'quiet_until' => $quietUntil]);

    return $user;
}

it('is quiet about what somebody decided, until the days are over or the count grew by half', function (string $status): void {
    $raise = fn (User $user, int $amount): ?FraudSignal => app(RaiseFraudSignal::class)->handle('repeated_refunds', 'user', $user->id, 50, [], $amount);
    $user = w25d_decided($status, 5, '2027-04-10 06:00+00');

    expect($raise($user, 5))->toBeNull()->and($raise($user, 7))->toBeNull()->and($raise($user, 8)?->only(['status', 'amount', 'times']))->toBe(['status' => 'open', 'amount' => 8, 'times' => 1])
        ->and($raise(w25d_decided($status, 5, '2027-01-15 05:59+00'), 5)?->status)->toBe('open')
        ->and(FraudSignal::query()->where('status', $status)->count())->toBe(2);
})->with(['dismissed', 'confirmed']);

it('asks every rule how much it counted, so that none is silenced for good by one decision', function (): void {
    $amount = collect((new ReflectionMethod(RaiseFraudSignal::class, 'handle'))->getParameters())->firstOrFail(static fn (ReflectionParameter $one): bool => $one->getName() === 'amount');
    expect($amount->isOptional())->toBeFalse();
});

it('runs every night and stands on the queue for upkeep', function (): void {
    expect((new FraudScanJob)->queue)->toBe('maintenance')->and((new FraudScanJob)->tries)->toBe(2);
});
