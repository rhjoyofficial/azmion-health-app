<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Actions\Payouts\StopPayouts;
use App\Modules\Payments\Actions\Withdrawals\LastPayout;
use App\Modules\Payments\Contracts\PayoutAccount;
use App\Modules\Payments\Jobs\WipePayoutAccountsJob;
use App\Modules\Payments\Models\MoneyApproval;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/*
 * The account of a doctor who has left was wrong or is closed (plan-WP-13, "Departures of WP-13c"): finance types the new one and says how the
 * person was checked, a second person agrees, the waiting time runs, and the doctor hears of it at the number we already had.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    (new NotificationTemplateSeeder)->run();
    [$this->one, $this->two, $this->admin] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two'), OfficeFixtures::office(['ADM'], 'Admin Three')];
    $this->doctor = Earn::doctor(3000);
    $this->login = Earn::login($this->doctor);
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'left', 'is_bookable' => false]);
    $this->ask = function (?User $by = null, string $number = '9999988888777'): string {
        app()->forgetScopedInstances();

        return app(LeftAccount::class)->ask($by ?? $this->one, $this->doctor, new PayoutAccount(PayoutAccount::BANK, 'Dr Test', 'Other Bank', 'Mirpur', $number), 'The doctor came in and showed the NID card.')->id;
    };
    $this->answer = function (User $by, string $id, bool $agrees = true): void {
        app()->forgetScopedInstances();
        app(DecideApproval::class)->handle($by, $id, $agrees);
        Pay::commitChecks();
    };
    $this->number = fn (): ?string => PayoutAccount::read(Doctor::query()->findOrFail($this->doctor)->payout_account_enc)?->number;
    $this->problem = fn (Closure $do): string => Pay::problem($do)->problem;
});

it('changes nothing until a second person agrees', function (string $second): void {
    $id = ($this->ask)();
    expect(($this->number)())->toBe(Earn::NUMBER);

    ($this->answer)($this->{$second}, $id);
    expect(($this->number)())->toBe('9999988888777')->and(DB::table('audit_logs')->where('action', 'doctor.payout_account_changed')->where('subject_id', $this->doctor)->count())->toBe(1);
})->with(['another person of finance' => 'two', 'an admin' => 'admin']);

it('leaves the account as it was when the second person says no', function (): void {
    ($this->answer)($this->two, ($this->ask)(), false);

    expect(($this->number)())->toBe(Earn::NUMBER)->and(MoneyApproval::query()->sole()->account_enc)->toBeNull();
});

it('keeps the number encrypted while it waits, takes it out with the answer, and writes it nowhere else', function (): void {
    $id = ($this->ask)();
    $raw = DB::table('money_approvals')->where('id', $id)->value('account_enc');
    expect($raw)->toBeString()->not->toContain('9999988888777');

    ($this->answer)($this->two, $id);
    expect(DB::table('money_approvals')->where('id', $id)->value('account_enc'))->toBeNull();
    foreach (['audit_logs' => ['before', 'after', 'reason'], 'money_approvals' => ['payload', 'reason'], 'notifications' => ['title', 'data']] as $table => $columns) {
        expect(DB::table($table)->get($columns)->toJson())->not->toContain('9999988888777')->not->toContain('Other Bank');
    }
});

it('starts the waiting time of a new account, then the last payout goes to it', function (): void {
    ($this->answer)($this->two, ($this->ask)());
    $last = fn () => app(LastPayout::class)->ask($this->one, $this->doctor, 'The doctor left in December.');
    expect(($this->problem)($last))->toBe('payout_account_new');

    $this->clock->advance('10 days');
    expect($last()->status)->toBe('pending');
});

it('tells the doctor by SMS at the number we already had, without the number of the account', function (): void {
    ($this->answer)($this->two, ($this->ask)());

    $sms = DB::table('message_logs')->where('user_id', $this->login->id)->where('channel', 'sms')->where('template_key', 'security.payout_account_changed');
    expect($sms->count())->toBe(1)->and(DB::table('notifications')->where('user_id', $this->login->id)->where('template_key', 'security.payout_account_changed')->count())->toBe(1);
});

it('is only for a doctor who has left: the others change it themselves', function (): void {
    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'approved']);

    expect(($this->problem)(fn () => ($this->ask)()))->toBe('doctor_works_here');
});

it('is refused for the account that is there, and while the office has to speak to the doctor first', function (): void {
    $same = fn () => app(LeftAccount::class)->ask($this->one, $this->doctor, new PayoutAccount(PayoutAccount::BANK, 'Dr Test', 'City Bank', 'Dhanmondi', Earn::NUMBER), 'The doctor came in and showed the NID card.');
    expect(($this->problem)($same))->toBe('left_account_same');

    $id = ($this->ask)();
    app(StopPayouts::class)->afterRecovery($this->doctor);
    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('payout_on_hold')->and(($this->number)())->toBe(Earn::NUMBER);
});

it('takes three people: who asks, who agrees, whose account it is', function (): void {
    $id = ($this->ask)();
    expect(($this->problem)(fn () => ($this->answer)($this->one, $id)))->toBe('second_person_same');
    ($this->answer)($this->two, $id, false);

    Pay::samePhone($this->two, $this->login);
    expect(($this->problem)(fn () => ($this->ask)($this->two)))->toBe('own_money');
    $id = ($this->ask)();
    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('own_money')->and(($this->number)())->toBe(Earn::NUMBER);
});

it('does not count when the account was changed since the question', function (): void {
    $id = ($this->ask)();
    Earn::account($this->doctor, '7777766666555', daysAgo: 5);

    expect(($this->problem)(fn () => ($this->answer)($this->two, $id)))->toBe('nothing_waits')->and(($this->number)())->toBe('7777766666555');
});

it('does not keep the number of a question that nobody answered', function (): void {
    $id = ($this->ask)();
    $this->clock->advance('8 days');
    app()->call([new WipePayoutAccountsJob, 'handle']);

    expect(MoneyApproval::query()->findOrFail($id)->only(['status', 'account_enc']))->toBe(['status' => 'expired', 'account_enc' => null]);
    // And a new question can be asked.
    expect(($this->ask)())->not->toBe($id);
});
