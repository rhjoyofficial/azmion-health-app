<?php

declare(strict_types=1);

use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteOf;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PaymentPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\ServiceFixtures as Svc;
use Tests\Support\ServicePagesContract;

uses(RefreshDatabase::class);

/*
 * The doors of the patient's side of WP-22a: which key and which limiter stands before each route, what the pages say, and the same for
 * the app. An id of somebody else is the 404 of an id that does not exist.
 */

beforeEach(function (): void {
    $this->clock = Svc::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->lab = Svc::lab(['name' => 'Popular Lab', 'upazila_id' => $this->person->upazila_id, 'areas_served' => [$this->person->upazila_id]]);
    $this->test = PartnerService::factory()->create(['partner_id' => $this->lab->id, 'price_taka' => 400]);
    $this->base = "/app/people/{$this->person->id}";
    $this->sent = fn (array $values = []): array => ['kind' => 'lab_home_collection', 'partner_id' => $this->lab->id, 'service_ids' => [$this->test->id], 'total_taka' => 400,
        'upazila_id' => $this->person->upazila_id, 'address' => 'House 7, Road 3', 'day' => '2027-01-16', 'window' => '08:00-10:00', ...$values];
    /** @return array<string, mixed> */
    $this->page = function (string $path, string $component): array {
        [$is, $props] = PeopleFixtures::page($this->base.$path);
        expect($is)->toBe($component)->and(ServicePagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    };
});

afterEach(function (): void {
    Pay::commitChecks();
});

it('has a key and a limiter before every route of the module', function (): void {
    $table = [];
    foreach (Route::getRoutes() as $route) {
        /** @var RouteOf $route */
        if (str_starts_with($route->getActionName(), 'App\Modules\Services\\')) {
            $table[(string) $route->getName()] = implode(' ', array_values(array_filter($route->gatherMiddleware(), fn (mixed $one): bool => is_string($one) && preg_match('/^(can|throttle|person)(:|$)/', $one) === 1)));
        }
    }
    ksort($table);

    expect($table)->toBe([
        'admin.partner.orders.accept' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.complete' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.decline' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.index' => 'can:services.partner_orders.manage throttle:api',
        'admin.partner.orders.offer' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.on-the-way' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.packed' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.sample' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partner.orders.show' => 'can:services.partner_orders.manage throttle:api',
        'admin.partner.orders.visitor' => 'can:services.partner_orders.manage throttle:partner_actions',
        'admin.partners.end' => 'can:services.partners.manage throttle:api',
        'admin.partners.index' => 'can:services.partners.manage throttle:api',
        'admin.partners.logins.remove' => 'can:services.partners.manage throttle:api',
        'admin.partners.logins.store' => 'can:services.partners.manage throttle:api',
        'admin.partners.pause' => 'can:services.partners.manage throttle:api',
        'admin.partners.prices.store' => 'can:services.partners.manage throttle:api',
        'admin.partners.prices.update' => 'can:services.partners.manage throttle:api',
        'admin.partners.resume' => 'can:services.partners.manage throttle:api',
        'admin.partners.share' => 'can:services.partners.manage throttle:api',
        'admin.partners.show' => 'can:services.partners.manage throttle:api',
        'admin.partners.store' => 'can:services.partners.manage throttle:api',
        'admin.partners.update' => 'can:services.partners.manage throttle:api',
        'admin.service-orders.handled' => 'can:services.orders.track throttle:api can:services.partners.manage',
        'admin.service-orders.index' => 'can:services.orders.track throttle:api',
        'admin.service-orders.owed' => 'can:services.orders.track throttle:api',
        'admin.service-orders.phone' => 'can:services.orders.track throttle:api can:services.partners.manage',
        'admin.service-orders.report.withdraw' => 'can:services.orders.track throttle:api can:services.partners.manage',
        'admin.service-orders.show' => 'can:services.orders.track throttle:api',
        'admin.service-orders.stop' => 'can:services.orders.track throttle:api can:services.partners.manage',
        'api.lab-orders.cancel' => 'can:services.orders.place throttle:api',
        'api.lab-orders.index' => 'can:services.orders.place throttle:api',
        'api.lab-orders.show' => 'can:services.orders.place throttle:api',
        'api.lab-orders.store' => 'can:services.orders.place throttle:service_orders',
        'app.orders' => 'can:services.orders.place throttle:api',
        'app.people.orders.cancel' => 'can:services.orders.place throttle:api person:bookings',
        'app.people.orders.index' => 'can:services.orders.place throttle:api person:bookings',
        'app.people.orders.show' => 'can:services.orders.place throttle:api person:bookings',
        'app.people.services' => 'can:services.orders.place throttle:api person:bookings',
        'app.people.services.lab' => 'can:services.orders.place throttle:api person:bookings',
        'app.people.services.lab.store' => 'can:services.orders.place throttle:service_orders person:bookings',
        'app.prescriptions.pharmacy' => 'can:services.orders.place can:prescriptions.prescriptions.send_to_pharmacy throttle:api',
        'app.prescriptions.pharmacy.store' => 'can:services.orders.place can:prescriptions.prescriptions.send_to_pharmacy throttle:service_orders',
        'app.services' => 'can:services.orders.place throttle:api',
    ]);
});

it('goes from the menu to the lab, its tests and times, the payment and the list', function (): void {
    PeopleFixtures::web($this->user);
    PeopleFixtures::visit('/app/orders')->assertRedirect("{$this->base}/orders");
    PeopleFixtures::visit('/app/services')->assertRedirect("{$this->base}/services");
    expect(($this->page)('/orders', 'patient/orders/index')['orders']['data'])->toBe([])
        ->and(($this->page)('/services', 'patient/services/start')['labUrl'])->toBe("{$this->base}/services/lab");

    $page = ($this->page)("/services/lab?lab={$this->lab->id}", 'patient/services/lab');
    expect([$page['kind'], $page['upazilaId'], array_column($page['labs'], 'name'), array_column($page['lab']['tests'], 'taka')])->toBe(['lab_home_collection', $this->person->upazila_id, ['Popular Lab'], [400]])
        ->and($page['days'][0])->toBe(['day' => '2027-01-15', 'windows' => ['16:00-18:00']])->and($page['days'])->toHaveCount(15);

    $answer = PeopleFixtures::form('post', "{$this->base}/services/lab", ($this->sent)(['form_id' => $page['formId']]), "{$this->base}/services/lab");
    $order = ServiceOrder::query()->sole();
    $answer->assertStatus(303)->assertRedirect("{$this->base}/orders/{$order->id}/pay");

    [$component, $pay] = PeopleFixtures::page("{$this->base}/orders/{$order->id}/pay");
    expect($component)->toBe('patient/payments/pay')->and(PaymentPagesContract::mismatches($component, $pay))->toBe([])
        ->and([$pay['isOrder'], $pay['withoutWallet']['to_pay_taka'], $pay['bookingUrl']])->toBe([true, 400, "{$this->base}/orders/{$order->id}"]);

    $row = ($this->page)('/orders', 'patient/orders/index')['orders']['data'][0];
    expect([$row['order']['number'], $row['order']['partner'], $row['order']['totalTaka'], $row['order']['payBy']])->toBe([$order->number, 'Popular Lab', 400, '2027-01-15T06:30:00Z']);
    $show = ($this->page)("/orders/{$order->id}", 'patient/orders/show');
    expect([$show['address'], $show['payPageUrl'], $show['cancelUrl'], array_column($show['history'], 'note')])
        ->toBe(['House 7, Road 3', "{$this->base}/orders/{$order->id}/pay", "{$this->base}/orders/{$order->id}/cancel", ['placed']]);
});

it('says on the form what is wrong, and nothing is ordered', function (array $values, string $field): void {
    PeopleFixtures::web($this->user);
    $answer = PeopleFixtures::form('post', "{$this->base}/services/lab", ($this->sent)($values), "{$this->base}/services/lab");

    expect(PeopleFixtures::errors($answer->assertRedirect("{$this->base}/services/lab")))->toHaveKey($field)->and(ServiceOrder::query()->count())->toBe(0);
})->with([
    'no test' => [['service_ids' => []], 'service_ids'], 'one test twice' => [fn (): array => ['service_ids' => [test()->test->id, test()->test->id]], 'service_ids.0'],
    'no address' => [['address' => null], 'address'], 'a kind of another part' => [['kind' => 'medicine'], 'kind'], 'another sum' => [['total_taka' => 1], 'total'],
    'a time that is gone' => [['day' => '2027-01-14'], 'window'],
]);

it('pays, and cancels with all of the money going back', function (): void {
    PeopleFixtures::web($this->user);
    $order = Svc::unpaid($this->user, $this->person->id, 400, $this->lab);
    Svc::paid($this->user, $order->id, 400);
    PeopleFixtures::web($this->user);
    PeopleFixtures::visit("{$this->base}/orders/{$order->id}/pay")->assertRedirect("{$this->base}/orders/{$order->id}");
    PeopleFixtures::form('post', "{$this->base}/orders/{$order->id}/cancel")->assertStatus(303)->assertRedirect("{$this->base}/orders/{$order->id}");

    $page = ($this->page)("/orders/{$order->id}", 'patient/orders/show');
    expect([$page['order']['status'], $page['order']['moneyBack'], $page['payPageUrl'], $page['cancelUrl']])->toBe(['cancelled', 'on_its_way', null, null]);
});

it('is a 404 for an order of somebody else on every address', function (): void {
    [$stranger, $person] = BookingFixtures::signedUp();
    $order = Svc::unpaid($this->user, $this->person->id, 400, $this->lab);
    PeopleFixtures::web($stranger);
    foreach (["/app/people/{$person->id}", $this->base] as $base) {
        PeopleFixtures::visit("{$base}/orders/{$order->id}")->assertNotFound();
        PeopleFixtures::visit("{$base}/orders/{$order->id}/pay")->assertNotFound();
        PeopleFixtures::form('post', "{$base}/orders/{$order->id}/pay", ['use_wallet' => false, 'total' => 400, 'instead' => false])->assertNotFound();
        PeopleFixtures::form('post', "{$base}/orders/{$order->id}/cancel")->assertNotFound();
    }
    $headers = PeopleFixtures::app($stranger);
    foreach ([['get', "lab-orders/{$order->id}"], ['post', "orders/lab/{$order->id}/cancel"], ['get', "service-orders/{$order->id}/pay"]] as [$method, $path]) {
        PeopleFixtures::api($method, "/api/v1/{$path}", [], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
    }
    expect($order->refresh()->status)->toBe('requested');
});

it('does the same for the app', function (): void {
    $headers = PeopleFixtures::app($this->user);
    $key = ['Idempotency-Key' => (string) Str::uuid()];
    $placed = PeopleFixtures::api('post', '/api/v1/lab-orders', ($this->sent)(), [...$headers, ...$key])->assertCreated();
    OpenApiAnswer::assertMatches('/lab-orders', 'post', $placed);
    $first = $placed->json('data');
    $again = PeopleFixtures::api('post', '/api/v1/lab-orders', ($this->sent)(), [...$headers, ...$key])->assertCreated()->json('data');
    expect($again['id'])->toBe($first['id'])->and(ServiceOrder::query()->count())->toBe(1)->and([$first['total_taka'], $first['status']])->toBe([400, 'requested']);

    expect(PeopleFixtures::api('get', '/api/v1/lab-orders', [], $headers)->assertOk()->json('data.0.number'))->toBe($first['number'])
        ->and(PeopleFixtures::api('get', "/api/v1/lab-orders/{$first['id']}", [], $headers)->assertOk()->json('data.lines.0.taka'))->toBe(400)
        ->and(PeopleFixtures::api('get', "/api/v1/service-orders/{$first['id']}/pay", [], $headers)->assertOk()->json('data.without_wallet.to_pay_taka'))->toBe(400);

    OpenApiAnswer::assertMatches('/lab-orders', 'get', PeopleFixtures::api('get', '/api/v1/lab-orders', [], $headers));
    OpenApiAnswer::assertMatches('/lab-orders/{order}', 'get', PeopleFixtures::api('get', "/api/v1/lab-orders/{$first['id']}", [], $headers));

    PeopleFixtures::api('post', '/api/v1/lab-orders', ($this->sent)(['total_taka' => 1]), [...$headers, 'Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409)->assertJson(['code' => 'price_changed', 'total_taka' => 400]);
    $cancelled = PeopleFixtures::api('post', "/api/v1/orders/lab/{$first['id']}/cancel", [], [...$headers, 'Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.status', 'cancelled');
    OpenApiAnswer::assertMatches('/orders/lab/{order}/cancel', 'post', $cancelled);
});
