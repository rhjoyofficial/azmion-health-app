<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Area;
use App\Modules\Booking\Models\Booking;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Services\Models\CorporateAccount;
use App\Modules\Services\Models\EntitlementUsage;
use App\Modules\Services\Models\InsuranceClaim;
use App\Modules\Services\Models\Package;
use App\Modules\Services\Models\PackagePurchase;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\Plan;
use App\Modules\Services\Models\PlanMember;
use App\Modules\Services\Models\PlanSubscription;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderEvent;
use App\Modules\Services\Models\ServiceOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * M13 Services (spec/02 section 14; plan-WP-05 decisions 2, 4, 5, 10, 14, 15 and review items R2, R3, R13, R17,
 * R19): what the database itself refuses. Single-session proofs first; the deferred mirror check (R17) fires at
 * COMMIT, and RefreshDatabase never commits, so those tests run it with SET CONSTRAINTS ALL IMMEDIATE (repo
 * CLAUDE.md). The caps (entitlement usages of a package and of a plan, plan members) are then raced on two
 * connections that really commit, at READ COMMITTED and REPEATABLE READ (last describe block).
 */

function servicesMissingId(): string
{
    return (string) Str::uuid7();
}

/** Runs every pending deferred check now, exactly as COMMIT would; they stay immediate for the rest of the test. */
function servicesCommitChecks(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

/**
 * Now, with microseconds, for query-builder writes: the builder formats a Carbon value without them (whole seconds),
 * which would put a revoke or removal before a created_at of this same second.
 */
function servicesNow(): string
{
    return CarbonImmutable::now()->format('Y-m-d H:i:s.uP');
}

function servicesDhakaToday(): CarbonImmutable
{
    return CarbonImmutable::now('Asia/Dhaka')->startOfDay();
}

/** The active PU role row that mirrors a partner user (plan-WP-05 R17). */
function servicesMirrorRole(string $partnerId, string $userId): ?UserRole
{
    return UserRole::query()->where('user_id', $userId)->where('scope_type', 'partner')->where('scope_id', $partnerId)
        ->whereNull('revoked_at')->first();
}

/** A package purchase whose package grants $benefits, bought by $person (fresh when null). */
function servicesPurchase(array $benefits = ['gp_consult_count' => 3], ?Person $person = null, array $attributes = []): PackagePurchase
{
    return PackagePurchase::factory()->create([
        'person_id' => ($person ?? Person::factory()->create())->id,
        'package_id' => Package::factory()->create(['benefits' => $benefits])->id,
        ...$attributes,
    ]);
}

/** A package row written with raw jsonb benefits (the model's array cast would re-encode them). */
function servicesRawPackage(string $benefits): void
{
    DB::table('packages')->insert(['code' => 'raw_'.Str::lower(Str::random(10)), 'name_en' => 'Raw', 'name_bn' => 'Raw',
        'price_taka' => 100, 'validity_days' => 30, 'benefits' => DB::raw("'{$benefits}'::jsonb"), 'is_active' => true]);
}

function servicesRawPlan(string $benefits): void
{
    DB::table('plans')->insert(['kind' => 'family', 'code' => 'raw_'.Str::lower(Str::random(10)), 'name_en' => 'Raw', 'name_bn' => 'Raw',
        'price_taka' => 100, 'period_days' => 30, 'max_members' => 2, 'benefits' => DB::raw("'{$benefits}'::jsonb"), 'is_active' => true]);
}

/** One usage of a purchase's benefit by its purchaser. */
function servicesUse(PackagePurchase $purchase, array $attributes = []): EntitlementUsage
{
    return EntitlementUsage::factory()->create([
        'person_id' => $purchase->person_id,
        'source_type' => 'package',
        'source_id' => $purchase->id,
        ...$attributes,
    ]);
}

describe('partners', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => Partner::factory()->create($values), $constraint);
    })->with([
        'kind' => [['kind' => 'shop'], 'partners_kind_check'],
        'status' => [['status' => 'closed'], 'partners_status_check'],
    ]);

    it('refuses a NULL element in areas_served', function (): void {
        schemaRefuses(fn () => DB::table('partners')->insert([
            'kind' => 'lab', 'name' => 'Null area lab', 'status' => 'active', 'areas_served' => DB::raw('ARRAY[NULL]::uuid[]'),
        ]), 'partners_areas_served_check');
    });

    it('takes only an upazila as its home area (core_area_level_guard) and keeps that area (RESTRICT)', function (): void {
        $upazila = Area::factory()->create();

        schemaRefuses(fn () => Partner::factory()->create(['upazila_id' => $upazila->parent_id]), 'partners.upazila_id must name an area of level upazila');
        schemaRefuses(fn () => Partner::factory()->create(['upazila_id' => servicesMissingId()]), 'partners_upazila_id_foreign');
        $partner = Partner::factory()->create(['upazila_id' => $upazila->id]);
        schemaRefuses(fn () => Partner::query()->whereKey($partner->id)->update(['upazila_id' => $upazila->parent_id]), 'must name an area of level upazila');
        schemaRefuses(fn () => Area::query()->whereKey($upazila->id)->delete(), 'partners_upazila_id_foreign');
    });

    it('serves only existing upazilas, and an area it serves cannot be deleted', function (): void {
        $upazila = Area::factory()->create();

        schemaRefuses(fn () => Partner::factory()->create(['areas_served' => [(string) $upazila->parent_id]]), 'every area in areas_served must be an existing upazila');
        schemaRefuses(fn () => Partner::factory()->create(['areas_served' => [servicesMissingId()]]), 'every area in areas_served must be an existing upazila');
        $partner = Partner::factory()->create(['areas_served' => [(string) $upazila->id]]);
        schemaRefuses(fn () => Partner::query()->whereKey($partner->id)->update(['areas_served' => DB::raw("ARRAY['{$upazila->parent_id}']::uuid[]")]),
            'every area in areas_served must be an existing upazila');
        schemaRefuses(fn () => Area::query()->whereKey($upazila->id)->delete(), 'is served by a partner');

        $free = Area::factory()->create();
        schemaAccepts(fn () => Area::query()->whereKey($free->id)->delete());
    });

    it('never changes its kind; name, status and areas may change (R13)', function (): void {
        $partner = Partner::factory()->inUpazila()->create();

        schemaRefuses(fn () => Partner::query()->whereKey($partner->id)->update(['kind' => 'pharmacy']), 'kind never changes');
        schemaAccepts(fn () => Partner::query()->whereKey($partner->id)->update(['name' => 'Renamed lab', 'status' => 'paused',
            'areas_served' => DB::raw("ARRAY['{$partner->upazila_id}', '".Area::factory()->create()->id."']::uuid[]")]));
    });

    it('keeps the indexes the spec asks for', function (): void {
        $indexes = DB::table('pg_indexes')->where('tablename', 'partners')->pluck('indexdef', 'indexname');

        expect($indexes['partners_kind_status_index'] ?? '')->toContain('(kind, status)')
            ->and($indexes['partners_areas_served_index'] ?? '')->toContain('USING gin (areas_served)');
    });
});

