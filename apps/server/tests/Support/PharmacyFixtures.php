<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Services\Actions\Partner\OfferPrice;
use App\Modules\Services\Actions\SendToPharmacy;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\OfferLine;
use App\Modules\Services\Support\PharmacyOrder;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;

/** Medicine orders for the tests of WP-22b: a prescription that is really signed, a pharmacy, and the way of an order between them. */
final class PharmacyFixtures
{
    public const string ADDRESS = 'House 7, Road 3';

    private const array FIRST = ['paracetamol', 'amoxicillin', 'salbutamol'];

    /** For a second paper of the same person: a medicine that runs already is not signed again without a reason (WP-17). */
    private const array SECOND = ['cetirizine', 'omeprazole', 'ambroxol'];

    /** The clock stands at the real time, because the database looks at its own one when a doctor signs. */
    public static function boot(): TestClock
    {
        ServiceFixtures::boot();
        $clock = TestClock::install(RxFixtures::databaseNow());
        RxFixtures::rules([...self::FIRST, ...self::SECOND]);
        IngredientFactory::named(implode(', ', [...self::FIRST, ...self::SECOND]));
        ServiceFixtures::setting('services.enabled_kinds', ['lab_home_collection', 'lab_walk_in', 'medicine']);

        return $clock;
    }

    /** @param array<string, mixed> $values */
    public static function pharmacy(Person $person, array $values = []): Partner
    {
        return Partner::factory()->kind('pharmacy')->create(['name' => 'Green Pharmacy', 'upazila_id' => $person->upazila_id, 'areas_served' => [$person->upazila_id], ...$values]);
    }

    /**
     * A signed paper of this person: ten tablets of each of two medicines, and a syrup that nobody can count. The doctor is signed in.
     *
     * @return array{0: Prescription, 1: User} with the login of the doctor
     */
    public static function paper(Person $person, bool $isSecond = false): array
    {
        [$one, $two, $syrup] = $isSecond ? self::SECOND : self::FIRST;
        [$consult, $doctor] = RxFixtures::writing([], $person);
        $saved = RxFixtures::save($consult, [RxFixtures::lineInput($one), RxFixtures::lineInput($two),
            RxFixtures::lineInput($syrup, ['unit' => 'ml', 'morning' => '5', 'night' => '5'])])->assertOk();
        RxFixtures::post("/console/prescriptions/{$saved->json('prescriptionId')}/sign", ['wordsHash' => RxFixtures::hash($consult, $saved->json('version'))])->assertOk();

        return [Prescription::query()->findOrFail($saved->json('prescriptionId')), $doctor];
    }

    /** @return list<string> the ids of the medicines of this version, in the order of the paper */
    public static function items(string $versionId): array
    {
        return array_values(DB::table('prescription_items')->where('version_id', $versionId)->orderBy('sort')->pluck('id')->all());
    }

    /** @param array<string, mixed> $values */
    public static function wish(Prescription $paper, Partner $pharmacy, array $values = []): PharmacyOrder
    {
        $version = (string) $paper->current_version_id;

        return new PharmacyOrder(...[...['versionId' => $version, 'partnerId' => $pharmacy->id, 'itemIds' => self::items($version), 'upazilaId' => $pharmacy->upazila_id,
            'address' => self::ADDRESS, 'textVersion' => 1, 'shownLocale' => 'en'], ...$values]);
    }

    /** @param array<string, mixed> $values */
    public static function sent(User $user, Prescription $paper, Partner $pharmacy, array $values = []): ServiceOrder
    {
        app()->forgetScopedInstances();
        $order = app(SendToPharmacy::class)->handle($user, $paper->id, self::wish($paper, $pharmacy, $values));
        PayFixtures::commitChecks();

        return $order;
    }

    /**
     * The answer of the pharmacy: 120 and 80 taka for the tablets, 50 for the syrup, or what is given by the place of the line.
     *
     * @param  array<int, OfferLine>  $over
     */
    public static function priced(User $desk, ServiceOrder $order, array $over = []): ServiceOrder
    {
        app()->forgetScopedInstances();
        $order = app(OfferPrice::class)->handle($desk, $order->id, self::answers($order, $over));
        PayFixtures::commitChecks();

        return $order;
    }

    /**
     * @param  array<int, OfferLine>  $over
     * @return array<string, OfferLine>
     */
    public static function answers(ServiceOrder $order, array $over = []): array
    {
        $answers = [];
        foreach (self::lines($order) as $place => $id) {
            $answers[$id] = $over[$place] ?? [new OfferLine(true, 10, 120), new OfferLine(true, 10, 80), new OfferLine(true, null, 50)][$place];
        }

        return $answers;
    }

    /** @return list<string> the ids of the lines of the order, in the order of the paper */
    public static function lines(ServiceOrder $order): array
    {
        return array_values(DB::table('service_order_items as line')->join('prescription_items as item', 'item.id', '=', 'line.prescription_item_id')
            ->where('line.order_id', $order->id)->orderBy('item.sort')->pluck('line.id')->all());
    }

    /** Sent, priced and paid. */
    public static function paid(User $user, User $desk, Prescription $paper, Partner $pharmacy): ServiceOrder
    {
        $order = self::priced($desk, self::sent($user, $paper, $pharmacy));
        ServiceFixtures::paid($user, $order->id, $order->total_taka);

        return $order->refresh();
    }

    /** The doctor cancels the paper; everything that hears of it has run. */
    public static function cancelled(User $doctor, Prescription $paper): void
    {
        app()->forgetScopedInstances();
        RxFixtures::freshLogin($doctor);
        RxFixtures::post("/console/prescriptions/{$paper->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();
        PayFixtures::commitChecks();
        // The next one who acts does it from a device of their own.
        app()->forgetScopedInstances();
    }
}
