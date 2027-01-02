<?php

declare(strict_types=1);

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataMap;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\DataRights\UserDataSection;
use App\Core\Time\DateFormat;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\StopReasons;
use App\Modules\Payments\Support\SumLists;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\RightsFixtures;
use Tests\Support\ServiceFixtures as Svc;

uses(RefreshDatabase::class);

/*
 * An order at a partner in the copy of somebody's data and at a deletion (plan-WP-22, "Data rights"). The money stays in the books for the
 * years of finance; where they live, who came to them and what they were tested for goes with the account.
 */

const GONE22_ADDRESS = 'House 7, Hospital Road, Barguna';

const GONE22_TEST = 'HIV antibody';

beforeEach(function (): void {
    $this->clock = Svc::boot();
    DeletionFixtures::everythingIsBuilt();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    DB::table('persons')->update(['preferred_language' => 'en']);
    $this->lab = Svc::lab(['name' => 'Barguna Test Lab']);
    $this->order = gone22_order();
});

afterEach(function (): void {
    Pay::commitChecks();
    RightsFixtures::cleanFiles();
});

/** Paid, at home, with a visitor on the way: everything an order can know about somebody. */
function gone22_order(): ServiceOrder
{
    $test = test();
    $order = Svc::unpaid($test->user, $test->person->id, 1000, $test->lab, ['kind' => 'lab_home_collection', 'address_enc' => GONE22_ADDRESS]);
    // The name of the test is written before the price is fixed; the fixture has a neutral one.
    DB::statement('ALTER TABLE service_order_items DISABLE TRIGGER service_order_items_frozen');
    ServiceOrderItem::query()->where('order_id', $order->id)->update(['name_snapshot' => GONE22_TEST]);
    DB::statement('ALTER TABLE service_order_items ENABLE TRIGGER service_order_items_frozen');
    Svc::paid($test->user, $order->id, 1000);

    return $order->refresh();
}

function gone22_complete(ServiceOrder $order): ServiceOrder
{
    $order->refresh()->forceFill(['status' => 'accepted', 'visitor_name_enc' => 'Selim Visitor', 'visitor_phone_enc' => '+8801711000222'])->save();
    $order->forceFill(['status' => 'in_progress', 'step' => 'sample_taken'])->save();
    $order->forceFill(['status' => 'completed', 'contact_hidden_at' => Svc::now()])->save();

    return $order->refresh();
}

/** @return list<string> */
function gone22_blockers(Person $person): array
{
    app()->forgetScopedInstances();

    return app(PersonDataRegistry::class)->blockersFor($person->id);
}

/** What the books and the rows of the order say about money. @return array<string, mixed> */
function gone22_money(ServiceOrder $order): array
{
    return [
        'books' => Pay::balances(),
        'order' => (array) DB::table('service_orders')->where('id', $order->id)->first(['number', 'status', 'checkout_id', 'total_taka', 'commission_bp', 'partner_share_taka', 'partner_back_taka', 'refund_bp']),
        'lines' => DB::table('service_order_items')->where('order_id', $order->id)->get(['quantity', 'unit_price_taka', 'line_total_taka'])->map(static fn (object $line): array => (array) $line)->all(),
        'wrong' => app(SumLists::class)->partners(),
    ];
}

/** @return list<string> the lines of the copy: label and parts, words as "[word]" */
function gone22_copy(Person $person): array
{
    $bundle = new ExportBundle;
    app(PersonDataRegistry::class)->section('services.orders')?->export($person->id, $bundle);

    return array_map(static fn (array $line): string => $line['label'].': '.implode(' ', array_map(static fn (string|array $part): string => is_array($part) ? "[{$part['word']}]" : $part, $line['parts'])),
        $bundle->sections()['services.orders']['lines'] ?? []);
}