describe('partner_users', function (): void {
    it('refuses a role outside the list, a second row for the same pair and a revoke before the start', function (): void {
        schemaRefuses(fn () => PartnerUser::factory()->create(['role' => 'owner']), 'partner_users_role_check');

        $row = PartnerUser::factory()->create();
        schemaRefuses(fn () => PartnerUser::factory()->create(['partner_id' => $row->partner_id, 'user_id' => $row->user_id]), 'partner_users_one_place_unique');
        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => $row->created_at->subDay()]), 'partner_users_revoked_check');
    });

    it('is created active, never changes partner or user, and sets revoked_at once (R2)', function (): void {
        schemaRefuses(fn () => PartnerUser::factory()->create(['revoked_at' => CarbonImmutable::now()]), 'is created active');

        $row = PartnerUser::factory()->create();
        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->update(['partner_id' => Partner::factory()->create()->id]), 'partner and user never change');
        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->update(['user_id' => User::factory()->kind('partner')->create()->id]), 'partner and user never change');
        schemaAccepts(fn () => PartnerUser::query()->whereKey($row->id)->update(['role' => 'manager']));
        schemaAccepts(fn () => PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => servicesNow()]));
        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => null]), 'revoked_at is set once');
        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => CarbonImmutable::now()->addHour()]), 'revoked_at is set once');
    });

    it('revokes the mirrored scoped role when the partner user is revoked, and nothing else (R17)', function (): void {
        $row = PartnerUser::factory()->create();
        // Since 022000 a login works at one place: the row that must stay is that of a colleague.
        $second = PartnerUser::factory()->create(['partner_id' => $row->partner_id]);
        $other = servicesMirrorRole($second->partner_id, $second->user_id);
        expect(servicesMirrorRole($row->partner_id, $row->user_id))->not->toBeNull();

        PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => servicesNow()]);

        expect(servicesMirrorRole($row->partner_id, $row->user_id))->toBeNull()
            ->and(UserRole::query()->whereKey($other->id)->value('revoked_at'))->toBeNull();
        schemaAccepts(fn () => servicesCommitChecks());
    });

    it('refuses at commit an active partner user without its active mirrored role (R17)', function (): void {
        $partner = Partner::factory()->create();
        $user = User::factory()->kind('partner')->create();

        schemaRefuses(function () use ($partner, $user): void {
            DB::table('partner_users')->insert(['partner_id' => $partner->id, 'user_id' => $user->id, 'role' => 'staff']);
            servicesCommitChecks();
        }, 'is active without its active user_roles row');

        // A PU role scoped to another partner is not the mirror.
        schemaRefuses(function () use ($partner, $user): void {
            UserRole::factory()->code('PU')->create(['user_id' => $user->id, 'scope_type' => 'partner', 'scope_id' => Partner::factory()->create()->id]);
            DB::table('partner_users')->insert(['partner_id' => $partner->id, 'user_id' => $user->id, 'role' => 'staff']);
            servicesCommitChecks();
        }, 'is active without its active user_roles row');

        // Mirror first: the check may already be immediate after the refusals above.
        schemaAccepts(function () use ($partner, $user): void {
            UserRole::factory()->code('PU')->create(['user_id' => $user->id, 'scope_type' => 'partner', 'scope_id' => $partner->id]);
            DB::table('partner_users')->insert(['partner_id' => $partner->id, 'user_id' => $user->id, 'role' => 'staff']);
            servicesCommitChecks();
        });
    });

    it('refuses at commit revoking or deleting the mirror behind an active partner user (R17, extra)', function (): void {
        $row = PartnerUser::factory()->create();
        servicesCommitChecks();
        $mirror = servicesMirrorRole($row->partner_id, $row->user_id);

        schemaRefuses(fn () => UserRole::query()->whereKey($mirror->id)->update(['revoked_at' => servicesNow()]), 'is active without its active user_roles row');
        schemaRefuses(fn () => UserRole::query()->whereKey($mirror->id)->delete(), 'is active without its active user_roles row');
        schemaRefuses(fn () => UserRole::query()->whereKey($mirror->id)->update(['scope_id' => Partner::factory()->create()->id]), 'is active without its active user_roles row');

        // Once the partner user is revoked (which revokes the mirror), nothing is left to protect.
        schemaAccepts(fn () => PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => servicesNow()]));
        schemaAccepts(fn () => UserRole::query()->whereKey($mirror->id)->delete());
    });

    it('refuses deleting an active partner user and TRUNCATE; a revoked one may go', function (): void {
        $row = PartnerUser::factory()->create();

        schemaRefuses(fn () => PartnerUser::query()->whereKey($row->id)->delete(), 'revoke it first');
        // TRUNCATE waits for no deferred event: fire the pending mirror check first.
        servicesCommitChecks();
        schemaRefuses(fn () => DB::statement('TRUNCATE partner_users'), 'partner_users: TRUNCATE refused');
        PartnerUser::query()->whereKey($row->id)->update(['revoked_at' => servicesNow()]);
        schemaAccepts(fn () => PartnerUser::query()->whereKey($row->id)->delete());
    });

    it('keeps the partner and the login while a partner user names them (RESTRICT)', function (): void {
        $row = PartnerUser::factory()->create();

        schemaRefuses(fn () => Partner::query()->whereKey($row->partner_id)->delete(), 'partner_users_partner_id_foreign');
        schemaRefuses(fn () => User::query()->whereKey($row->user_id)->delete(), 'partner_users_user_id_foreign');
    });
});

describe('partner_services', function (): void {
    it('refuses values outside the spec rules and a second code at one partner', function (): void {
        schemaRefuses(fn () => PartnerService::factory()->create(['kind' => 'massage']), 'partner_services_kind_check');
        schemaRefuses(fn () => PartnerService::factory()->create(['price_taka' => -1]), 'partner_services_price_taka_check');
        schemaAccepts(fn () => PartnerService::factory()->create(['price_taka' => 0]));

        $service = PartnerService::factory()->create();
        schemaRefuses(fn () => PartnerService::factory()->create(['partner_id' => $service->partner_id, 'code' => $service->code]), 'partner_services_partner_code_unique');
        schemaAccepts(fn () => PartnerService::factory()->create(['code' => $service->code]));
    });

    it('never changes partner or code; name, price and active flag may change (R13)', function (): void {
        $service = PartnerService::factory()->create();

        schemaRefuses(fn () => PartnerService::query()->whereKey($service->id)->update(['partner_id' => Partner::factory()->create()->id]), 'partner and code never change');
        schemaRefuses(fn () => PartnerService::query()->whereKey($service->id)->update(['code' => 'OTHER-1']), 'partner and code never change');
        schemaAccepts(fn () => PartnerService::query()->whereKey($service->id)->update(['name_en' => 'New name', 'price_taka' => 450, 'is_active' => false]));
    });

    it('goes with its partner (CASCADE) unless an order line uses it (RESTRICT)', function (): void {
        $service = PartnerService::factory()->create();
        schemaAccepts(fn () => Partner::query()->whereKey($service->partner_id)->delete());
        expect(PartnerService::query()->whereKey($service->id)->exists())->toBeFalse();

        $item = ServiceOrderItem::factory()->create();
        schemaRefuses(fn () => PartnerService::query()->whereKey($item->partner_service_id)->delete(), 'service_order_items_partner_service_id_foreign');
    });
});

