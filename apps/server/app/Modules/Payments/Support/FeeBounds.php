<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Money\Money;
use App\Core\Money\MoneyFormat;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** The smallest and the largest consultation fee and the days a new one may start on (plan-WP-11 decisions 26 and 28). */
final class FeeBounds
{
    /** A new price starts today or at most this many days ahead. */
    public const int DAYS_AHEAD = 366;

    private const string MIN = 'payments.fee.min_taka';

    private const string MAX = 'payments.fee.max_taka';

    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{minTaka: int, maxTaka: int} for a page */
    public function forPage(): array
    {
        return ['minTaka' => $this->settings->int(self::MIN), 'maxTaka' => $this->settings->int(self::MAX)];
    }

    /** @throws ValidationException on `fee_taka`, naming the bound */
    public function assertAmount(int $feeTaka): void
    {
        [$min, $max] = [$this->settings->fresh(self::MIN), $this->settings->fresh(self::MAX)];
        if (! is_int($min) || ! is_int($max)) {
            throw new InvalidArgumentException('the bounds of a fee are whole taka');
        }
        if ($feeTaka < $min || $feeTaka > $max) {
            [$key, $bound] = $feeTaka < $min ? ['fees.error.fee_too_low', $min] : ['fees.error.fee_too_high', $max];
            throw ValidationException::withMessages(['fee_taka' => [Words::get($key, ['amount' => MoneyFormat::short(Money::of($bound))])]]);
        }
    }

    /**
     * @param  string|null  $day  "YYYY-MM-DD" in Dhaka
     *
     * @throws ValidationException on $field
     */
    public static function assertStart(?string $day, CarbonImmutable $now, string $field): void
    {
        if ($day === null) {
            return;
        }
        try {
            DhakaTime::dayStart($day);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => [Words::get('fees.error.day')]]);
        }
        $days = self::startDays($now);
        if ($day < $days['first'] || $day > $days['last']) {
            throw ValidationException::withMessages([$field => [Words::get($day < $days['first'] ? 'fees.error.day_past' : 'fees.error.day_far', ['days' => self::DAYS_AHEAD])]]);
        }
    }

    /** @return array{first: string, last: string} the first and the last day a new price may start on */
    public static function startDays(CarbonImmutable $now): array
    {
        return ['first' => DhakaTime::date($now), 'last' => DhakaTime::toDhaka($now)->addDays(self::DAYS_AHEAD)->format('Y-m-d')];
    }
}