describe('before the deletion', function (): void {
    it('waits while a partner still works on an order of theirs, and for nobody else', function (): void {
        [, $other] = BookingFixtures::signedUp();
        $registry = app(PersonDataRegistry::class);
        app()->setLocale('en');

        expect(gone22_blockers($this->person))->toBe(['live_order'])->and($registry->liveItemsFor($this->person->id))->toBe(['live_order'])
            ->and(gone22_blockers($other))->toBe([])->and($registry->liveItemsFor($other->id))->toBe([])
            // The office reads the day it was made, and not what it is about.
            ->and(StopReasons::sentence('live_order', $this->person->id))->toBe('An order of '.DateFormat::date($this->order->created_at).' is still open. It must end or be cancelled first.')
            ->and(StopReasons::sentence('live_order', $other->id))->toBe('An order is still open. It must end or be cancelled first.');

        gone22_complete($this->order);

        expect(gone22_blockers($this->person))->toBe([])->and($registry->liveItemsFor($this->person->id))->toBe([]);
    });

    it('is refused by no table of this package in the map as it really is', function (): void {
        gone22_complete($this->order);
        $map = new PersonDataMap(database_path('data/person-data-map.php'));

        expect($map->unhandledFor($this->person->id, $this->user->id))->not->toContain('service_orders')->not->toContain('partner_users');
    });
});

describe('at the deletion', function (): void {
    it('empties where they live, who came and what was tested, and leaves every taka where it was', function (): void {
        gone22_complete($this->order);
        [$other, $otherPerson] = BookingFixtures::signedUp();
        $others = Svc::unpaid($other, $otherPerson->id, 700, $this->lab, ['kind' => 'lab_home_collection', 'address_enc' => 'House 9']);
        $before = gone22_money($this->order);
        // The part of the lab is not paid out yet.
        expect($before['books'][2300])->toBe(900);

        $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

        $row = DB::table('service_orders')->where('id', $this->order->id)->first(['person_id', 'address_enc', 'upazila_id', 'visitor_name_enc', 'visitor_phone_enc']);
        $line = DB::table('service_order_items')->where('order_id', $this->order->id)->sole(['name_snapshot', 'partner_service_id']);
        expect($request->status)->toBe('done')
            ->and((array) $row)->toBe(['person_id' => $this->person->id, 'address_enc' => null, 'upazila_id' => null, 'visitor_name_enc' => null, 'visitor_phone_enc' => null])
            // Without the way to the price list too: it names the test.
            ->and((array) $line)->toBe(['name_snapshot' => '(erased text)', 'partner_service_id' => null])
            ->and(gone22_money($this->order))->toEqual($before)
            ->and(ErasureFixtures::outcome($request)['service_orders'][0])->toBe('1 anonymised (address_enc,upazila_id,visitor_name_enc,visitor_phone_enc)')
            ->and(ErasureFixtures::outcome($request)['service_orders'][1])->toContain('retention.finance.years')
            ->and(ErasureFixtures::outcome($request)['service_order_items'][0])->toBe('1 anonymised (name_snapshot,partner_service_id,medicine_id,prescription_item_id)')
            ->and(ErasureFixtures::log($this->person)['service_orders anonymised'])->toBe(1)
            ->and($others->refresh()->address_enc)->toBe('House 9')
            ->and($others->items()->sole()->name_snapshot)->toBe('Sample blood test')
            ->and(implode("\n", gone22_copy($this->person)))->not->toContain(GONE22_TEST)->not->toContain('House 7');
    });

    it('does not begin while money of an order is still on its way back', function (): void {
        ServiceOrder::query()->whereKey($this->order->id)->update(['status' => 'cancelled', 'refund_bp' => 10000, 'refund_reason' => 'order_cancelled', 'refund_decided_at' => Svc::now()]);
        $before = gone22_money($this->order);

        expect(gone22_blockers($this->person))->toBe(['money_under_way']);
        $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

        expect($request->status)->toBe('switched_off')
            ->and($this->order->refresh()->address_enc)->toBe(GONE22_ADDRESS)
            ->and($this->order->items()->sole()->name_snapshot)->toBe(GONE22_TEST)
            ->and(gone22_money($this->order))->toEqual($before);
    });

    it('touches nothing while a legal hold stands', function (): void {
        gone22_complete($this->order);
        LegalHold::factory()->create(['person_id' => $this->person->id]);

        $request = ErasureFixtures::run(ErasureFixtures::due($this->clock, $this->person));

        expect($request->status)->toBe('switched_off')
            ->and($this->order->refresh()->only(['address_enc', 'visitor_name_enc']))->toBe(['address_enc' => GONE22_ADDRESS, 'visitor_name_enc' => 'Selim Visitor'])
            ->and($this->order->items()->sole()->name_snapshot)->toBe(GONE22_TEST);
    });
});

