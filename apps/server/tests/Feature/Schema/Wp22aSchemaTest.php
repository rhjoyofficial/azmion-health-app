<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Area;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Refund;
use App\Modules\Prescriptions\Models\PrescriptionItem;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\DatabaseHardening;
use Tests\Support\ServiceFixtures as Svc;

/*
 * What the database itself holds about an order at a partner (plan-WP-22 "Database first", migration 022000). Each rule refuses one
 * bad row and lets one good row through.
 */

const WP22A_MIGRATION = 'migrations/2026_12_30_022000_extend_service_orders.php';

/** They go first and come back last: 14c adds a word to the same list, and 22b stands on 22a; 026044 puts another index in the place of one. */
const WP22A_ON_TOP = [
    'migrations/2026_12_31_014030_two_people_for_earn_rules.php',
    'migrations/2026_12_31_022010_answer_of_a_pharmacy.php',
    'migrations/2026_12_31_022015_add_sample_door_to_service_orders.php',
    'migrations/2026_12_31_026044_add_the_indexes_of_the_order_lists.php',
];

/** @param array<string, mixed> $values */
function wp22a_set(ServiceOrder $order, array $values): Closure
{
    return fn () => ServiceOrder::query()->whereKey($order->id)->update($values);
}

/** An order with one line of 300 taka whose price is not fixed yet. */
function wp22a_drafted(int $line = 300, int $total = 300): ServiceOrder
{
    $order = ServiceOrder::factory()->create(['total_taka' => $total]);
    ServiceOrderItem::factory()->create(['order_id' => $order->id, 'unit_price_taka' => $line]);

    return $order;
}

/** @return array<string, mixed> */
function wp22a_back(int $bp = 10000, string $reason = 'order_cancelled'): array
{
    return ['refund_bp' => $bp, 'refund_reason' => $reason, 'refund_decided_at' => CarbonImmutable::now()];
}

describe('the price', function (): void {
    it('is fixed only when it is the sum of the lines', function (): void {
        schemaRefuses(wp22a_set(wp22a_drafted(line: 300, total: 400), ['priced_at' => CarbonImmutable::now()]), 'its lines make 300 taka, its total says 400');
        schemaAccepts(wp22a_set(wp22a_drafted(), ['priced_at' => CarbonImmutable::now()]));
    });

    it('stands still once it is fixed, and so do the lines', function (): void {
        $order = ServiceOrder::factory()->priced()->create();
        $line = ServiceOrderItem::query()->where('order_id', $order->id)->sole();

        schemaRefuses(wp22a_set($order, ['total_taka' => 200]), 'its price is fixed');
        schemaRefuses(wp22a_set($order, ['priced_at' => null]), 'its price is fixed');
        schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($line->id)->update(['name_snapshot' => 'Another test']), 'its price is fixed, so are its lines');
        schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($line->id)->delete(), 'its price is fixed, so are its lines');
        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $order->id]), 'its price is fixed, so are its lines');
        schemaAccepts(wp22a_set($order, ['pay_by' => CarbonImmutable::now()->addHour()]));
    });

    it('comes before the basket', function (): void {
        $order = wp22a_drafted();
        $basket = Checkout::factory()->create(['person_id' => $order->person_id, 'purpose_type' => 'service_order', 'purpose_id' => $order->id]);

        schemaRefuses(wp22a_set($order, ['checkout_id' => $basket->id]), 'service_orders_priced_check');
        schemaAccepts(wp22a_set($order, ['priced_at' => CarbonImmutable::now(), 'checkout_id' => $basket->id]));
    });

    it('takes a line once', function (): void {
        $line = ServiceOrderItem::factory()->create();

        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $line->order_id, 'partner_service_id' => $line->partner_service_id]),
            'service_order_items_service_unique');
    });
});