describe('service_orders', function (): void {
    it('refuses values outside the spec rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => ServiceOrder::factory()->create($values()), $constraint);
    })->with([
        'kind' => [fn () => ['kind' => 'surgery'], 'service_orders_kind_check'],
        'status' => [fn () => ['status' => 'lost'], 'service_orders_status_check'],
        'negative total' => [fn () => ['total_taka' => -1], 'service_orders_total_taka_check'],
        'medicine without consent (BR-05)' => [fn () => ['kind' => 'medicine'], 'service_orders_consent_check'],
    ]);

    it('keeps order numbers unique and accepts a medicine order with the person\'s consent', function (): void {
        $order = ServiceOrder::factory()->create();

        schemaRefuses(fn () => ServiceOrder::factory()->create(['number' => $order->number]), 'service_orders_number_unique');
        schemaAccepts(fn () => ServiceOrder::factory()->medicine()->create(['total_taka' => 0]));
    });

    it('takes a consent record of the ordered-for person only (composite FK)', function (): void {
        $other = ConsentRecord::factory()->create();

        schemaRefuses(fn () => ServiceOrder::factory()->create(['kind' => 'medicine', 'consent_record_id' => $other->id]), 'service_orders_consent_person_foreign');
    });

    it('is created requested: a later status at insert is refused (R2)', function (string $status): void {
        schemaRefuses(fn () => ServiceOrder::factory()->create(['status' => $status, 'scheduled_for' => CarbonImmutable::now()]), 'is created requested');
    })->with(['accepted', 'scheduled', 'in_progress', 'completed', 'cancelled', 'rejected']);

    it('moves along the status machine', function (string $from, string $to): void {
        $order = ServiceOrder::factory()->sent()->walkedTo($from)->create();
        // A paid order that ends says what goes back (plan-WP-22, 022000).
        $back = in_array($to, ['cancelled', 'rejected'], true) ? ['refund_bp' => 10000, 'refund_reason' => 'order_cancelled', 'refund_decided_at' => CarbonImmutable::now()] : [];

        schemaAccepts(fn () => ServiceOrder::query()->whereKey($order->id)->update(['status' => $to, 'scheduled_for' => CarbonImmutable::now(), ...$back]));
    })->with([
        ['requested', 'accepted'], ['requested', 'rejected'], ['requested', 'cancelled'],
        ['accepted', 'scheduled'], ['accepted', 'in_progress'], ['accepted', 'cancelled'],
        ['scheduled', 'in_progress'], ['scheduled', 'cancelled'], ['in_progress', 'completed'], ['in_progress', 'cancelled'],
    ]);

    it('refuses every other status move (R2)', function (string $from, string $to): void {
        $order = ServiceOrder::factory()->walkedTo($from)->create();

        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['status' => $to, 'scheduled_for' => CarbonImmutable::now()]),
            "may not move from {$from} to {$to}");
    })->with([
        ['requested', 'scheduled'], ['requested', 'in_progress'], ['requested', 'completed'],
        ['accepted', 'requested'], ['accepted', 'completed'], ['accepted', 'rejected'],
        ['scheduled', 'completed'], ['scheduled', 'accepted'], ['in_progress', 'scheduled'],
        ['completed', 'cancelled'], ['completed', 'in_progress'], ['cancelled', 'requested'], ['rejected', 'accepted'],
    ]);

    it('needs a time once scheduled (extra CHECK)', function (): void {
        $order = ServiceOrder::factory()->walkedTo('accepted')->create();

        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['status' => 'scheduled']), 'service_orders_scheduled_check');
    });

    it('never changes number, kind, person, orderer or partner; the checkout is set once (extra)', function (string $column, Closure $value): void {
        $order = ServiceOrder::factory()->create();

        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update([$column => $value()]), 'number, kind, person, orderer and partner never change');
    })->with([
        'number' => ['number', fn () => 'SO-2026-999999'],
        'kind' => ['kind', fn () => 'lab_home_collection'],
        'person' => ['person_id', fn () => Person::factory()->create()->id],
        'orderer' => ['ordered_by', fn () => User::factory()->create()->id],
        'partner' => ['partner_id', fn () => Partner::factory()->create()->id],
    ]);

    it('takes only a checkout for this order and this person, once (composite FKs)', function (): void {
        $order = ServiceOrder::factory()->priced()->create();
        $forOrder = fn (array $values = []) => Checkout::factory()->create([
            'person_id' => $order->person_id, 'purpose_type' => 'service_order', 'purpose_id' => $order->id, ...$values]);

        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['checkout_id' => Checkout::factory()->create(['person_id' => $order->person_id])->id]),
            'service_orders_checkout_purpose_foreign');
        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['checkout_id' => $forOrder(['person_id' => Person::factory(), 'status' => 'expired'])->id]),
            'service_orders_checkout_person_foreign');
        $checkout = $forOrder();
        schemaAccepts(fn () => ServiceOrder::query()->whereKey($order->id)->update(['checkout_id' => $checkout->id]));
        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['checkout_id' => $forOrder(['status' => 'expired'])->id]), 'its checkout is set once');
        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->update(['checkout_id' => null]), 'its checkout is set once');
        schemaRefuses(fn () => Checkout::query()->whereKey($checkout->id)->delete(), 'service_orders_checkout');
    });

    it('is never deleted or truncated (R2) and keeps its partner, person and prescription version (RESTRICT)', function (): void {
        $order = ServiceOrder::factory()->create();

        schemaRefuses(fn () => ServiceOrder::query()->whereKey($order->id)->delete(), 'is never deleted');
        schemaRefuses(fn () => DB::statement('TRUNCATE service_orders CASCADE'), 'service_orders: TRUNCATE refused');
        schemaRefuses(fn () => Partner::query()->whereKey($order->partner_id)->delete(), 'service_orders_partner_id_foreign');
        schemaRefuses(fn () => Person::query()->whereKey($order->person_id)->delete(), 'service_orders_person_id_foreign');
    });

    it('keeps the composite FK targets the lead joins in 001900 and the indexes the spec asks for', function (): void {
        $constraints = DB::table('pg_constraint')->where('conrelid', DB::raw("'service_orders'::regclass"))->pluck('conname')->all();
        $indexes = DB::table('pg_indexes')->where('tablename', 'service_orders')->pluck('indexdef', 'indexname');

        expect($constraints)->toContain('service_orders_id_partner_unique', 'service_orders_id_person_unique')
            ->and($indexes['service_orders_partner_queue_index'] ?? '')->toContain('(partner_id, status, sent_at DESC, id DESC) WHERE (sent_at IS NOT NULL)')
            ->and($indexes['service_orders_person_index'] ?? '')->toContain('(person_id, created_at DESC)')
            ->and($indexes['service_orders_status_index'] ?? '')->toContain('(status)');
    });
});

describe('service_order_items', function (): void {
    it('refuses values outside the spec rules', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ServiceOrderItem::factory()->create($values), $constraint);
    })->with([
        'neither service nor medicine' => [['partner_service_id' => null], 'service_order_items_one_thing_check'],
        'zero quantity' => [['quantity' => 0, 'line_total_taka' => 0], 'service_order_items_quantity_check'],
        // A negative price always breaks a line total CHECK too; PostgreSQL names the one that sorts first.
        'negative price (shadowed)' => [['unit_price_taka' => -1, 'line_total_taka' => -1], 'service_order_items_line_total_taka_check'],
        'total is not quantity x price' => [['quantity' => 2, 'unit_price_taka' => 300, 'line_total_taka' => 500], 'service_order_items_line_total_check'],
    ]);

    it('refuses a line with both a service and a medicine', function (): void {
        $order = ServiceOrder::factory()->medicine()->create();
        $service = PartnerService::factory()->create(['partner_id' => $order->partner_id, 'kind' => 'delivery_fee']);

        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $order->id, 'partner_service_id' => $service->id,
            'medicine_id' => Medicine::factory()->create()->id]), 'service_order_items_one_thing_check');
    });

    it('takes only a service of the order\'s own partner (trigger, decision 5)', function (): void {
        $order = ServiceOrder::factory()->create();
        $foreign = PartnerService::factory()->create();

        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $order->id, 'partner_service_id' => $foreign->id]), 'is not a service of the order\'s partner');
        $item = ServiceOrderItem::factory()->create(['order_id' => $order->id]);
        schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($item->id)->update(['partner_service_id' => $foreign->id]), 'is not a service of the order\'s partner');
        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $order->id, 'partner_service_id' => servicesMissingId()]), 'service_order_items_partner_service_id_foreign');
    });

    it('takes a medicine line only on a medicine order, and never moves a line to another order (extra)', function (): void {
        $medicine = Medicine::factory()->create();
        $labOrder = ServiceOrder::factory()->create();
        $pharmacyOrder = ServiceOrder::factory()->medicine()->create();

        schemaRefuses(fn () => ServiceOrderItem::factory()->create(['order_id' => $labOrder->id, 'partner_service_id' => null, 'medicine_id' => $medicine->id]),
            'a medicine line belongs only on a medicine order');
        $line = ServiceOrderItem::factory()->create(['order_id' => $pharmacyOrder->id, 'partner_service_id' => null, 'medicine_id' => $medicine->id]);
        schemaRefuses(fn () => ServiceOrderItem::query()->whereKey($line->id)->update(['order_id' => ServiceOrder::factory()->medicine()->create()->id]), 'its order never changes');
        schemaRefuses(fn () => Medicine::query()->whereKey($medicine->id)->delete(), 'service_order_items_medicine_id_foreign');
    });
});