describe('the database', function (): void {
    $erased = ['name_snapshot' => '(erased text)', 'partner_service_id' => null];

    it('lets a line of an ended order lose its words and nothing else', function () use ($erased): void {
        gone22_complete($this->order);
        $write = fn (array $values): int => DB::transaction(fn (): int => DB::table('service_order_items')->where('order_id', $this->order->id)->update($values));

        expect(fn () => $write([...$erased, 'unit_price_taka' => 1, 'line_total_taka' => 1]))->toThrow(QueryException::class, 'its price is fixed')
            ->and(fn () => $write(['name_snapshot' => 'Another test']))->toThrow(QueryException::class, 'its price is fixed')
            ->and(fn () => $write(['name_snapshot' => '(erased text)']))->toThrow(QueryException::class, 'its price is fixed')
            ->and($write($erased))->toBe(1);
    });

    it('keeps the words of an order that a partner still works on', function () use ($erased): void {
        expect(fn () => DB::transaction(fn () => DB::table('service_order_items')->where('order_id', $this->order->id)->update($erased)))->toThrow(QueryException::class, 'its price is fixed');
    });
});

describe('the copy of the data', function (): void {
    it('says what they ordered, where, for how much and how it ended, and nothing of others or of the visitor', function (): void {
        gone22_complete($this->order);
        [$other, $otherPerson] = BookingFixtures::signedUp();
        Svc::unpaid($other, $otherPerson->id, 700, $this->lab);

        expect(gone22_copy($this->person))->toBe([
            "service_order: {$this->order->number} 2027-01-15 [service_kind.lab_home_collection] Barguna Test Lab [service_status.completed] ৳1000",
            'service_line: '.GONE22_TEST.' x 1 ৳1000',
            'service_address: '.GONE22_ADDRESS,
        ]);
    });

    it('has a word for everything it names, in both languages', function (string $locale): void {
        $words = json_decode((string) file_get_contents(lang_path("json/accounts_export/{$locale}.json")), true);
        $keys = ['section.services_orders', 'label.service_order', 'label.service_line', 'label.service_address', 'label.service_visit',
            ...array_map(static fn (string $kind): string => "value.service_kind.{$kind}", ['lab_home_collection', 'lab_walk_in', 'medicine', 'nursing', 'physio', 'clinic_visit']),
            ...array_map(static fn (string $status): string => "value.service_status.{$status}", ['requested', 'accepted', 'scheduled', 'in_progress', 'completed', 'cancelled', 'rejected'])];

        foreach ($keys as $key) {
            expect($words)->toHaveKey("accounts_export.{$key}");
        }
    })->with(['bn', 'en']);
});

it('gives a login of a partner its places, refuses to erase one that still works there, and takes the places with the login', function (): void {
    $desk = Svc::partnerLogin($this->lab);
    $section = collect(app(PersonDataRegistry::class)->userSections())->sole(static fn (UserDataSection $one): bool => $one->key() === 'partners.users');
    $run = new ErasureRun('retention', 'retention.operations.years', '6', (string) Str::uuid7());

    expect($section->tables())->toBe(['partner_users'])
        ->and($section->exportForUser($desk->id)['partners'][0])->toMatchArray(['partner' => 'Barguna Test Lab', 'revoked_at' => null])
        ->and($section->exportForUser($this->user->id))->toBe([])
        ->and(fn () => $section->eraseForUser($desk->id, $run))->toThrow(RuntimeException::class);

    PartnerUser::query()->where('user_id', $desk->id)->sole()->update(['revoked_at' => Svc::now()]);
    $section->eraseForUser($desk->id, $run);

    expect(PartnerUser::query()->where('user_id', $desk->id)->count())->toBe(0);
});