describe('the partner', function (): void {
    it('does not get a lab order before it is paid', function (): void {
        $order = ServiceOrder::factory()->priced()->create();
        $free = ServiceOrder::factory()->priced(0)->create();

        schemaRefuses(wp22a_set($order, ['sent_at' => CarbonImmutable::now()]), 'service_orders_sent_check');
        schemaAccepts(wp22a_set($free, ['sent_at' => CarbonImmutable::now()]));
    });

    it('gets a medicine order without a price, because it names the price', function (): void {
        schemaAccepts(wp22a_set(ServiceOrder::factory()->medicine()->create(['total_taka' => 0]), ['sent_at' => CarbonImmutable::now()]));
    });

    it('says neither yes nor no to an order it was never sent', function (string $status): void {
        $order = ServiceOrder::factory()->priced(0)->create();

        schemaRefuses(wp22a_set($order, ['status' => $status]), 'service_orders_seen_check');
        schemaAccepts(wp22a_set($order, ['status' => $status, 'sent_at' => CarbonImmutable::now()]));
    })->with(['accepted', 'rejected']);

    it('says no yes before the payment', function (): void {
        $order = ServiceOrder::factory()->medicine()->create(['total_taka' => 0, 'sent_at' => CarbonImmutable::now()]);

        schemaRefuses(wp22a_set($order, ['status' => 'accepted']), 'service_orders_paid_before_yes_check');
    });

    it('was sent the order once', function (): void {
        schemaRefuses(wp22a_set(ServiceOrder::factory()->sent()->create(), ['sent_at' => null]), 'is set once');
    });

    it('takes the steps of its own kind of order, forward only', function (): void {
        $lab = ServiceOrder::factory()->walkedTo('in_progress')->create(['kind' => 'lab_home_collection']);

        schemaRefuses(wp22a_set($lab, ['step' => 'packed']), 'service_orders_step_check');
        schemaAccepts(wp22a_set($lab, ['step' => 'sample_taken']));
        schemaRefuses(wp22a_set($lab, ['step' => 'on_the_way']), 'steps only go forward');
        schemaRefuses(wp22a_set($lab, ['step' => null]), 'steps only go forward');
        schemaRefuses(wp22a_set(ServiceOrder::factory()->walkedTo('accepted')->create(), ['step' => 'sample_taken']), 'service_orders_step_check');
        schemaRefuses(wp22a_set(ServiceOrder::factory()->walkedTo('in_progress')->create(), ['step' => 'on_the_way']), 'service_orders_step_check');
    });

    it('has a time for each step in the history', function (): void {
        schemaRefuses(fn () => ServiceOrderEvent::factory()->create(['step' => 'lost']), 'service_order_events_step_check');
        schemaAccepts(fn () => ServiceOrderEvent::factory()->create(['step' => 'on_the_way']));
    });

    it('has a login in one place at a time, and may give it back after it was taken', function (): void {
        $row = PartnerUser::factory()->create();

        schemaRefuses(fn () => PartnerUser::factory()->create(['user_id' => $row->user_id]), 'partner_users_one_place_unique');
        schemaRefuses(fn () => PartnerUser::factory()->create(['user_id' => $row->user_id, 'partner_id' => $row->partner_id]), 'partner_users_one_place_unique');
        $row->update(['revoked_at' => CarbonImmutable::now()]);
        schemaAccepts(fn () => PartnerUser::factory()->create(['user_id' => $row->user_id, 'partner_id' => $row->partner_id]));
    });

    it('has a share of its own between nothing and all', function (): void {
        $lab = Partner::factory()->create();
        schemaRefuses(fn () => Svc::share($lab, 10001), 'partners_commission_bp_check');
        schemaRefuses(fn () => Svc::share($lab->refresh(), -1), 'partners_commission_bp_check');
        schemaAccepts(fn () => Svc::share($lab->refresh(), 0));
        schemaAccepts(fn () => Svc::share($lab->refresh(), null));
    });

    it('takes another share only with the yes of a second person to exactly this one', function (): void {
        schemaRefuses(fn () => Partner::factory()->create(['commission_bp' => 500]), 'starts with the share that holds for all');
        [$lab, $other] = [Partner::factory()->create(), Partner::factory()->create()];
        schemaRefuses(fn () => $lab->fresh()->update(['commission_bp' => 500]), 'needs the agreement of a second person');
        Svc::share($lab, 500);
        schemaRefuses(fn () => $lab->fresh()->update(['commission_bp' => 501]), 'needs the agreement of a second person');
        schemaRefuses(fn () => $lab->fresh()->update(['commission_bp' => null]), 'needs the agreement of a second person');
        schemaRefuses(fn () => $other->fresh()->update(['commission_bp' => 500]), 'needs the agreement of a second person');
        schemaAccepts(fn () => $lab->fresh()->update(['name' => 'Another name', 'commission_bp' => 500]));
    });
});

