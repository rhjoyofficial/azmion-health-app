<?php

declare(strict_types=1);

use App\Core\Ledger\BalanceAudit;
use App\Core\Sample\SampleAction;
use App\Core\Sample\SampleRunFailed;
use App\Core\Sample\SampleRunner;
use App\Core\Time\TestClock;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * The sample orders at the sample lab (plan-WP-22): there for whoever tries the pages, gone without a trace after a reset, and the order of
 * a real person stays whatever happens.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->run = function (SampleAction $action): void {
        app()->forgetScopedInstances();
        app(SampleRunner::class)->run($action);
        Pay::commitChecks();
    };
});

it('gives the pages one order of each kind, once, with money that agrees with the books', function (): void {
    ($this->run)(SampleAction::Seed);
    $states = fn (): array => ServiceOrder::query()->orderBy('status')->get()->map(fn (ServiceOrder $order): array => [$order->status, $order->refund_bp])->all();
    expect($states())->toEqualCanonicalizing([['requested', null], ['accepted', null], ['completed', null], ['cancelled', 10000]])
        ->and(ServiceOrder::query()->whereNotNull('refund_settled_at')->count())->toBe(1)
        ->and(app(BalanceAudit::class)->differences())->toBe([]);

    ($this->run)(SampleAction::Seed);
    expect($states())->toHaveCount(4);
});

it('takes them away again, with their money', function (): void {
    ($this->run)(SampleAction::Seed);
    ($this->run)(SampleAction::Reset);

    expect([ServiceOrder::query()->count(), DB::table('service_order_events')->count(), DB::table('service_order_items')->count()])->toBe([0, 0, 0])
        ->and(DB::table('ledger_balances')->where('balance', '<>', 0)->count())->toBe(0)
        ->and(DB::table('checkouts')->where('purpose_type', 'service_order')->count())->toBe(0);
});

it('stops the reset when a real person has ordered at a sample partner, and removes nothing', function (): void {
    ($this->run)(SampleAction::Seed);
    [$user, $person] = BookingFixtures::signedUp();
    $order = Svc::unpaid($user, $person->id, 500, Partner::query()->where('kind', 'lab')->where('is_sample', true)->orderBy('id')->firstOrFail());
    $orders = ServiceOrder::query()->count();

    expect(fn () => ($this->run)(SampleAction::Reset))->toThrow(SampleRunFailed::class);
    expect(ServiceOrder::query()->count())->toBe($orders)->and($order->refresh()->status)->toBe('requested');
});

it('deletes no order without the flag of the reset, and none of a real person with it', function (bool $flag): void {
    [$user, $person] = BookingFixtures::signedUp();
    $order = Svc::unpaid($user, $person->id);
    DB::statement("SELECT set_config('dorodi.sample_reset', ?, true)", [$flag ? 'on' : '']);

    schemaRefuses(fn () => DB::table('service_order_events')->insert(['order_id' => $order->id, 'to_status' => 'requested', 'at' => now()]) && DB::table('service_order_events')->where('order_id', $order->id)->delete(), 'append-only');
    schemaRefuses(fn () => DB::table('service_order_items')->where('order_id', $order->id)->delete(), 'its price is fixed');
    schemaRefuses(fn () => DB::table('service_orders')->where('id', $order->id)->delete(), 'never deleted');
})->with(['no reset' => false, 'a reset' => true]);
