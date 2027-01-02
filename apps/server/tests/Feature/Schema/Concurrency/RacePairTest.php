<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Support\LabOrder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Support\BookingFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RacePair;
use Tests\Support\ServiceFixtures as Svc;

/*
 * What a race commits goes with down(), also the grants of a role: they have no id of their own, and one that stays behind without its
 * permission breaks every later test of the same database that copies a role.
 */

it('takes the grants away with the permissions they name', function (): void {
    $pair = new RacePair;
    $pair->committed(fn () => (new PermissionCatalogueSeeder)->run());
    expect($pair->on(fn (): int => DB::table('role_permissions')->count()))->toBeGreaterThan(100);

    $pair->down();

    expect(DB::table('role_permissions')->whereNotIn('permission_id', DB::table('permissions')->select('id'))
        ->orWhereNotIn('role_id', DB::table('roles')->select('id'))->count())->toBe(0);
});

it('takes an order away whose id is made of its page, also when that id sorts before every new one', function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $pair = new RacePair;
    $id = $pair->committed(function (): string {
        BookingFixtures::shop();
        Pay::books();
        [$user, $person] = BookingFixtures::signedUp();
        $lab = Svc::lab(['upazila_id' => $person->upazila_id, 'areas_served' => [$person->upazila_id]]);
        $test = PartnerService::factory()->create(['partner_id' => $lab->id, 'price_taka' => 400]);
        do {
            $form = (string) Str::uuid7();
        } while (! str_starts_with(Uuid::uuid5($user->id, $form)->toString(), '00'));

        return app(PlaceLabOrder::class)->handle($user, $person->id, new LabOrder(LabOrder::WALK_IN, $lab->id, [$test->id], 400, formId: $form))->id;
    });
    expect($id)->toStartWith('00');

    $pair->on(fn () => DB::table('ledger_balances')->delete());
    $pair->down();

    expect(DB::table('service_orders')->count())->toBe(0);
});
