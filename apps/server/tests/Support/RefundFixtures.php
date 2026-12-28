<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Notify\Models\Notification;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Actions\Refunds\SendRefund;
use App\Modules\Payments\Gateway\PracticeGateway;
use App\Modules\Payments\Gateway\PracticeRefund;
use App\Modules\Payments\Jobs\DueRefundsJob;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Refunds on their way to the practice bank, for the tests of WP-13a. Every step is a request, or a job, of its own. */
final class RefundFixtures
{
    /** What the whole site gives to every page of the office. */
    private const array SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson', 'menuCounts', 'unreadNotices'];

    public static function send(string $refundId): Refund
    {
        app()->forgetScopedInstances();
        app(SendRefund::class)->handle($refundId);
        PayFixtures::commitChecks();

        return Refund::query()->findOrFail($refundId);
    }

    public static function ask(string $refundId): Refund
    {
        app()->forgetScopedInstances();
        app(AskBankAboutRefund::class)->handle($refundId);
        PayFixtures::commitChecks();

        return Refund::query()->findOrFail($refundId);
    }

    /** What the scheduler does every five minutes. The queue of a test runs at once. */
    public static function due(): void
    {
        app()->forgetScopedInstances();
        app()->call([new DueRefundsJob, 'handle']);
        PayFixtures::commitChecks();
    }

    /** What the bank does with the refunds of this payment, or of the only one that has money. */
    public static function play(PracticeRefund $how, ?Payment $payment = null): void
    {
        app(PracticeGateway::class)->playRefunds(self::number($payment), $how);
    }

    /** How many refunds the bank has taken of this payment, or of the only one. */
    public static function taken(?Payment $payment = null): int
    {
        return app(PracticeGateway::class)->refundsTaken(self::number($payment));
    }

    /** @return list<string> the notices about money that somebody got, oldest first */
    public static function told(User $who): array
    {
        return array_values(Notification::query()->where('user_id', $who->id)->where('template_key', 'like', 'money.%')->orderBy('id')->pluck('template_key')->all());
    }

    /** @return list<array{0: string, 1: string}> the differences: kind, status */
    public static function differences(): array
    {
        return array_values(MoneyDifference::query()->orderBy('id')->get()->map(static fn (MoneyDifference $one): array => [$one->kind, $one->status])->all());
    }

    /**
     * A page of finance, checked against its type.
     *
     * @return array<string, mixed> what this page was given, and nothing the whole site shares
     */
    public static function page(string $url, string $component): array
    {
        $page = json_decode((string) json_encode(OfficeFixtures::visit($url)->assertOk()->viewData('page')), true);
        $props = array_diff_key($page['props'], array_flip(self::SHARED));
        expect($page['component'])->toBe($component)->and(PaymentPagesContract::mismatches($component, $props))->toBe([]);

        return $props;
    }

    /** Signed in at the office, with a PIN that was just typed or not. */
    public static function signIn(User $staff, bool $stepUp = true): void
    {
        OfficeFixtures::signIn($staff);
        DeviceSession::query()->where('user_id', $staff->id)->update(['step_up_at' => $stepUp ? app(Clock::class)->now() : null]);
    }

    /** @param array<string, mixed> $data */
    public static function write(string $url, array $data = [], string $from = '/admin/money/refunds'): TestResponse
    {
        $answer = OfficeFixtures::post($url, $data, $from);
        PayFixtures::commitChecks();

        return $answer;
    }

    /** Every word of the audit log and of the notices, for "it stands nowhere there". */
    public static function written(): string
    {
        return implode(' ', array_map(static fn (string $table): string => (string) DB::table($table)->selectRaw("string_agg({$table}::text, ' ') AS words")->value('words'), ['audit_logs', 'notifications']));
    }

    private static function number(?Payment $payment): string
    {
        return (string) ($payment ?? Payment::query()->whereNotNull('gateway_bank_tran_id')->sole())->gateway_bank_tran_id;
    }
}
