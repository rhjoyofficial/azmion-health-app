<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Payments\Jobs\WipePayoutAccountsJob;
use App\Modules\Payments\Models\WalletPayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/* The account wallet money went to does not stay for ever (plan-WP-13 decision 48). */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->ended = function (int $daysAgo, ?string $userId = null): WalletPayout {
        $payout = WalletPayout::factory()->create(['user_id' => $userId ?? $this->user->id]);
        $payout->forceFill(['status' => 'refused', 'ended_at' => $this->clock->now()->subDays($daysAgo)])->save();

        return $payout;
    };
    $this->run = static fn () => app()->call([new WipePayoutAccountsJob, 'handle']);
    $this->left = static fn (WalletPayout $payout): array => array_values((array) DB::table('wallet_payouts')->where('id', $payout->id)->selectRaw('account_name IS NOT NULL AS name, account_enc IS NOT NULL AS account, account_last4')->first());
});

it('is wiped so many days after the end, and the last four digits stay', function (): void {
    [$over, $day, $young, $open] = [($this->ended)(91), ($this->ended)(90), ($this->ended)(89), WalletPayout::factory()->create()];
    ($this->run)();

    expect(($this->left)($over))->toBe([false, false, '4321'])->and(($this->left)($day))->toBe([false, false, '4321'])
        ->and(($this->left)($young))->toBe([true, true, '4321'])->and(($this->left)($open))->toBe([true, true, '4321']);
    $log = DB::table('deletion_logs')->orderBy('record_id')->get();
    expect($log->pluck('record_id')->all())->toBe(collect([$over->id, $day->id])->sort()->values()->all())
        ->and((array) $log[0])->toMatchArray(['data_type' => 'wallet_payouts', 'person_id' => $this->person->id, 'method' => 'anonymised', 'trigger' => 'retention',
            'rule_key' => 'retention.payout_accounts.days', 'rule_value' => '90']);

    ($this->run)();
    expect(DB::table('deletion_logs')->count())->toBe(2);
});

it('goes by the setting', function (): void {
    $payout = ($this->ended)(40);
    ($this->run)();
    expect(($this->left)($payout)[1])->toBeTrue();
    Pay::set('retention.payout_accounts.days', 30);
    ($this->run)();
    expect(($this->left)($payout)[1])->toBeFalse();
});

it('stays while a legal hold lies on the person', function (): void {
    $payout = ($this->ended)(200);
    $hold = LegalHold::factory()->create(['person_id' => $this->person->id]);
    ($this->run)();
    expect(($this->left)($payout)[1])->toBeTrue();

    $hold->forceFill(['released_by' => $hold->placed_by, 'released_at' => $this->clock->now(), 'release_reason' => 'The court order was lifted'])->save();
    ($this->run)();
    expect(($this->left)($payout)[1])->toBeFalse();
});
