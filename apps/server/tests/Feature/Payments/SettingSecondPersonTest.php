<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\StepUpRequired;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Payments\Actions\Approvals\DecideSettingValue;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FactorsFixtures;

uses(RefreshDatabase::class);

/*
 * The threshold of the second person needs a second person itself (plan-WP-13 decision 47): else one person lifts the limit and then
 * pays alone.
 */

const PAY13_LIMIT = 'money.two_person_threshold_taka';

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    FactorsFixtures::boot();
    $this->ann = FactorsFixtures::user(['ADM']);
    $this->ben = FactorsFixtures::user(['ADM']);
    $this->rights = PermissionKeys::all();
});

/** Signed in here with a fresh second step. */
function pay13_as(User $user): User
{
    app()->forgetScopedInstances();
    FactorsFixtures::permissions(test()->rights);
    test()->actingAs($user);
    FactorsFixtures::device($user, CarbonImmutable::now());

    return $user;
}

function pay13_change(User $user, mixed $value, ?string $from = null): void
{
    pay13_as($user);
    app(SettingsService::class)->set(PAY13_LIMIT, $value, SettingScope::global(), 'The limit is too low.', $from === null ? null : CarbonImmutable::parse($from));
}

function pay13_decide(User $user, bool $agrees = true): MoneyApproval
{
    pay13_as($user);

    return app(DecideSettingValue::class)->handle($user, MoneyApproval::query()->orderByDesc('id')->firstOrFail()->id, $agrees);
}

function pay13_limit(): int
{
    app()->forgetScopedInstances();

    return app(SettingsService::class)->int(PAY13_LIMIT);
}

it('keeps the change as a request and changes nothing until another person agrees', function (): void {
    expect(fn () => pay13_change($this->ann, 5000))->toThrow(InvalidSettingValue::class, 'a second person must agree');
    $request = MoneyApproval::query()->sole();
    expect(pay13_limit())->toBe(2000)->and(DB::table('setting_changes')->where('key', PAY13_LIMIT)->count())->toBe(0)
        ->and($request->only(['kind', 'status', 'requested_by', 'reason', 'payload']))->toEqual(['kind' => 'setting_value', 'status' => 'pending',
            'requested_by' => $this->ann->id, 'reason' => 'The limit is too low.', 'payload' => ['key' => PAY13_LIMIT, 'value' => 5000]]);

    // Whoever asked cannot agree, and a second request does not take the place of the first.
    expect(fn () => pay13_decide($this->ann))->toThrow(PaymentProblem::class, 'second_person_same')
        ->and(fn () => pay13_change($this->ben, 9000))->toThrow(InvalidSettingValue::class, 'waits for a second person already')
        ->and(pay13_limit())->toBe(2000);

    pay13_decide($this->ben);
    expect(pay13_limit())->toBe(5000)->and((array) DB::table('setting_changes')->where('key', PAY13_LIMIT)->sole(['changed_by', 'reason']))
        ->toBe(['changed_by' => $this->ben->id, 'reason' => 'The limit is too low.'])
        ->and(DB::table('audit_logs')->whereIn('action', ['money_approval.asked', 'money_approval.approved', 'setting.changed'])->count())->toBe(3)
        ->and(fn () => pay13_decide($this->ben))->toThrow(PaymentProblem::class, 'nothing_waits');
});

it('keeps the value when the second person says no, and then somebody may ask again', function (): void {
    expect(fn () => pay13_change($this->ann, 5000))->toThrow(InvalidSettingValue::class);
    pay13_decide($this->ben, agrees: false);
    expect(pay13_limit())->toBe(2000)->and(fn () => pay13_change($this->ann, 3000))->toThrow(InvalidSettingValue::class, 'a second person must agree');
});

it('forgets a request after seven days', function (): void {
    expect(fn () => pay13_change($this->ann, 5000))->toThrow(InvalidSettingValue::class);
    $this->clock->advance('7 days');
    expect(fn () => pay13_decide($this->ben))->toThrow(PaymentProblem::class, 'nothing_waits')->and(pay13_limit())->toBe(2000)
        ->and(fn () => pay13_change($this->ben, 3000))->toThrow(InvalidSettingValue::class, 'a second person must agree')
        ->and(MoneyApproval::query()->orderBy('id')->pluck('status')->all())->toBe(['expired', 'pending']);
});

it('is never saved for a later day, and asks for a reason that says something', function (): void {
    expect(fn () => pay13_change($this->ann, 5000, '2027-01-20 06:00:00'))->toThrow(InvalidSettingValue::class, 'takes effect now only');
    pay13_as($this->ann);
    expect(fn () => app(SettingsService::class)->set(PAY13_LIMIT, 5000, SettingScope::global(), 'why not'))->toThrow(InvalidSettingValue::class, 'needs a reason of at least 10 letters')
        ->and(MoneyApproval::query()->count())->toBe(0);
});

it('asks the second person for the right and the fresh second step as well', function (): void {
    expect(fn () => pay13_change($this->ann, 5000))->toThrow(InvalidSettingValue::class);
    pay13_as($this->ben);
    DB::table('device_sessions')->update(['step_up_at' => null]);
    app()->forgetScopedInstances();
    FactorsFixtures::permissions($this->rights);
    $id = MoneyApproval::query()->sole()->id;
    expect(fn () => app(DecideSettingValue::class)->handle($this->ben, $id, true))->toThrow(StepUpRequired::class);

    $this->rights = array_values(array_diff(PermissionKeys::all(), ['settings.edit']));
    expect(fn () => pay13_decide($this->ben))->toThrow(AuthorizationException::class)
        ->and(MoneyApproval::query()->sole()->status)->toBe('pending')->and(pay13_limit())->toBe(2000);
});

it('opens nothing by calling the open door without an agreement', function (): void {
    pay13_as($this->ann);
    expect(fn () => app(SettingsService::class)->agreedByTwo()->set(PAY13_LIMIT, 5000, SettingScope::global(), 'The limit is too low.'))
        ->toThrow(QueryException::class, 'needs the agreement of a second person in the same transaction');
});

it('changes nothing for somebody who asked and may not any more, but takes a no', function (string $what): void {
    expect(fn () => pay13_change($this->ann, 5000))->toThrow(InvalidSettingValue::class);
    if ($what === 'locked') {
        DB::table('users')->where('id', $this->ann->id)->update(['status' => 'locked']);
    }
    $id = MoneyApproval::query()->sole()->id;
    $decide = function (bool $agrees) use ($what, $id): MoneyApproval {
        pay13_as($this->ben);
        if ($what === 'the right was taken away') {
            app()->instance(PermissionLookup::class, new class($this->ann->id) implements PermissionLookup
            {
                public function __construct(private readonly string $without) {}

                public function permissionsFor(User $user): array
                {
                    return $user->id === $this->without ? [] : PermissionKeys::all();
                }
            });
        }

        return app(DecideSettingValue::class)->handle($this->ben, $id, $agrees);
    };

    expect(fn () => $decide(true))->toThrow(PaymentProblem::class, 'asker_may_not')->and(pay13_limit())->toBe(2000)
        ->and(MoneyApproval::query()->sole()->status)->toBe('pending')->and($decide(false)->status)->toBe('refused')->and(pay13_limit())->toBe(2000);
})->with(['the right was taken away', 'locked']);