describe('service_order_events', function (): void {
    it('refuses statuses outside the order list and a missing to_status', function (array $values, string $constraint): void {
        schemaRefuses(fn () => ServiceOrderEvent::factory()->create($values), $constraint);
    })->with([
        'from status' => [['from_status' => 'lost'], 'service_order_events_from_status_check'],
        'to status' => [['to_status' => 'lost'], 'service_order_events_to_status_check'],
        'no to status' => [['to_status' => null], 'not-null constraint'],
    ]);

    it('is append-only: UPDATE, DELETE and TRUNCATE are refused', function (): void {
        $event = ServiceOrderEvent::factory()->create(['from_status' => 'requested', 'to_status' => 'accepted', 'by_user_id' => User::factory()]);

        schemaRefuses(fn () => ServiceOrderEvent::query()->whereKey($event->id)->update(['note' => 'changed']), 'append-only table service_order_events');
        schemaRefuses(fn () => ServiceOrderEvent::query()->whereKey($event->id)->delete(), 'append-only table service_order_events');
        schemaRefuses(fn () => DB::statement('TRUNCATE service_order_events'), 'append-only table service_order_events');
        schemaRefuses(fn () => User::query()->whereKey($event->by_user_id)->delete(), 'service_order_events_by_user_id_foreign');
    });
});

describe('packages and plans', function (): void {
    it('refuses benefits that are not `_count` whole numbers >= 1 or `_bp` 0 to 10000 (R3)', function (string $benefits): void {
        schemaRefuses(fn () => servicesRawPackage($benefits), 'packages_benefits_check');
        schemaRefuses(fn () => servicesRawPlan($benefits), 'plans_benefits_check');
    })->with([
        'an array' => ['[1, 2]'],
        'a key with no suffix (spec example)' => ['{"gp_consult": 3}'],
        'a zero count' => ['{"gp_consult_count": 0}'],
        'a fractional count' => ['{"gp_consult_count": 1.5}'],
        'a count as text' => ['{"gp_consult_count": "3"}'],
        'a negative rate' => ['{"lab_discount_bp": -1}'],
        'a rate over 100%' => ['{"lab_discount_bp": 10001}'],
        'a count past integer' => ['{"gp_consult_count": 2147483648}'],
    ]);

    it('accepts the edges of the benefit rule', function (): void {
        schemaAccepts(fn () => Package::factory()->create(['benefits' => ['gp_consult_count' => 1, 'lab_discount_bp' => 0]]));
        schemaAccepts(fn () => Package::factory()->create(['benefits' => ['lab_discount_bp' => 10000]]));
        schemaAccepts(fn () => servicesRawPackage('{}'));
        schemaAccepts(fn () => servicesRawPlan('{"gp_consult_count": 2147483647}'));
    });

    it('refuses the other values outside the rules', function (Closure $write, string $constraint): void {
        schemaRefuses($write, $constraint);
    })->with([
        'package price' => [fn () => Package::factory()->create(['price_taka' => -1]), 'packages_price_taka_check'],
        'package validity' => [fn () => Package::factory()->create(['validity_days' => 0]), 'packages_validity_days_check'],
        'package code twice' => [fn () => Package::factory()->create(['code' => Package::factory()->create()->code]), 'packages_code_unique'],
        'plan kind' => [fn () => Plan::factory()->create(['kind' => 'solo']), 'plans_kind_check'],
        'plan price' => [fn () => Plan::factory()->create(['price_taka' => -1]), 'plans_price_taka_check'],
        'plan period' => [fn () => Plan::factory()->create(['period_days' => 0]), 'plans_period_days_check'],
        'plan members' => [fn () => Plan::factory()->create(['max_members' => 0]), 'plans_max_members_check'],
        'plan code twice' => [fn () => Plan::factory()->create(['code' => Plan::factory()->create()->code]), 'plans_code_unique'],
    ]);
});

describe('package_purchases', function (): void {
    it('refuses values outside the rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => PackagePurchase::factory()->create($values()), $constraint);
    })->with([
        'status' => [fn () => ['status' => 'paused'], 'package_purchases_status_check'],
        'ends when it starts' => [fn () => ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-01'], 'package_purchases_period_check'],
        'snapshot key with no suffix' => [fn () => ['benefits_snapshot' => ['gp_consult' => 3]], 'package_purchases_benefits_snapshot_check'],
    ]);

    it('is created active: expired or refunded at insert is refused (R2)', function (string $status): void {
        schemaRefuses(fn () => PackagePurchase::factory()->create(['status' => $status]), 'is created active');
    })->with(['expired', 'refunded']);

    it('moves only active -> expired | refunded (R2)', function (): void {
        $expired = PackagePurchase::factory()->create();
        $refunded = PackagePurchase::factory()->create();

        schemaAccepts(fn () => PackagePurchase::query()->whereKey($expired->id)->update(['status' => 'expired']));
        schemaAccepts(fn () => PackagePurchase::query()->whereKey($refunded->id)->update(['status' => 'refunded']));
        schemaRefuses(fn () => PackagePurchase::query()->whereKey($expired->id)->update(['status' => 'active']), 'may not move from expired to active');
        schemaRefuses(fn () => PackagePurchase::query()->whereKey($expired->id)->update(['status' => 'refunded']), 'may not move from expired to refunded');
        schemaRefuses(fn () => PackagePurchase::query()->whereKey($refunded->id)->update(['status' => 'expired']), 'may not move from refunded to expired');
    });

    it('never changes who, what, the snapshot or the period (R2)', function (string $column, Closure $value): void {
        $purchase = PackagePurchase::factory()->create();

        schemaRefuses(fn () => PackagePurchase::query()->whereKey($purchase->id)->update([$column => $value($purchase)]), 'never change');
    })->with([
        'person' => ['person_id', fn () => Person::factory()->create()->id],
        'package' => ['package_id', fn () => Package::factory()->create()->id],
        'snapshot' => ['benefits_snapshot', fn () => DB::raw('\'{"gp_consult_count": 99}\'::jsonb')],
        'start' => ['starts_on', fn (PackagePurchase $p) => $p->starts_on->subDay()->toDateString()],
        'end' => ['ends_on', fn (PackagePurchase $p) => $p->ends_on->addYear()->toDateString()],
    ]);

    it('takes only a checkout for this purchase and this person (composite FKs)', function (): void {
        $person = Person::factory()->create();
        $id = servicesMissingId();
        $base = ['id' => $id, 'person_id' => $person->id];

        schemaRefuses(fn () => PackagePurchase::factory()->create([...$base, 'checkout_id' => Checkout::factory()->create(['person_id' => $person->id])->id]),
            'package_purchases_checkout_purpose_foreign');
        schemaRefuses(fn () => PackagePurchase::factory()->create([...$base, 'checkout_id' => Checkout::factory()->create(['purpose_type' => 'package', 'purpose_id' => $id])->id]),
            'package_purchases_checkout_person_foreign');
        $purchase = PackagePurchase::factory()->create($base);
        schemaRefuses(fn () => PackagePurchase::query()->whereKey($purchase->id)->update(['checkout_id' => Checkout::factory()->create(['person_id' => $person->id, 'purpose_type' => 'package', 'purpose_id' => $id, 'status' => 'expired'])->id]),
            'never change');
        schemaRefuses(fn () => Package::query()->whereKey($purchase->package_id)->delete(), 'package_purchases_package_id_foreign');
    });

    it('is never deleted or truncated (R2)', function (): void {
        $purchase = PackagePurchase::factory()->create();

        schemaRefuses(fn () => PackagePurchase::query()->whereKey($purchase->id)->delete(), 'package_purchases: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE package_purchases'), 'package_purchases: TRUNCATE refused');
    });
});