describe('the money', function (): void {
    it('of the partner is part of the price and is fixed with the payment', function (): void {
        $order = ServiceOrder::factory()->priced()->create();
        $basket = Checkout::factory()->create(['person_id' => $order->person_id, 'purpose_type' => 'service_order', 'purpose_id' => $order->id]);
        $paid = ['checkout_id' => $basket->id, 'commission_bp' => 1000];

        schemaRefuses(wp22a_set($order, ['commission_bp' => 1000, 'partner_share_taka' => 270]), 'service_orders_partner_money_check');
        schemaRefuses(wp22a_set($order, [...$paid, 'partner_share_taka' => 301]), 'service_orders_partner_money_check');
        schemaRefuses(wp22a_set($order, ['checkout_id' => $basket->id, 'partner_share_taka' => 270]), 'service_orders_partner_money_check');
        schemaRefuses(wp22a_set($order, [...$paid, 'commission_bp' => 10001]), 'service_orders_partner_money_check');
        schemaAccepts(wp22a_set($order, [...$paid, 'partner_share_taka' => 270]));
        schemaRefuses(wp22a_set($order, ['partner_share_taka' => 200]), 'is fixed with the payment');
        schemaRefuses(wp22a_set($order, ['commission_bp' => 500]), 'is fixed with the payment');
    });

    it('that went back from the partner only grows, up to what the partner had', function (): void {
        $order = ServiceOrder::factory()->sent()->create();
        wp22a_set($order, ['partner_back_taka' => 100])();

        schemaRefuses(wp22a_set($order, ['partner_back_taka' => 50]), 'what went back only grows');
        schemaRefuses(wp22a_set($order, ['partner_back_taka' => 301]), 'service_orders_partner_money_check');
        schemaAccepts(wp22a_set($order, ['partner_back_taka' => 270]));
    });

    it('of a paid order cannot be forgotten when the order ends', function (string $status): void {
        $order = ServiceOrder::factory()->sent()->create();

        schemaRefuses(wp22a_set($order, ['status' => $status]), 'service_orders_refund_check');
        schemaAccepts(wp22a_set($order, ['status' => $status, ...wp22a_back()]));
    })->with(['cancelled', 'rejected']);

    it('goes back only from a paid order that has ended', function (): void {
        schemaRefuses(wp22a_set(ServiceOrder::factory()->sent()->create(), wp22a_back()), 'service_orders_refund_check');
        schemaRefuses(wp22a_set(ServiceOrder::factory()->create(), ['status' => 'cancelled', ...wp22a_back()]), 'service_orders_refund_check');
        schemaAccepts(wp22a_set(ServiceOrder::factory()->create(), ['status' => 'cancelled']));
    });

    it('going back has a reason of the list and is decided once', function (): void {
        $order = ServiceOrder::factory()->sent()->create();

        schemaRefuses(wp22a_set($order, ['status' => 'cancelled', ...wp22a_back(reason: 'just so')]), 'service_orders_refund_check');
        schemaRefuses(wp22a_set($order, ['status' => 'cancelled', ...wp22a_back(10001)]), 'service_orders_refund_check');
        schemaRefuses(wp22a_set($order, ['status' => 'cancelled', ...wp22a_back(), 'refund_decided_at' => null]), 'service_orders_refund_check');
        wp22a_set($order, ['status' => 'cancelled', ...wp22a_back()])();
        schemaRefuses(wp22a_set($order, ['refund_bp' => 5000]), 'is decided once');
        schemaAccepts(wp22a_set($order, ['refund_settled_at' => CarbonImmutable::now()]));
        schemaRefuses(wp22a_set($order, ['refund_settled_at' => null]), 'is set once');
    });

    it('is paid in one living basket', function (string $type): void {
        $id = ['purpose_type' => $type, 'purpose_id' => (string) Str::uuid7()];
        $first = Checkout::factory()->create($id);

        schemaRefuses(fn () => Checkout::factory()->create($id), 'checkouts_one_living_sale_unique');
        $first->update(['status' => 'expired']);
        schemaAccepts(fn () => Checkout::factory()->create($id));
    })->with(['service_order', 'package', 'plan']);

    it('goes back for the reasons a partner order can have', function (string $reason): void {
        schemaAccepts(fn () => Refund::factory()->create(['reason_code' => $reason, 'cause_ref' => (string) Str::uuid7()]));
    })->with(['partner_declined', 'partner_silent', 'order_cancelled', 'prescription_stopped']);
});

