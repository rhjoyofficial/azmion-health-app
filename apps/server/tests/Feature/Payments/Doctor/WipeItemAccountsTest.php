<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Jobs\WipePayoutAccountsJob;
use App\Modules\Payments\Models\PayoutItem;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\DoctorMoneyFixtures as Earn;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;

/* The account a doctor was paid on does not stay with the payout for ever (plan-WP-13 decision 48). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->one, $this->two] = [OfficeFixtures::office(['FIN'], 'Finance One'), OfficeFixtures::office(['FIN'], 'Finance Two')];
    $this->doctor = Earn::doctor(3000);
    $this->item = Earn::sent($this->one, $this->two, Earn::approved($this->one, $this->doctor, 1000));
    $this->run = static fn () => app()->call([new WipePayoutAccountsJob, 'handle']);
    $this->left = static fn (PayoutItem $item): array => array_values((array) DB::table('payout_items')->where('id', $item->id)->selectRaw('account_enc IS NOT NULL AS account, account_last4')->first());
});

it('is wiped so many days after the item was marked, and the last four digits stay', function (): void {
    $last4 = substr(Earn::NUMBER, -4);
    app(PayItem::class)->handle($this->one, $this->item->id, 'BANK-1');
    $this->clock->advance('89 days');
    ($this->run)();
    expect(($this->left)($this->item))->toBe([true, $last4]);

    $this->clock->advance('1 day');
    ($this->run)();
    expect(($this->left)($this->item))->toBe([false, $last4]);
    expect((array) DB::table('deletion_logs')->where('data_type', 'payout_items')->sole())->toMatchArray(['record_id' => $this->item->id, 'person_id' => null,
        'method' => 'anonymised', 'trigger' => 'retention', 'rule_key' => 'retention.payout_accounts.days', 'rule_value' => '90']);

    ($this->run)();
    expect(DB::table('deletion_logs')->where('data_type', 'payout_items')->count())->toBe(1);
});

it('stays while the money waits to be sent, however long', function (): void {
    $this->clock->advance('400 days');
    ($this->run)();
    expect(($this->left)($this->item)[0])->toBeTrue()->and(DB::table('deletion_logs')->where('data_type', 'payout_items')->count())->toBe(0);
});

it('stays while a patient with the number of the doctor is under a legal hold, and goes after it', function (): void {
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf(User::query()->findOrFail(DB::table('doctors')->where('id', $this->doctor)->value('user_id')));
    $hold = LegalHold::factory()->create(['person_id' => Person::query()->where('user_id', $patient->id)->sole()->id]);
    app(PayItem::class)->handle($this->one, $this->item->id, 'BANK-1');
    $this->clock->advance('90 days');
    ($this->run)();
    expect(($this->left)($this->item)[0])->toBeTrue();

    $hold->forceFill(['released_at' => $this->clock->now(), 'released_by' => $hold->getAttribute('placed_by'), 'release_reason' => 'The case is closed'])->save();
    ($this->run)();
    expect(($this->left)($this->item)[0])->toBeFalse();
});