describe('plan_subscriptions', function (): void {
    it('refuses values outside the rules', function (Closure $values, string $constraint): void {
        schemaRefuses(fn () => PlanSubscription::factory()->create($values()), $constraint);
    })->with([
        'holder and company' => [fn () => ['corporate_account_id' => CorporateAccount::factory()->create()->id], 'plan_subscriptions_holder_check'],
        'neither holder nor company' => [fn () => ['holder_user_id' => null], 'plan_subscriptions_holder_check'],
        'status' => [fn () => ['status' => 'paused'], 'plan_subscriptions_status_check'],
        'ends before it starts' => [fn () => ['starts_on' => '2026-12-02', 'ends_on' => '2026-12-01'], 'plan_subscriptions_period_check'],
        'snapshot' => [fn () => ['benefits_snapshot' => ['gp_consult_count' => 0]], 'plan_subscriptions_benefits_snapshot_check'],
    ]);

    it('accepts a company subscription', function (): void {
        schemaAccepts(fn () => PlanSubscription::factory()->corporate()->create());
    });

    it('is created active and moves only active -> expired | cancelled (R2)', function (): void {
        schemaRefuses(fn () => PlanSubscription::factory()->create(['status' => 'expired']), 'is created active');
        schemaRefuses(fn () => PlanSubscription::factory()->create(['status' => 'cancelled']), 'is created active');
        $one = PlanSubscription::factory()->create();
        $two = PlanSubscription::factory()->create();

        schemaAccepts(fn () => PlanSubscription::query()->whereKey($one->id)->update(['status' => 'expired']));
        schemaAccepts(fn () => PlanSubscription::query()->whereKey($two->id)->update(['status' => 'cancelled']));
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($one->id)->update(['status' => 'active']), 'may not move from expired to active');
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($two->id)->update(['status' => 'expired']), 'may not move from cancelled to expired');
    });

    it('never changes plan, holder, company, snapshot or period; the checkout is set once, for this subscription (R2)', function (): void {
        $sub = PlanSubscription::factory()->create();
        $holderPerson = Person::factory()->create(['user_id' => $sub->holder_user_id]);
        $checkout = fn (string $status = 'open') => Checkout::factory()->create(['person_id' => $holderPerson->id, 'purpose_type' => 'plan', 'purpose_id' => $sub->id, 'status' => $status]);

        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['plan_id' => Plan::factory()->create()->id]), 'never change');
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['holder_user_id' => User::factory()->create()->id]), 'never change');
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['ends_on' => $sub->ends_on->addDay()->toDateString()]), 'never change');
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['benefits_snapshot' => DB::raw('\'{"gp_consult_count": 99}\'::jsonb')]), 'never change');
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['checkout_id' => Checkout::factory()->create()->id]), 'plan_subscriptions_checkout_purpose_foreign');
        schemaAccepts(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['checkout_id' => $checkout()->id]));
        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->update(['checkout_id' => $checkout('expired')->id]), 'its checkout is set once');
        schemaRefuses(fn () => Plan::query()->whereKey($sub->plan_id)->delete(), 'plan_subscriptions_plan_id_foreign');
        $plain = PlanSubscription::factory()->create();
        schemaRefuses(fn () => User::query()->whereKey($plain->holder_user_id)->delete(), 'plan_subscriptions_holder_user_id_foreign');
    });

    it('is never deleted or truncated (R2)', function (): void {
        $sub = PlanSubscription::factory()->create();

        schemaRefuses(fn () => PlanSubscription::query()->whereKey($sub->id)->delete(), 'plan_subscriptions: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE plan_subscriptions CASCADE'), 'plan_subscriptions: TRUNCATE refused');
    });
});

describe('plan_members', function (): void {
    it('is created active, keeps one active row per person, and refuses a removal before the add', function (): void {
        $member = PlanMember::factory()->create();

        schemaRefuses(fn () => PlanMember::factory()->create(['removed_at' => CarbonImmutable::now()]), 'is created active');
        schemaRefuses(fn () => PlanMember::factory()->create(['subscription_id' => $member->subscription_id, 'person_id' => $member->person_id]), 'plan_members_active_unique');
        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['removed_at' => $member->added_at->subMinute()]), 'plan_members_removed_check');

        PlanMember::query()->whereKey($member->id)->update(['removed_at' => servicesNow()]);
        schemaAccepts(fn () => PlanMember::factory()->create(['subscription_id' => $member->subscription_id, 'person_id' => $member->person_id]));
    });

    it('never changes subscription, person or added_at, and sets removed_at once (R2)', function (): void {
        $member = PlanMember::factory()->create();

        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['person_id' => Person::factory()->create()->id]), 'never change');
        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['subscription_id' => PlanSubscription::factory()->create()->id]), 'never change');
        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['added_at' => $member->added_at->subDay()]), 'never change');
        PlanMember::query()->whereKey($member->id)->update(['removed_at' => servicesNow()]);
        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['removed_at' => null]), 'removed_at is set once');
        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->update(['removed_at' => CarbonImmutable::now()->addHour()]), 'removed_at is set once');
    });

    it('refuses more active members than the plan allows; a removal frees a seat (decision 10)', function (): void {
        $sub = PlanSubscription::factory()->create(['plan_id' => Plan::factory()->create(['max_members' => 2])->id]);
        $first = PlanMember::factory()->create(['subscription_id' => $sub->id]);
        PlanMember::factory()->create(['subscription_id' => $sub->id]);

        schemaRefuses(fn () => PlanMember::factory()->create(['subscription_id' => $sub->id]), 'would have 3 active members');
        PlanMember::query()->whereKey($first->id)->update(['removed_at' => servicesNow()]);
        schemaAccepts(fn () => PlanMember::factory()->create(['subscription_id' => $sub->id]));
    });

    it('adds no member to a subscription that is not active', function (): void {
        $sub = PlanSubscription::factory()->create();
        PlanSubscription::query()->whereKey($sub->id)->update(['status' => 'cancelled']);

        schemaRefuses(fn () => PlanMember::factory()->create(['subscription_id' => $sub->id]), 'is cancelled: no member can be added');
    });

    it('is never deleted or truncated (R2)', function (): void {
        $member = PlanMember::factory()->create();

        schemaRefuses(fn () => PlanMember::query()->whereKey($member->id)->delete(), 'plan_members: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE plan_members'), 'plan_members: TRUNCATE refused');
        schemaRefuses(fn () => Person::query()->whereKey($member->person_id)->delete(), 'plan_members_person_id_foreign');
    });
});