describe('an order', function (): void {
    it('goes to an upazila and has a whole window', function (): void {
        $from = CarbonImmutable::now()->addDay();

        schemaRefuses(fn () => ServiceOrder::factory()->create(['upazila_id' => Area::factory()->level('district')->create()->id]), 'upazila');
        schemaRefuses(fn () => ServiceOrder::factory()->create(['wanted_from' => $from]), 'service_orders_window_check');
        schemaRefuses(fn () => ServiceOrder::factory()->create(['wanted_from' => $from, 'wanted_to' => $from]), 'service_orders_window_check');
        schemaAccepts(fn () => ServiceOrder::factory()->create(['upazila_id' => Area::factory()->create()->id, 'wanted_from' => $from, 'wanted_to' => $from->addHours(2)]));
    });

    it('ends in the middle of the work when the office stops it', function (): void {
        schemaAccepts(wp22a_set(ServiceOrder::factory()->walkedTo('in_progress')->create(), ['status' => 'cancelled', ...wp22a_back()]));
        schemaRefuses(wp22a_set(ServiceOrder::factory()->walkedTo('completed')->create(), ['status' => 'cancelled', ...wp22a_back()]), 'may not move from completed to cancelled');
    });

    it('stays with its prescription and its consent', function (): void {
        $order = ServiceOrder::factory()->medicine()->create();

        schemaRefuses(wp22a_set($order, ['consent_record_id' => null]), 'prescription and consent never change');
        schemaRefuses(wp22a_set($order, ['prescription_version_id' => PrescriptionVersion::factory()->create()->id]), 'prescription and consent never change');
    });

    it('for the medicines of one prescription lives once', function (): void {
        $version = PrescriptionVersion::factory()->create();
        $first = ServiceOrder::factory()->medicine()->create(['prescription_version_id' => $version->id]);

        schemaRefuses(fn () => ServiceOrder::factory()->medicine()->create(['prescription_version_id' => $version->id]), 'service_orders_one_living_medicine_unique');
        schemaAccepts(fn () => ServiceOrder::factory()->create(['prescription_version_id' => $version->id]));
        wp22a_set($first, ['status' => 'cancelled'])();
        schemaAccepts(fn () => ServiceOrder::factory()->medicine()->create(['prescription_version_id' => $version->id]));
    });

    it('names only lines of its own prescription', function (): void {
        $line = PrescriptionItem::factory()->create();
        $order = ServiceOrder::factory()->medicine()->create(['prescription_version_id' => $line->version_id]);
        $values = ['order_id' => $order->id, 'partner_service_id' => null];

        schemaRefuses(fn () => ServiceOrderItem::factory()->create([...$values, 'prescription_item_id' => PrescriptionItem::factory()->create()->id]), 'is not a line of the prescription');
        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $order->id, 'prescription_item_id' => $line->id]), 'service_order_items_one_thing_check');
        // Also a medicine that the doctor typed and that is not in our list.
        schemaAccepts(fn () => ServiceOrderItem::factory()->create([...$values, 'prescription_item_id' => $line->id]));
        schemaRefuses(fn () => ServiceOrderItem::factory()->create([...$values, 'prescription_item_id' => $line->id]), 'service_order_items_prescription_item_unique');
    });

    it('has a number of a sequence, so that nobody waits', function (): void {
        $first = (int) DB::scalar("SELECT nextval('service_order_number_seq')");

        expect((int) DB::scalar("SELECT nextval('service_order_number_seq')"))->toBe($first + 1);
    });
});

