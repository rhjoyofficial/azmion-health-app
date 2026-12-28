<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * When the bank is asked about a payment by itself (plan-WP-13 decision 12), `payments.next_check_at`. All times count from the start of
 * the payment: the minutes of the setting, then every full hour, then once a night, then no more. While the bank gives no answer it is
 * asked on, a month at most. The night is three hours long and each payment has its own minute in it, or all open ones would fall due at once.
 *
 * Before each question the next one is set already, a few minutes away, so a job that is lost or a worker that dies costs minutes and never
 * the payment. A payment that has its money is never touched: whoever settled it ended its plan.
 */
final class CheckPlan
{
    /** The time a job may wait in the queue. */
    private const int HANDED_OUT_MINUTES = 15;

    private const int ASKING_MINUTES = 5;

    private const int CHECKS_MAX = 32_767;

    /** Dhaka, when the bank and we have the least to do. */
    private const int NIGHT_HOUR = 3;

    private const int NIGHT_MINUTES = 180;

    private const int LATE_MINUTES = 15;

    private const int SILENCE_DAYS_MAX = 30;

    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /**
     * Takes what is due: first the payments in their first hours, somebody waits for those; then the others. Each part the longest due
     * first. Two runs at the same time take different ones.
     *
     * @return list<string>
     */
    public function takeDue(int $most): array
    {
        $early = self::text($this->clock->now()->subHours($this->plan()['hourly_hours']));

        return DB::transaction(function () use ($most, $early): array {
            $ids = $this->lockDue('>=', $early, $most);
            if (count($ids) < $most) {
                $ids = [...$ids, ...$this->lockDue('<', $early, $most - count($ids))];
            }
            $this->set($ids, $this->clock->now()->addMinutes(self::HANDED_OUT_MINUTES));

            return $ids;
        });
    }

    public function isAnyDue(): bool
    {
        return $this->due($this->clock->now())->exists();
    }

    /** Questions wait longer than they should: no workers, a slow bank, or more payments than we get through. The office hears of it once an hour. */
    public function tellIfLate(): void
    {
        $late = $this->due($this->clock->now()->subMinutes(self::LATE_MINUTES), '<')->count();
        if ($late > 0 && Cache::add('payments:questions-are-late', true, 3600)) {
            Log::error('payments.questions_are_late', ['count' => $late]);
        }
    }

    /** Right before the question. */
    public function begin(string $paymentId): void
    {
        $this->set([$paymentId], $this->clock->now()->addMinutes(self::ASKING_MINUTES), ['checks' => DB::raw('LEAST(checks + 1, '.self::CHECKS_MAX.')')]);
    }

    /** After it. */
    public function next(string $paymentId, bool $hasAnswered): void
    {
        $payment = Payment::query()->findOrFail($paymentId, ['id', 'created_at']);
        $next = $this->after($payment, $hasAnswered);
        $changed = $this->set([$paymentId], $next);
        if ($next === null && ! $hasAnswered && $changed > 0) {
            Log::error('payments.given_up_asking', ['payment_id' => $paymentId]);
        }
    }

    private function after(Payment $payment, bool $hasAnswered): ?CarbonImmutable
    {
        $start = $payment->created_at;
        $now = $this->clock->now();
        $plan = $this->plan();
        $times = array_map(static fn (int $minutes): CarbonImmutable => $start->addMinutes($minutes), $plan['minutes']);
        $hour = max(1, (int) floor($start->diffInHours($now)) + 1);
        if ($hour <= $plan['hourly_hours']) {
            $times[] = $start->addHours($hour);
        }
        $coming = array_filter($times, static fn (CarbonImmutable $time): bool => $time->greaterThan($now));
        if ($coming !== []) {
            return min($coming);
        }

        $hoursEnd = $start->addHours($plan['hourly_hours']);
        $first = self::nightAfter($hoursEnd, $payment->id);
        $next = self::nightAfter($now->max($hoursEnd), $payment->id);
        $isInPlan = $next->lessThan($first->addDays($plan['nightly_days']));

        return $isInPlan || (! $hasAnswered && $next->lessThan($start->addDays(self::SILENCE_DAYS_MAX))) ? $next : null;
    }

    /** The minute comes from the end of the id, which is random, so a payment keeps its own. */
    private static function nightAfter(CarbonImmutable $time, string $paymentId): CarbonImmutable
    {
        $night = $time->setTimezone('Asia/Dhaka')->setTime(self::NIGHT_HOUR, 0)->addMinutes((int) hexdec(substr($paymentId, -4)) % self::NIGHT_MINUTES);

        return ($night->greaterThan($time) ? $night : $night->addDay())->utc();
    }

    /** @return array{minutes: list<int>, hourly_hours: int, nightly_days: int} */
    private function plan(): array
    {
        /** @var array{minutes: list<int>, hourly_hours: int, nightly_days: int} $plan */
        $plan = $this->settings->json('payments.check_plan');

        return $plan;
    }

    /** @return Builder<Payment> */
    private function due(CarbonImmutable $when, string $than = '<='): Builder
    {
        return Payment::query()->where('next_check_at', $than, self::text($when))->whereNotIn('status', PaymentStatus::HAS_MONEY);
    }

    /** @return list<string> */
    private function lockDue(string $than, string $startedAt, int $most): array
    {
        return array_values($this->due($this->clock->now())->where('created_at', $than, $startedAt)
            ->orderBy('next_check_at')->limit($most)->lock('for update skip locked')->pluck('id')->all());
    }

    /**
     * @param  array<array-key, string>  $ids
     * @param  array<string, mixed>  $more
     */
    private function set(array $ids, ?CarbonImmutable $next, array $more = []): int
    {
        // Asked again in the write itself: the payment may have been settled a moment ago.
        return $ids === [] ? 0 : Payment::query()->whereKey($ids)->whereNotIn('status', PaymentStatus::HAS_MONEY)->toBase()
            ->update([...$more, 'next_check_at' => $next === null ? null : self::text($next)]);
    }

    /** With the parts of a second: the query builder drops them. */
    private static function text(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.uP');
    }
}
