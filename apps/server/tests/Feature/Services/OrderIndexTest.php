<?php

declare(strict_types=1);

use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Models\ServiceOrder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BookingFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\OfficeFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * The lists of the orders at the partners stay quick when there are many (the walk of 2 Jan with 200,000 orders). The questions are the
 * ones the pages really send, caught on the way to the database.
 */

beforeEach(function (): void {
    IndexPlan::clean('service_orders');
    Svc::boot();
    $this->seed(NotificationTemplateSeeder::class);
    [$user, $person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['name' => 'Green Lab', 'upazila_id' => $person->upazila_id, 'areas_served' => [$person->upazila_id]]);
    $this->desk = Svc::partnerLogin($this->lab);
    $this->order = Svc::sent($user, $person->id, $this->lab);
    /** @return list<array{query: string, bindings: list<mixed>}> what a page asks the orders, and not what stands inside another question */
    $this->asked = function (string $url): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        OfficeFixtures::visit($url)->assertOk();
        DB::disableQueryLog();

        return array_values(array_filter(DB::getQueryLog(), static fn (array $one): bool => str_contains($one['query'], 'from "service_orders"')));
    };
    $this->plans = fn (string $url): string => implode("\n\n", array_map(static fn (array $one): string => $one['query']."\n".IndexPlan::of($one['query'], $one['bindings']), ($this->asked)($url)));
});

it('the office finds the orders of one kind without reading the others', function (): void {
    ServiceOrder::factory()->count(40)->create();
    Back::signIn(OfficeFixtures::office(['OPS'], 'Omar Office'));

    expect(($this->plans)('/admin/service-orders?filter[kind]=medicine'))->toContain('service_orders_kind_index');
});

it('a partner reads the orders that are over from the newest on', function (): void {
    app(AnswerOrder::class)->decline($this->desk, $this->order->id, AnswerOrder::REASONS[0]);
    Back::signIn($this->desk);
    $plan = ($this->plans)('/admin/partner/orders?tab=over');

    expect($plan)->toContain('service_orders_partner_over_index')->not->toContain('Sort');
});

it('the money owed to the partners is added up once, from an index alone', function (): void {
    Back::signIn(OfficeFixtures::office(['FIN'], 'Fatema Finance'));
    $sums = array_values(array_filter(($this->asked)('/admin/service-orders/owed'), static fn (array $one): bool => str_contains($one['query'], 'sum(')));

    expect($sums)->toHaveCount(1)
        ->and(IndexPlan::of($sums[0]['query'], $sums[0]['bindings']))->toContain('Index Only Scan using service_orders_partner_money_index');
});

it('a name that no partner has asks the orders nothing', function (): void {
    Back::signIn(OfficeFixtures::office(['OPS'], 'Omar Office'));
    $list = static fn (array $asked): array => array_filter($asked, static fn (array $one): bool => str_contains($one['query'], 'order by') && ! str_contains($one['query'], '0 = 1'));

    expect($list(($this->asked)('/admin/service-orders?filter[partner]=green')))->toHaveCount(1)
        ->and($list(($this->asked)('/admin/service-orders?filter[partner]=nobody')))->toBe([]);
});

it('keeps one index for the partner of an order, also for the partner that is taken away', function (): void {
    $names = DB::table('pg_indexes')->where('tablename', 'service_orders')->pluck('indexname')->all();

    expect($names)->toContain('service_orders_partner_money_index')->not->toContain('service_orders_partner_id_index')
        ->and(IndexPlan::of('SELECT 1 FROM service_orders WHERE partner_id = ?', [$this->lab->id]))->toContain('service_orders_partner_');
});