describe('entitlement_usages', function (): void {
    it('refuses values outside the rules', function (array $values, string $constraint): void {
        $purchase = servicesPurchase(['gp_consult_count' => 3, 'lab_discount_bp' => 1000]);

        schemaRefuses(fn () => servicesUse($purchase, $values), $constraint);
    })->with([
        'source type' => [['source_type' => 'coupon'], 'entitlement_usages_source_type_check'],
        'a rate key is not a count (R3)' => [['benefit_key' => 'lab_discount_bp'], 'entitlement_usages_benefit_key_check'],
    ]);

    it('is for at most one booking or order, of the same person (composite FKs)', function (): void {
        $purchase = servicesPurchase();
        $person = Person::query()->findOrFail($purchase->person_id);
        $booking = Booking::factory()->create(['person_id' => $person->id]);
        $order = ServiceOrder::factory()->create(['person_id' => $person->id]);

        schemaRefuses(fn () => servicesUse($purchase, ['booking_id' => $booking->id, 'service_order_id' => $order->id]), 'entitlement_usages_target_check');
        schemaRefuses(fn () => servicesUse($purchase, ['booking_id' => Booking::factory()->create()->id]), 'entitlement_usages_booking_person_foreign');
        schemaRefuses(fn () => servicesUse($purchase, ['service_order_id' => ServiceOrder::factory()->create()->id]), 'entitlement_usages_service_order_person_foreign');
        schemaAccepts(fn () => servicesUse($purchase, ['booking_id' => $booking->id]));
        schemaAccepts(fn () => servicesUse($purchase, ['service_order_id' => $order->id]));
        schemaRefuses(fn () => Booking::query()->whereKey($booking->id)->delete(), 'entitlement_usages_booking_person_foreign');
    });

    it('uses a benefit once per live booking and once per live order and benefit; a reversal frees it', function (): void {
        $purchase = servicesPurchase(['gp_consult_count' => 5, 'nurse_visit_count' => 5]);
        $booking = Booking::factory()->create(['person_id' => $purchase->person_id]);
        $order = ServiceOrder::factory()->create(['person_id' => $purchase->person_id]);
        $first = servicesUse($purchase, ['booking_id' => $booking->id]);
        servicesUse($purchase, ['service_order_id' => $order->id]);

        schemaRefuses(fn () => servicesUse($purchase, ['booking_id' => $booking->id]), 'entitlement_usages_one_live_per_booking_unique');
        schemaRefuses(fn () => servicesUse($purchase, ['service_order_id' => $order->id]), 'entitlement_usages_one_live_per_order_benefit_unique');
        schemaAccepts(fn () => servicesUse($purchase, ['service_order_id' => $order->id, 'benefit_key' => 'nurse_visit_count']));
        EntitlementUsage::query()->whereKey($first->id)->update(['reversed_at' => servicesNow()]);
        schemaAccepts(fn () => servicesUse($purchase, ['booking_id' => $booking->id]));
    });

    it('is created live, not in the future, and never changes its keys; reversed_at is set once and not before used_at (R2, R19)', function (): void {
        $purchase = servicesPurchase();

        schemaRefuses(fn () => servicesUse($purchase, ['reversed_at' => CarbonImmutable::now()]), 'is created live');
        schemaRefuses(fn () => servicesUse($purchase, ['used_at' => CarbonImmutable::now()->addMinutes(5)]), 'lies in the future');
        $usage = servicesUse($purchase);
        foreach (['benefit_key' => 'nurse_visit_count', 'person_id' => Person::factory()->create()->id, 'source_id' => servicesPurchase()->id,
            'source_type' => 'plan', 'booking_id' => Booking::factory()->create(['person_id' => $purchase->person_id])->id,
            'used_at' => $usage->used_at->subMinute()] as $column => $value) {
            schemaRefuses(fn () => EntitlementUsage::query()->whereKey($usage->id)->update([$column => $value]), 'never change');
        }
        schemaRefuses(fn () => EntitlementUsage::query()->whereKey($usage->id)->update(['reversed_at' => $usage->used_at->subMinute()]), 'entitlement_usages_reversed_check');
        EntitlementUsage::query()->whereKey($usage->id)->update(['reversed_at' => servicesNow()]);
        schemaRefuses(fn () => EntitlementUsage::query()->whereKey($usage->id)->update(['reversed_at' => null]), 'reversed_at is set once');
        schemaRefuses(fn () => EntitlementUsage::query()->whereKey($usage->id)->update(['reversed_at' => CarbonImmutable::now()->addHour()]), 'reversed_at is set once');
    });

    it('refuses a usage of a source that does not exist, is not active, or does not cover today (R19)', function (): void {
        $person = Person::factory()->create();
        $today = servicesDhakaToday();
        $expired = servicesPurchase(person: $person);
        PackagePurchase::query()->whereKey($expired->id)->update(['status' => 'expired']);
        $future = servicesPurchase(person: $person, attributes: ['starts_on' => $today->addDay()->toDateString(), 'ends_on' => $today->addDays(30)->toDateString()]);
        $ended = servicesPurchase(person: $person, attributes: ['starts_on' => $today->subDays(30)->toDateString(), 'ends_on' => $today->toDateString()]);
        $startsToday = servicesPurchase(person: $person, attributes: ['starts_on' => $today->toDateString(), 'ends_on' => $today->addDay()->toDateString()]);

        schemaRefuses(fn () => EntitlementUsage::factory()->create(['person_id' => $person->id, 'source_id' => servicesMissingId()]), 'does not exist');
        schemaRefuses(fn () => EntitlementUsage::factory()->create(['person_id' => $person->id, 'source_type' => 'plan', 'source_id' => $expired->id]), 'does not exist');
        schemaRefuses(fn () => servicesUse($expired), 'is expired, not active');
        schemaRefuses(fn () => servicesUse($future), 'not today');
        schemaRefuses(fn () => servicesUse($ended), 'not today');
        schemaAccepts(fn () => servicesUse($startsToday));
    });

    it('lets only the purchaser use a package, and only a benefit its snapshot holds (R3)', function (): void {
        $purchase = servicesPurchase(['gp_consult_count' => 3, 'lab_discount_bp' => 1000]);

        schemaRefuses(fn () => servicesUse($purchase, ['person_id' => Person::factory()->create()->id]), 'did not buy package purchase');
        schemaRefuses(fn () => servicesUse($purchase, ['benefit_key' => 'nurse_visit_count']), 'is not in the snapshot');
    });

    it('refuses a use past the bought count; a reversal frees one (decision 10)', function (): void {
        $purchase = servicesPurchase(['gp_consult_count' => 2]);
        $first = servicesUse($purchase);
        servicesUse($purchase);

        schemaRefuses(fn () => servicesUse($purchase), 'would use benefit gp_consult_count 3 times, more than the 2 bought');
        EntitlementUsage::query()->whereKey($first->id)->update(['reversed_at' => servicesNow()]);
        schemaAccepts(fn () => servicesUse($purchase));
    });

    it('lets only an active member use a plan, within the plan\'s count', function (): void {
        $sub = PlanSubscription::factory()->create(['plan_id' => Plan::factory()->create(['benefits' => ['gp_consult_count' => 1]])->id]);
        $member = PlanMember::factory()->create(['subscription_id' => $sub->id]);
        $removed = PlanMember::factory()->create(['subscription_id' => $sub->id]);
        PlanMember::query()->whereKey($removed->id)->update(['removed_at' => servicesNow()]);
        $use = fn (string $person) => EntitlementUsage::factory()->create(['person_id' => $person, 'source_type' => 'plan', 'source_id' => $sub->id]);

        schemaRefuses(fn () => $use(Person::factory()->create()->id), 'is not an active member of plan subscription');
        schemaRefuses(fn () => $use($removed->person_id), 'is not an active member of plan subscription');
        schemaAccepts(fn () => $use($member->person_id));
        schemaRefuses(fn () => $use($member->person_id), 'more than the 1 bought');
        PlanSubscription::query()->whereKey($sub->id)->update(['status' => 'cancelled']);
        EntitlementUsage::query()->where('source_id', $sub->id)->update(['reversed_at' => servicesNow()]);
        schemaRefuses(fn () => $use($member->person_id), 'is cancelled, not active');
    });

    it('is never deleted or truncated (R2), and keeps the UNIQUE the lead\'s booking FK targets', function (): void {
        $usage = EntitlementUsage::factory()->create();

        schemaRefuses(fn () => EntitlementUsage::query()->whereKey($usage->id)->delete(), 'entitlement_usages: DELETE refused');
        // bookings points here since 2026_12_14_001900, so a plain TRUNCATE is refused by PostgreSQL's FK rule first:
        // CASCADE reaches the table's own refusal.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        schemaRefuses(fn () => DB::statement('TRUNCATE entitlement_usages CASCADE'), 'TRUNCATE refused');
        expect(DB::table('pg_constraint')->where('conname', 'entitlement_usages_id_booking_unique')->value('contype'))->toBe('u')
            ->and(DB::table('pg_indexes')->where('indexname', 'entitlement_usages_source_index')->value('indexdef'))
            ->toContain('(source_type, source_id, benefit_key)');
    });
});