describe('the report of a lab', function (): void {
    it('hangs on an order of the same person', function (): void {
        $order = ServiceOrder::factory()->create();
        $upload = fn (string $personId): Closure => fn () => UploadSession::factory()->create(['service_order_id' => $order->id, 'person_id' => $personId]);

        schemaRefuses($upload(Person::factory()->create()->id), 'upload_sessions_service_order_person_foreign');
        schemaAccepts($upload((string) $order->person_id));
    });

    it('can be withdrawn with a reason, leaves the page then, and only a report of a lab can', function (): void {
        $gone = ['withdrawn_at' => CarbonImmutable::now(), 'withdrawn_reason' => 'wrong_person', 'status' => 'hidden'];

        schemaRefuses(fn () => VaultItem::factory()->create(['source' => 'partner_lab', ...$gone, 'withdrawn_reason' => null]), 'vault_items_withdrawn_check');
        schemaRefuses(fn () => VaultItem::factory()->create(['source' => 'partner_lab', ...$gone, 'withdrawn_reason' => 'no idea']), 'vault_items_withdrawn_check');
        schemaRefuses(fn () => VaultItem::factory()->create(['source' => 'partner_lab', ...$gone, 'status' => 'active']), 'vault_items_withdrawn_check');
        schemaRefuses(fn () => VaultItem::factory()->create(['source' => 'upload', ...$gone]), 'vault_items_withdrawn_check');
        $item = VaultItem::factory()->create(['source' => 'partner_lab', ...$gone]);
        schemaRefuses(fn () => VaultItem::query()->whereKey($item->id)->update(['status' => 'active', 'withdrawn_at' => null, 'withdrawn_reason' => null]), 'was withdrawn');
    });
});

describe('the migration', function (): void {
    it('goes down and up again and leaves the same schema', function (): void {
        $shape = fn (): array => [
            DB::table('information_schema.columns')->where('table_schema', 'public')->orderBy('table_name')->orderBy('column_name')->get(['table_name', 'column_name', 'data_type', 'is_nullable'])->map(fn (object $c): string => implode(' ', (array) $c))->all(),
            DB::table('pg_indexes')->where('schemaname', 'public')->orderBy('indexname')->pluck('indexdef', 'indexname')->all(),
            collect(DB::select("SELECT conrelid::regclass || '.' || conname AS name, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE connamespace = 'public'::regnamespace AND contype <> 'n' ORDER BY 1"))->pluck('def', 'name')->all(),
            collect(DB::select("SELECT tgrelid::regclass || '.' || tgname AS name, pg_get_triggerdef(oid) AS def FROM pg_trigger WHERE NOT tgisinternal ORDER BY 1"))->pluck('def', 'name')->all(),
            collect(DB::select("SELECT proname, md5(prosrc) AS body FROM pg_proc WHERE pronamespace = 'public'::regnamespace ORDER BY 1, 2"))->map(fn (object $f): string => "{$f->proname} {$f->body}")->all(),
        ];
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $up = $shape();
        $all = [WP22A_MIGRATION, ...WP22A_ON_TOP];
        DatabaseHardening::off();
        foreach (array_reverse($all) as $file) {
            (require database_path($file))->down();
        }

        expect(Schema::hasColumn('service_orders', 'priced_at'))->toBeFalse()
            ->and(DB::table('pg_indexes')->where('indexname', 'service_orders_partner_queue_index')->value('indexdef'))->toContain('(partner_id, status, created_at DESC)');
        foreach ($all as $file) {
            (require database_path($file))->up();
        }
        DatabaseHardening::on();
        expect($shape())->toBe($up);
    });

    it('does not go down over orders whose price is fixed', function (): void {
        ServiceOrder::factory()->priced()->create();

        expect(fn () => (require database_path(WP22A_MIGRATION))->down())->toThrow(RuntimeException::class, 'services.enabled_kinds');
    });

    it('does not go down over a question about the share of a partner', function (): void {
        Svc::share(Partner::factory()->create(), 500);

        expect(fn () => (require database_path(WP22A_MIGRATION))->down())->toThrow(RuntimeException::class, 'share of a partner');
    });
});
