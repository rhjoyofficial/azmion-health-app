<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Casts\Bytea;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Jobs\IssueMissingPapersJob;
use App\Modules\Payments\Jobs\SettleBookingDebtsJob;
use App\Modules\Payments\Jobs\SettleSaleDebtsJob;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\StartedPayment;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use App\Modules\Services\Support\OrderPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Orders at partner labs and pharmacies for the tests of WP-22. The clock and the practice bank are those of PayFixtures. */
final class ServiceFixtures
{
    public static function boot(): TestClock
    {
        $clock = PayFixtures::boot();
        // Each test says itself when a debt is settled. This fake takes the place of the one of PayFixtures, so it names its jobs too.
        Queue::fake([SettleSaleDebtsJob::class, SettleBookingDebtsJob::class, IssueMissingPapersJob::class]);

        return $clock;
    }

    /** @param array<string, mixed> $values */
    public static function lab(array $values = []): Partner
    {
        $lab = Partner::factory()->create(array_diff_key($values, ['commission_bp' => true]));

        return array_key_exists('commission_bp', $values) ? self::share($lab, $values['commission_bp']) : $lab;
    }

    /** Another share for this partner, as the database wants it: asked by one person of ours and agreed by a second one. */
    public static function share(Partner $partner, ?int $shareBp): Partner
    {
        DB::transaction(function () use ($partner, $shareBp): void {
            $asked = MoneyApproval::query()->create(['kind' => 'partner_share', 'subject_id' => $partner->id, 'amount_taka' => 0, 'reason' => 'Agreed with the partner.',
                'payload' => ['bp' => $shareBp, 'from' => $partner->commission_bp], 'payload_hash' => Bytea::literal(hash('sha256', 'share', true)),
                'requested_by' => User::factory()->kind('staff')->create()->id, 'status' => 'pending', 'expires_at' => self::now()->addDay()]);
            $asked->forceFill(['status' => 'approved', 'decided_by' => User::factory()->kind('staff')->create()->id, 'decided_at' => self::now()])->save();
            $partner->forceFill(['commission_bp' => $shareBp])->save();
        });

        return $partner->refresh();
    }

    /** A setting as the system changes it, between two requests. */
    public static function setting(string $key, mixed $value): void
    {
        app()->instance('request', Request::create('/'));
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'for a test');
    }

    /**
     * An order with one line and a fixed price that waits for its payment for half an hour.
     *
     * @param  array<string, mixed>  $values
     */
    public static function unpaid(User $user, string $personId, int $taka = 1000, ?Partner $lab = null, array $values = []): ServiceOrder
    {
        $lab ??= self::lab();
        $order = ServiceOrder::factory()->create(['person_id' => $personId, 'ordered_by' => $user->id, 'partner_id' => $lab->id, 'total_taka' => $taka, ...$values]);
        $test = PartnerService::factory()->create(['partner_id' => $lab->id, 'price_taka' => $taka]);
        ServiceOrderItem::factory()->create(['order_id' => $order->id, 'partner_service_id' => $test->id, 'unit_price_taka' => $taka]);
        $order->update(['priced_at' => self::now(), 'pay_by' => self::now()->addMinutes(30)]);

        return $order->refresh();
    }

    /** A tap on "pay". */
    public static function start(User $user, string $orderId, int $shown, bool $useWallet = false): StartedPayment
    {
        app()->forgetScopedInstances();
        $started = app(StartPayment::class)->handle($user, OrderPurpose::TYPE, $orderId, $useWallet, $shown);
        PayFixtures::commitChecks();

        return $started;
    }

    /** Started, paid at the bank and settled. */
    public static function paid(User $user, string $orderId, int $shown, bool $useWallet = false): Payment
    {
        $started = self::start($user, $orderId, $shown, $useWallet);
        PayFixtures::press((string) $started->paymentId);
        $payment = PayFixtures::check((string) $started->paymentId);
        PayFixtures::commitChecks();

        return $payment;
    }

    /** A login that works for this partner: the kind, the role with its scope and the row that PartnerSide reads. */
    public static function partnerLogin(Partner $partner): User
    {
        $user = OfficeFixtures::office(['PU'], 'Lab Desk');
        // The factory writes the scoped role; the one without a scope would open nothing and say nothing.
        DB::table('user_roles')->where('user_id', $user->id)->delete();
        PartnerUser::factory()->create(['partner_id' => $partner->id, 'user_id' => $user->id]);

        return $user->refresh();
    }

    /**
     * An order that is paid and stands on the page of the lab.
     *
     * @param  array<string, mixed>  $values
     */
    public static function sent(User $user, string $personId, Partner $lab, int $taka = 1000, array $values = []): ServiceOrder
    {
        $order = self::unpaid($user, $personId, $taka, $lab, $values);
        self::paid($user, $order->id, $taka);

        return $order->refresh();
    }

    public static function now(): CarbonImmutable
    {
        return app(Clock::class)->now();
    }
}
