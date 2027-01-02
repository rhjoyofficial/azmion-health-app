<?php

declare(strict_types=1);

use App\Core\Ledger\OwnerBalances;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Payments\Support\Postings;
use App\Modules\Services\Actions\Partner\AnswerOrder;
use App\Modules\Services\Actions\Partner\WorkOnOrder;
use App\Modules\Services\Models\ServiceOrder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BookingFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\PeopleFixtures;
use Tests\Support\RefundFixtures as Back;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * The money owed to the partners, over orders in every state money can be in. The page is compared with a sum made here, order by order,
 * and with account 2300 of the books: the books know the sum of a partner, not what of it is ready and what still waits.
 */

it('adds up what each partner gets, to the taka, whatever happened to its orders', function (): void {
    Svc::boot();
    $this->seed(NotificationTemplateSeeder::class);
    [$user, $person] = BookingFixtures::signedUp();
    $place = ['upazila_id' => $person->upazila_id, 'areas_served' => [$person->upazila_id]];
    $labs = [Svc::lab(['name' => 'Green Lab', ...$place]), Svc::lab(['name' => 'Blue Lab', ...$place]), Svc::lab(['name' => 'Empty Lab', ...$place])];
    Svc::unpaid($user, $person->id, 777, $labs[2]);
    $office = OfficeFixtures::office(['OPS'], 'Omar Office');
    $stop = function (ServiceOrder $order, string $reason) use ($office): void {
        Back::signIn($office);
        $url = "/admin/service-orders/{$order->id}";
        OfficeFixtures::post("{$url}/stop", ['reason' => $reason], $url)->assertSessionHasNoErrors();
        Pay::commitChecks();
    };
    $settle = static function (ServiceOrder $order): void {
        app()->call([new SettleSaleDebtsJob($order->id), 'handle']);
        Pay::commitChecks();
    };
    foreach ([$labs[0], $labs[1]] as $n => $lab) {
        $desk = Svc::partnerLogin($lab);
        $orders = array_map(static fn (int $taka): ServiceOrder => Svc::sent($user, $person->id, $lab, $taka + $n), [501, 733, 1009, 1213, 1451, 1999]);
        foreach ([[AnswerOrder::class, 'accept'], [WorkOnOrder::class, 'sampleTaken'], [WorkOnOrder::class, 'complete']] as [$step, $does]) {
            app()->forgetScopedInstances();
            app($step)->{$does}($desk, $orders[0]->id);
        }
        $stop($orders[1], 'partner_failed');
        $settle($orders[1]);
        // Its money back is decided and not settled.
        $stop($orders[2], 'partner_failed');
        // The patient asked after the work had begun: what goes back is what the rule says, also when that is nothing.
        app()->forgetScopedInstances();
        app(AnswerOrder::class)->accept($desk, $orders[3]->id);
        $stop($orders[3], 'patient_asked');
        $settle($orders[3]);
        app()->forgetScopedInstances();
        app(AnswerOrder::class)->decline($desk, $orders[4]->id, AnswerOrder::REASONS[0]);
        $settle($orders[4]);
    }

    Back::signIn(OfficeFixtures::office(['FIN'], 'Fatema Finance'));
    [, $page] = PeopleFixtures::page('/admin/service-orders/owed');
    $sums = static function (?string $partner): array {
        $of = ['ready' => 0, 'waiting' => 0];
        foreach (ServiceOrder::query()->when($partner, static fn ($orders) => $orders->where('partner_id', $partner))->get() as $order) {
            $isReady = $order->status === 'completed' || (in_array($order->status, ['cancelled', 'rejected'], true) && $order->refund_settled_at !== null);
            $of[$isReady ? 'ready' : 'waiting'] += $order->partner_share_taka - $order->partner_back_taka;
        }

        return array_values($of);
    };
    $rows = array_column($page['partners']['data'], null, 'name');

    expect(array_keys($rows))->toBe(['Blue Lab', 'Green Lab'])
        ->and(ServiceOrder::query()->distinct()->orderBy('status')->pluck('status')->all())->toBe(['cancelled', 'completed', 'rejected', 'requested'])
        ->and([$page['readyTaka'], $page['waitingTaka']])->toBe($sums(null));
    foreach ([$labs[0], $labs[1]] as $lab) {
        $row = $rows[$lab->name];
        expect([$row['readyTaka'], $row['waitingTaka']])->toBe($sums($lab->id))
            ->and($row['readyTaka'])->toBeGreaterThan(0)->and($row['waitingTaka'])->toBeGreaterThan(0)
            ->and($row['readyTaka'] + $row['waitingTaka'])->toBe(app(OwnerBalances::class)->of(Postings::PARTNER, $lab->id));
    }
});