describe('insurance_claims', function (): void {
    it('refuses values outside the rules (each value breaks one CHECK)', function (array $values, string $constraint): void {
        schemaRefuses(fn () => InsuranceClaim::factory()->create($values), $constraint);
    })->with([
        'nothing claimed' => [['claimed_taka' => 0], 'insurance_claims_claimed_taka_check'],
        'negative approval' => [['approved_taka' => -1], 'insurance_claims_approved_taka_check'],
        'approved more than claimed' => [['approved_taka' => 2001], 'insurance_claims_approved_within_check'],
        'status' => [['status' => 'lost'], 'insurance_claims_status_check'],
    ]);

    it('refuses a NULL document id', function (): void {
        schemaRefuses(function (): void {
            $claim = InsuranceClaim::factory()->create();
            InsuranceClaim::query()->whereKey($claim->id)->update(['document_file_ids' => DB::raw('ARRAY[NULL]::uuid[]')]);
        }, 'insurance_claims_document_file_ids_check');
    });

    it('needs the submission time, the decision time and the approved amount for those statuses (extra CHECKs, decision 15)', function (): void {
        $draft = InsuranceClaim::factory()->create();
        $submitted = InsuranceClaim::factory()->walkedTo('submitted')->create();

        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($draft->id)->update(['status' => 'submitted']), 'insurance_claims_submitted_check');
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($submitted->id)->update(['status' => 'rejected']), 'insurance_claims_decided_check');
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($submitted->id)->update(['status' => 'approved', 'decided_at' => CarbonImmutable::now()]),
            'insurance_claims_approved_amount_check');
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($submitted->id)->update(['status' => 'partly_approved', 'decided_at' => CarbonImmutable::now()]),
            'insurance_claims_approved_amount_check');
    });

    it('is created draft and moves only along its status machine (R2)', function (string $status): void {
        schemaRefuses(fn () => InsuranceClaim::factory()->create(['status' => $status, 'approved_taka' => 1000,
            'submitted_at' => CarbonImmutable::now(), 'decided_at' => CarbonImmutable::now()]), 'is created draft');
    })->with(['submitted', 'approved', 'partly_approved', 'rejected', 'paid']);

    it('reaches every later status the legal way', function (string $status): void {
        schemaAccepts(fn () => InsuranceClaim::factory()->walkedTo($status)->create());
    })->with(['submitted', 'approved', 'partly_approved', 'rejected', 'paid']);

    it('refuses every other status move (R2)', function (string $from, string $to): void {
        $claim = InsuranceClaim::factory()->walkedTo($from)->create();

        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($claim->id)->update(['status' => $to, 'approved_taka' => 1000,
            'submitted_at' => CarbonImmutable::now(), 'decided_at' => CarbonImmutable::now()]), "may not move from {$from} to {$to}");
    })->with([
        ['draft', 'approved'], ['draft', 'paid'], ['submitted', 'paid'], ['submitted', 'draft'],
        ['approved', 'rejected'], ['partly_approved', 'approved'], ['rejected', 'paid'], ['paid', 'approved'],
    ]);

    it('freezes the person and insurer always, the claim once submitted, the decision once decided', function (): void {
        $draft = InsuranceClaim::factory()->create();
        $submitted = InsuranceClaim::factory()->walkedTo('submitted')->create();
        $approved = InsuranceClaim::factory()->walkedTo('approved')->create();

        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($draft->id)->update(['person_id' => Person::factory()->create()->id]), 'person and insurer never change');
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($draft->id)->update(['insurer_partner_id' => Partner::factory()->kind('insurer')->create()->id]),
            'person and insurer never change');
        schemaAccepts(fn () => InsuranceClaim::query()->whereKey($draft->id)->update(['claimed_taka' => 2500]));
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($submitted->id)->update(['claimed_taka' => 2500]), 'the claimed amount, booking and order are frozen');
        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($approved->id)->update(['approved_taka' => 10]), 'the approved amount and decision time are frozen');
        schemaAccepts(fn () => InsuranceClaim::query()->whereKey($approved->id)->update(['decision_note' => 'Paid next week']));
    });

    it('takes only an insurer as the insurer (R13) and a booking or order of the claim\'s person (composite FKs)', function (): void {
        $person = Person::factory()->create();

        schemaRefuses(fn () => InsuranceClaim::factory()->create(['insurer_partner_id' => Partner::factory()->create()->id]), 'is not an insurer');
        schemaRefuses(fn () => InsuranceClaim::factory()->create(['person_id' => $person->id, 'booking_id' => Booking::factory()->create()->id]),
            'insurance_claims_booking_person_foreign');
        schemaRefuses(fn () => InsuranceClaim::factory()->create(['person_id' => $person->id, 'service_order_id' => ServiceOrder::factory()->create()->id]),
            'insurance_claims_service_order_person_foreign');
        $claim = InsuranceClaim::factory()->create(['person_id' => $person->id,
            'booking_id' => Booking::factory()->create(['person_id' => $person->id])->id,
            'service_order_id' => ServiceOrder::factory()->create(['person_id' => $person->id])->id]);
        schemaRefuses(fn () => Partner::query()->whereKey($claim->insurer_partner_id)->delete(), 'insurance_claims_insurer_partner_id_foreign');
    });

    it('is never deleted or truncated (R2)', function (): void {
        $claim = InsuranceClaim::factory()->create();

        schemaRefuses(fn () => InsuranceClaim::query()->whereKey($claim->id)->delete(), 'insurance_claims: DELETE refused');
        schemaRefuses(fn () => DB::statement('TRUNCATE insurance_claims'), 'insurance_claims: TRUNCATE refused');
    });
});

/*
 * The caps under real concurrency (plan-WP-05 risks: "each has a race test at both levels"). Same schedule as the
 * WP-04 races in ConcurrencyTest (copied here with a `services` prefix, because Pest helper functions are global):
 * the SECOND writer opens its transaction and takes its snapshot first; the FIRST writer then writes and holds its
 * locks; the second sends its write while the first is still open (it must wait on a lock); the first commits; the
 * second finishes. At READ COMMITTED the waiting statement then goes on with the first writer's rows in view; at
 * REPEATABLE READ a serialization error counts as the loser. Fixtures are committed through race_a with the
 * factories; every row made is removed at the end by its UUIDv7 key, with the triggers off for that cleanup only.
 */

function servicesRaceConnection(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function servicesRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function servicesRaceAsyncOpen(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string|null} $config */
    $config = config('database.connections.services_race');
    $value = fn (mixed $part): string => "'".addcslashes((string) $part, "'\\")."'";
    $connection = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s connect_timeout=5',
        $value($config['host']), $value($config['port']), $value($config['database']), $value($config['username']),
        $value($config['password'] ?? '')), PGSQL_CONNECT_FORCE_NEW);
    if ($connection === false) {
        throw new RuntimeException('servicesRaceAsyncOpen: no connection');
    }

    return $connection;
}

function servicesRaceAsyncCollect(Connection $connection): ?string
{
    $error = null;
    while (($result = pg_get_result($connection)) !== false) {
        if ($error === null && pg_result_status($result) === PGSQL_FATAL_ERROR) {
            $error = pg_result_error($result);
        }
    }

    return $error;
}

function servicesRaceAsyncRun(Connection $connection, string $sql): ?string
{
    pg_send_query($connection, $sql);

    return servicesRaceAsyncCollect($connection);
}

