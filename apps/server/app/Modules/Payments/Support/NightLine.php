<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\SslCommerzAccount;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** What the office reads about the nightly comparison (plan-WP-13 decision 42), and whether it is red. */
final class NightLine
{
    /** Dhaka. A night that is not done by then does not get done by itself any more. */
    private const string RED_FROM = '18:00';

    private const int DAYS = 7;

    public function __construct(
        private readonly NightRows $rows,
        private readonly SslCommerzAccount $sslcommerz,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * For the first page of finance.
     *
     * @return array{night: array{lastNight: string|null, endedAt: string|null, tookSeconds: int|null, notAsked: int, isLimitReached: bool, isRed: bool, bankShut: string|null}, redDifferenceCount: int}
     */
    public function handle(): array
    {
        $last = NightRun::query()->orderByDesc('night')->value('night');
        $parts = $last === null ? new Collection : NightRun::query()->where('night', $last->toDateString())->get();
        $ends = $parts->pluck('finished_at');
        $end = $parts->isEmpty() || $ends->contains(null) ? null : $ends->max();
        $limited = $parts->whereIn('part', NightPart::LIMITED);

        return [
            'night' => [
                'lastNight' => $last?->toDateString(),
                'endedAt' => $end?->toIso8601ZuluString(),
                'tookSeconds' => $end === null ? null : (int) $parts->min('started_at')->diffInSeconds($end),
                'notAsked' => (int) $parts->sum(fn (NightRun $run): int => $run->not_asked + $this->behind($run)),
                'isLimitReached' => $limited->sum(static fn (NightRun $run): int => $run->asked + $run->not_asked) > $this->settings->int('payments.nightly_check_limit'),
                'isRed' => $this->isRed(),
                'bankShut' => $this->bankShut(),
            ],
            'redDifferenceCount' => MoneyDifference::query()->where('status', 'open')->where('kind', '<>', DifferenceKind::RefundUnknown->value)
                ->where('found_at', '<=', $this->clock->now()->subDays($this->settings->int('reconciliation.red_after_days')))->count(),
        ];
    }

    /** A night of this week is not done by the evening, or none ran although there was something to compare. */
    public function isRed(): bool
    {
        $now = $this->clock->now();
        $today = DhakaTime::date($now);
        $isEvening = $now->greaterThanOrEqualTo(DhakaTime::fromDhaka($today.' '.self::RED_FROM));
        // The last night that has had its whole day.
        $due = $isEvening ? $today : DhakaTime::date($now->subDay());
        $isUnfinished = NightRun::query()->whereNull('finished_at')->where('night', '<=', $due)->where('night', '>', CarbonImmutable::parse($due)->subDays(self::DAYS)->toDateString())->exists();
        if ($isUnfinished || NightRun::query()->where('night', '>=', $due)->exists()) {
            return $isUnfinished;
        }

        return NightRun::query()->exists() || Payment::query()->where('id', '<', IdTime::first(DhakaTime::fromDhaka($due.' '.NightRuns::START)))->exists();
    }

    /** Of a part that is not done: what still stands behind its place. */
    private function behind(NightRun $run): int
    {
        return $run->finished_at === null && in_array($run->part, NightPart::ASKING, true) ? $this->rows->count($run) : 0;
    }

    private function bankShut(): ?string
    {
        $why = config('payments.gateway') === GatewayBinding::SSLCOMMERZ ? $this->sslcommerz->shutBecause() : null;

        return $why === null ? null : Words::get("money_office.night.shut.{$why}");
    }
}
