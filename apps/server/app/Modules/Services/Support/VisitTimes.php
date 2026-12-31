<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;

/**
 * The parts of a day in which somebody can come to the house (settings `services.windows` and `services.days_ahead`), in Dhaka. A part
 * that begins before the order can be paid is not offered any more. How many visits a lab can do is not known here: the lab says yes or no.
 */
final class VisitTimes
{
    public function __construct(private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** @return list<array{day: string, windows: list<array{window: string, from: CarbonImmutable, to: CarbonImmutable}>}> days without a part left are not in it */
    public function offered(): array
    {
        $today = DhakaTime::toDhaka($this->clock->now())->startOfDay();
        // Nobody pays for a visit that has begun.
        $first = $this->clock->now()->addMinutes($this->settings->int('services.pay_minutes_lab'));
        $days = [];
        for ($ahead = 0; $ahead <= $this->settings->int('services.days_ahead'); $ahead++) {
            $day = $today->addDays($ahead)->format('Y-m-d');
            $windows = [];
            foreach ($this->settings->list('services.windows') as $window) {
                [$from, $to] = self::times($day, (string) $window);
                if ($from->greaterThanOrEqualTo($first)) {
                    $windows[] = ['window' => (string) $window, 'from' => $from, 'to' => $to];
                }
            }
            if ($windows !== []) {
                $days[] = ['day' => $day, 'windows' => $windows];
            }
        }

        return $days;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws ServiceProblem window_gone (409): it begins too soon by now, or it is not offered (any more)
     */
    public function of(string $day, string $window): array
    {
        foreach ($this->offered() as $one) {
            foreach ($one['day'] === $day ? $one['windows'] : [] as $part) {
                if ($part['window'] === $window) {
                    return [$part['from'], $part['to']];
                }
            }
        }

        throw new ServiceProblem('window_gone', field: 'window');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private static function times(string $day, string $window): array
    {
        [$from, $to] = explode('-', $window);

        return [CarbonImmutable::parse("{$day} {$from}", 'Asia/Dhaka')->utc(), CarbonImmutable::parse("{$day} {$to}", 'Asia/Dhaka')->utc()];
    }
}