/** @return array{first: ?string, second: ?string, waited: bool} */
function servicesRaceTwoWriters(PDO $first, string $firstSql, string $secondSql, string $isolation): array
{
    $second = servicesRaceAsyncOpen();
    $first->exec("SET lock_timeout = '5s'");
    try {
        servicesRaceAsyncRun($second, "SET lock_timeout = '5s'");
        servicesRaceAsyncRun($second, "BEGIN ISOLATION LEVEL {$isolation}");
        servicesRaceAsyncRun($second, 'SELECT 1'); // the second writer's snapshot is taken here, before the first writes

        $firstError = null;
        $first->beginTransaction();
        try {
            $first->exec("SET TRANSACTION ISOLATION LEVEL {$isolation}");
            $first->exec($firstSql);
        } catch (PDOException $e) {
            $firstError = $e->getMessage();
            $first->rollBack();
        }

        pg_send_query($second, $secondSql);
        usleep(150_000);
        $waited = pg_connection_busy($second);

        if ($firstError === null) {
            try {
                $first->commit();
            } catch (PDOException $e) {
                $firstError = $e->getMessage();
            }
        }

        $secondError = servicesRaceAsyncCollect($second);
        if ($secondError === null) {
            $secondError = servicesRaceAsyncRun($second, 'COMMIT');
        } else {
            servicesRaceAsyncRun($second, 'ROLLBACK');
        }

        return ['first' => $firstError, 'second' => $secondError, 'waited' => $waited];
    } finally {
        if ($first->inTransaction()) {
            $first->rollBack();
        }
        $first->exec("SET lock_timeout = '0'");
        pg_close($second);
    }
}

/**
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function servicesRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('services_race');
    try {
        return DB::connection('services_race')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function servicesRaceCleanupSince(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    // A doctor has a random id, so the marker finds them by their login.
    $pdo->prepare('DELETE FROM doctors WHERE user_id >= ?::uuid')->execute([$marker]);
    foreach ($tables as $table) {
        $statement = $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid");
        $statement->execute([$marker]);
    }
    $pdo->exec('SET session_replication_role = DEFAULT');
}

function servicesUsageSql(PDO $pdo, string $sourceType, string $sourceId, string $personId): string
{
    return sprintf("INSERT INTO entitlement_usages (source_type, source_id, person_id, benefit_key, used_at)
        VALUES (%s, %s, %s, 'gp_consult_count', now())", $pdo->quote($sourceType), $pdo->quote($sourceId), $pdo->quote($personId));
}

describe('caps under real concurrency', function (): void {
    beforeEach(function (): void {
        $this->race = servicesRaceConnection('services_race');
        // Two milliseconds back: a PHP-made UUIDv7 of this same millisecond may sort below a database-made one.
        $this->marker = (string) servicesRaceValue($this->race, "SELECT uuidv7(interval '-2 milliseconds')::text");
    });

    afterEach(function (): void {
        if ($this->race->inTransaction()) {
            $this->race->rollBack();
        }
        servicesRaceCleanupSince($this->race, $this->marker);
        DB::purge('services_race');
    });

    it('never leaves a partner serving a deleted area (both orders, verifier round 2 LOW C)', function (string $isolation, string $order): void {
        $area = servicesRaceCommitted(fn (): string => (string) Area::factory()->create()->id);
        $insert = "INSERT INTO partners (kind, name, status, areas_served) VALUES ('lab', 'Race lab', 'active', ARRAY['{$area}']::uuid[]);";
        $delete = "DELETE FROM areas WHERE id = '{$area}';";

        $outcome = $order === 'partner first'
            ? servicesRaceTwoWriters($this->race, $insert, $delete, $isolation)
            : servicesRaceTwoWriters($this->race, $delete, $insert, $isolation);

        $errors = array_values(array_filter([$outcome['first'], $outcome['second']]));
        expect($errors)->toHaveCount(1)
            ->and(collect(['is served by a partner', 'must be an existing upazila', 'could not serialize'])
                ->contains(fn (string $text): bool => str_contains($errors[0], $text)))->toBeTrue("unexpected loser error: {$errors[0]}")
            ->and($outcome['waited'])->toBeTrue()
            ->and((int) servicesRaceValue($this->race, 'SELECT count(*) FROM partners p, unnest(p.areas_served) AS s(area_id)
                WHERE NOT EXISTS (SELECT 1 FROM areas a WHERE a.id = s.area_id)'))->toBe(0);
    })->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['partner first', 'delete first']);

    it('keeps the live usages of a package benefit within the bought count when two usages race', function (string $isolation): void {
        $purchase = servicesRaceCommitted(fn () => servicesPurchase(['gp_consult_count' => 1]));
        $sql = servicesUsageSql($this->race, 'package', $purchase->id, $purchase->person_id);

        $race = servicesRaceTwoWriters($this->race, $sql, $sql, $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and($race['waited'])->toBeTrue()
            ->and((int) servicesRaceValue($this->race, 'SELECT count(*) FROM entitlement_usages WHERE source_id = ? AND reversed_at IS NULL', [$purchase->id]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('keeps the live usages of a plan benefit within the count when two members use it at once', function (string $isolation): void {
        [$sub, $one, $two] = servicesRaceCommitted(function (): array {
            $sub = PlanSubscription::factory()->create(['plan_id' => Plan::factory()->create(['benefits' => ['gp_consult_count' => 1]])->id]);

            return [$sub->id, PlanMember::factory()->create(['subscription_id' => $sub->id])->person_id,
                PlanMember::factory()->create(['subscription_id' => $sub->id])->person_id];
        });

        $race = servicesRaceTwoWriters($this->race, servicesUsageSql($this->race, 'plan', $sub, $one),
            servicesUsageSql($this->race, 'plan', $sub, $two), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and($race['waited'])->toBeTrue()
            ->and((int) servicesRaceValue($this->race, 'SELECT count(*) FROM entitlement_usages WHERE source_id = ? AND reversed_at IS NULL', [$sub]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('keeps the active members within max_members when two members are added at once', function (string $isolation): void {
        [$sub, $one, $two] = servicesRaceCommitted(fn (): array => [
            PlanSubscription::factory()->create(['plan_id' => Plan::factory()->create(['max_members' => 1])->id])->id,
            Person::factory()->create()->id, Person::factory()->create()->id,
        ]);
        $add = fn (string $person): string => sprintf('INSERT INTO plan_members (subscription_id, person_id, added_at) VALUES (%s, %s, now())',
            $this->race->quote($sub), $this->race->quote($person));

        $race = servicesRaceTwoWriters($this->race, $add($one), $add($two), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and($race['waited'])->toBeTrue()
            ->and((int) servicesRaceValue($this->race, 'SELECT count(*) FROM plan_members WHERE subscription_id = ? AND removed_at IS NULL', [$sub]))->toBe(1);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);

    it('refuses a plan usage by a member whose removal committed while the usage waited', function (string $isolation): void {
        [$sub, $member, $person] = servicesRaceCommitted(function (): array {
            $sub = PlanSubscription::factory()->create();
            $member = PlanMember::factory()->create(['subscription_id' => $sub->id]);

            return [$sub->id, $member->id, $member->person_id];
        });
        $remove = sprintf('UPDATE plan_members SET removed_at = now() WHERE id = %s', $this->race->quote($member));

        $race = servicesRaceTwoWriters($this->race, $remove, servicesUsageSql($this->race, 'plan', $sub, $person), $isolation);

        expect($race['first'])->toBeNull()
            ->and($race['second'])->not->toBeNull()
            ->and($race['waited'])->toBeTrue()
            ->and((int) servicesRaceValue($this->race, 'SELECT count(*) FROM entitlement_usages WHERE source_id = ?', [$sub]))->toBe(0);
    })->with(['READ COMMITTED', 'REPEATABLE READ']);
});
