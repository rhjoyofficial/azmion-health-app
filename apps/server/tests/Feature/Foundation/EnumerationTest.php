<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\RateLimits;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MessageFixtures;

// plan-WP-07 decision 7, R3, at the Action level (group C adds the HTTP body, status and header part): the answer to
// a code request and to a wrong code is the same for an existing, missing, locked and wrong-kind account; rows are
// written only where the plan says, and the per-phone limit counts every request alike.

beforeEach(function (): void {
    $this->seed(SettingDefinitionSeeder::class);
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    SmsBinding::register(app());
    RateLimits::register();
    $this->phone = '+8801712345678';
    $this->hash = BlindIndex::of(BlindIndex::PHONE, $this->phone);
});

/** The account behind the phone for one case: existing (active, right kind), missing, locked, or of another kind. */
function codesEnumAccount(string $case, string $kind, string $phone): void
{
    match ($case) {
        'existing' => User::factory()->withPhone($phone)->kind($kind)->create(),
        'locked' => User::factory()->withPhone($phone)->kind($kind)->create(['status' => 'locked']),
        'wrong kind' => User::factory()->withPhone($phone)->kind($kind === 'patient' ? 'doctor' : 'patient')->create(),
        'missing' => null,
    };
}

/** What the caller can observe from one code request: the returned answer or the refusal, nothing else. */
function codesEnumAnswer(Surface $surface, string $phone): array
{
    try {
        $answer = app(RequestCode::class)->handle($phone, 'sign_in', $surface);

        return ['ok', $answer->purpose->value, $answer->surface->value];
    } catch (CodeProblem $problem) {
        return ['refused', $problem->status, $problem->problemCode];
    }
}

$cases = ['existing', 'missing', 'locked', 'wrong kind'];

it('answers a staff-side code request the same for every account case and writes a code only for an active account (R3)', function (Surface $surface, string $kind) use ($cases): void {
    $answers = [];
    $written = [];
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, $kind, $phone);
        $answers[$case] = codesEnumAnswer($surface, $phone);
        $written[$case] = OtpCode::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count()
            + MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count();
    }

    expect(array_unique(array_map(serialize(...), $answers)))->toHaveCount(1)
        ->and($answers['existing'])->toBe(['ok', 'staff_sign_in', $surface->value])
        ->and($written)->toBe(['existing' => 2, 'missing' => 0, 'locked' => 0, 'wrong kind' => 0]);
})->with([
    'console' => [Surface::Console, 'doctor'],
    'admin' => [Surface::Admin, 'staff'],
    'doctor app' => [Surface::DoctorApp, 'doctor'],
]);

it('queues the same delivery job for every staff-side case, so no timing depends on a lookup (R3)', function () use ($cases): void {
    Queue::fake();
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, 'staff', $phone);
        codesEnumAnswer(Surface::Admin, $phone);
    }

    Queue::assertPushed(DeliverCode::class, 4);
});

it('sends a patient-side code in every case, so sign-up stays open and the answer leaks nothing (decision 7)', function () use ($cases): void {
    $answers = [];
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, 'patient', $phone);
        $answers[$case] = codesEnumAnswer(Surface::PatientWeb, $phone);
        expect(OtpCode::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count())->toBe(1);
    }

    expect(array_unique(array_map(serialize(...), $answers)))->toHaveCount(1);
});

it('answers the same for every number when the pot of its codes is empty (plan-WP-15 decision 6)', function (string $pot, Surface $surface, string $kind) use ($cases): void {
    MessageFixtures::parts([$pot => 0]);
    $answers = [];
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, $kind, $phone);
        $answers[$case] = codesEnumAnswer($surface, $phone);
    }

    expect(array_unique(array_map(serialize(...), $answers)))->toHaveCount(1)->and($answers['missing'][0])->toBe('ok');
})->with(['code_staff', 'code_known', 'code_new'])->with([
    'console' => [Surface::Console, 'doctor'],
    'admin' => [Surface::Admin, 'staff'],
    'patient web' => [Surface::PatientWeb, 'patient'],
]);

it('hits the per-phone limit after the same number of requests in every case (R3)', function (Surface $surface, string $kind) use ($cases): void {
    $refusedAt = [];
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, $kind, $phone);
        for ($n = 1; $n <= 7; $n++) {
            if (codesEnumAnswer($surface, $phone)[0] === 'refused') {
                $refusedAt[$case] = $n;
                break;
            }
        }
    }

    expect($refusedAt)->toBe(['existing' => 6, 'missing' => 6, 'locked' => 6, 'wrong kind' => 6]);
})->with([
    'console' => [Surface::Console, 'doctor'],
    'admin' => [Surface::Admin, 'staff'],
    'patient web' => [Surface::PatientWeb, 'patient'],
]);

it('answers a wrong staff-side code the same whether a code exists or not (R3: no tries left on staff surfaces)', function (Surface $surface, string $kind) use ($cases): void {
    $answers = [];
    foreach ($cases as $i => $case) {
        $phone = '+88017123456'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        codesEnumAccount($case, $kind, $phone);
        app(RequestCode::class)->handle($phone, 'sign_in', $surface);
        $check = app(VerifyCode::class)->handle($phone, 'sign_in', $surface, '000000');
        // A code that happens to be 000000 would pass: compare only the failure shape.
        $problem = $check->passed ? null : $check->problem();
        $answers[$case] = $problem === null ? 'passed' : [$problem->status, $problem->problemCode, $problem->extensions, $problem->headers];
    }

    $answers = array_filter($answers, fn (mixed $answer): bool => $answer !== 'passed');
    expect(array_unique(array_map(serialize(...), $answers)))->toHaveCount(1)
        ->and(array_values($answers)[0])->toBe([422, 'code_invalid', [], []]);
})->with([
    'console' => [Surface::Console, 'doctor'],
    'admin' => [Surface::Admin, 'staff'],
]);

it('refuses a bad number or purpose before anything about the account is known', function (string $case): void {
    codesEnumAccount($case, 'staff', $this->phone);

    expect(fn () => app(RequestCode::class)->handle('0171234567', 'sign_in', Surface::Admin))->toThrow(CodeProblem::class, 'phone_invalid')
        ->and(fn () => app(RequestCode::class)->handle($this->phone, 'consent_proof', Surface::Admin))->toThrow(CodeProblem::class, 'purpose_not_allowed');
})->with(['existing', 'missing', 'locked', 'wrong kind']);
