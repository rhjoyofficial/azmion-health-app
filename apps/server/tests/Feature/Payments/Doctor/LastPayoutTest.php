<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * A doctor who has left cannot ask for money any more (plan-WP-13, "Departures of WP-13c"): finance starts the payout of what is ready, a second
 * person agrees, and from there it goes the way of every withdrawal. Only to the account on file, and the doctor hears of it.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->one, $this->two, $this->admin] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), OfficeFixtures::office(['ADM'], 'Admin Three')];
    $this->doctor = Earn::doctor(3000);
    Earn::login($this->doctor);
    $this->leaves = fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['status' => 'left', 'is_bookable' => false]);
    $this->ask = function (?User $by = null): string {
        app()->forgetScopedInstances();

        return app(LastPayout::class)->ask($by ?? $this->one, $this->doctor, 'The doctor left in December.')->id;
    };
    $this->answer = function (User $by, string $id, bool $agrees = true): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($by, $id, $agrees);
        Pay::commitChecks();
    };
    $this->problem = fn (Closure $do): string => Pay::problem($do)->problem;
});

it('puts all that is ready into an approved withdrawal once a second person agrees', function (string $second): void {
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    expect(WithdrawalRequest::query()->exists())->toBeFalse()->and(Earn::books($this->doctor))->toBe([0, 3000, 0]);

    ($this->answer)($this->{$second}, $id);

    expect(WithdrawalRequest::query()->sole()->only(['doctor_id', 'amount_taka', 'status', 'decided_by']))->toBe(['doctor_id' => $this->doctor, 'amount_taka' => 3000, 'status' => 'approved', 'decided_by' => $this->{$second}->id])
        ->and(Earn::books($this->doctor))->toBe([0, 0, 3000]);
})->with(['another person of finance' => 'two', 'an admin' => 'admin']);

it('goes into a batch and to the bank like every other withdrawal', function (): void {
    ($this->leaves)($this->doctor);
    ($this->answer)($this->two, ($this->ask)());

    expect(Earn::sent($this->one, $this->two, WithdrawalRequest::query()->sole())->refresh()->account_last4)->toBe('0123');
});

it('leaves everything as it was when the second person says no', function (): void {
    ($this->leaves)($this->doctor);
    ($this->answer)($this->two, ($this->ask)(), false);

    expect(WithdrawalRequest::query()->exists())->toBeFalse()->and(Earn::books($this->doctor))->toBe([0, 3000, 0]);
});

it('is only for a doctor who has left: the others ask themselves', function (): void {
    expect(($this->problem)(fn () => ($this->ask)()))->toBe('doctor_works_here')
        ->and(fn () => app(LastPayout::class)->ask($this->one, (string) Str::uuid7(), 'The doctor left in December.'))->toThrow(NotFoundHttpException::class);
});

it('is refused while the doctor may not be paid', function (string $problem, Closure $happens): void {
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    $happens($this->doctor, $this->two);

    // Asked again at the answer: what was true at the question may not be true now.
    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe($problem)->and(WithdrawalRequest::query()->where('status', 'approved')->exists())->toBeFalse();
    ($this->answer)($this->two, $id, false);
    expect(($this->problem)(fn () => ($this->ask)()))->toBe($problem);
})->with([
    'the payouts are stopped' => ['payout_on_hold', fn (string $doctor, User $by) => app(StopPayouts::class)->byHand($by, $doctor, 'A strange call came in')],
    'the account is new' => ['payout_account_new', fn (string $doctor) => Earn::account($doctor, '9999999999', daysAgo: 1)],
    'there is no account' => ['payout_no_account', fn (string $doctor) => DB::table('doctors')->where('id', $doctor)->update(['payout_account_enc' => null])],
    'less than the smallest payout is left' => ['last_payout_too_small', fn (string $doctor) => Earn::ready($doctor, -2001)],
    'a withdrawal is open already' => ['last_payout_open', fn (string $doctor) => WithdrawalRequest::factory()->create(['doctor_id' => $doctor, 'amount_taka' => 1000, 'available_at_request_taka' => 3000, 'minimum_taka_snapshot' => 1000])],
]);

it('pays what the two agreed on, and needs a new question when a refund took from it', function (): void {
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    Earn::ready($this->doctor, 500);
    ($this->answer)($this->two, $id);
    expect(Earn::books($this->doctor))->toBe([0, 500, 3000]);

    $this->doctor = Earn::doctor(3000);
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    Earn::ready($this->doctor, -100);
    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('nothing_waits');
});

it('does not count for another account than the one that was looked at', function (): void {
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    // Changed, and its waiting time is over.
    Earn::account($this->doctor, '9999999999', daysAgo: 5);

    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('nothing_waits');
});

it('takes three people: who asks, who agrees, who gets it', function (): void {
    ($this->leaves)($this->doctor);
    $id = ($this->ask)();
    expect(($this->problem)(fn () => ($this->answer)($this->one, $id)))->toBe('second_person_same');
    ($this->answer)($this->two, $id, false);

    Pay::samePhone($this->two, Earn::login($this->doctor));
    expect(($this->problem)(fn () => ($this->ask)($this->two)))->toBe('own_money');
    $id = ($this->ask)();
    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('own_money');
});

it('tells the doctor by SMS and in the app, without the sum, because the page of earnings is closed to them', function (): void {
    ($this->leaves)($this->doctor);
    ($this->answer)($this->two, ($this->ask)());
    $told = fn (): array => DB::table('message_logs')->where('user_id', Earn::login($this->doctor)->id)->orderBy('created_at')->orderBy('id')->pluck('template_key')->unique()->values()->all();
    expect($told())->toBe(['doctor.last_payout_agreed']);

    Earn::sent($this->one, $this->two, WithdrawalRequest::query()->sole());
    expect(DB::table('notifications')->where('user_id', Earn::login($this->doctor)->id)->where('template_key', 'like', 'doctor.withdrawal%')->exists())->toBeFalse();
});
