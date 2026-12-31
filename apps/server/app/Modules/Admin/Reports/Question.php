<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Report;
use App\Core\Reports\Reports;
use App\Core\Reports\Sight;
use App\Core\Reports\Span;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What somebody may ask a report, from an address or from an order (plan-WP-24 decisions 7 and 9). */
final readonly class Question
{
    public const string RIGHT = 'admin.reports.run';

    public const string EXPORT_RIGHT = 'admin.reports.export';

    private const string PAGE = '/admin/reports';

    public function __construct(private Reports $reports, private SettingsService $settings, private Clock $clock) {}

    /**
     * @param  array<array-key, mixed>  $asked  from, to and only[...]
     * @return array{0: Report, 1: Ask}
     *
     * @throws NotFoundHttpException there is no such report for them
     * @throws ValidationException days nobody can have, back to the page with its own days
     */
    public function of(User $user, string $key, array $asked): array
    {
        $report = $this->reports->get($key);
        $sight = $report?->sight($user);
        if ($report === null || $sight === null) {
            throw new NotFoundHttpException;
        }

        return [$report, new Ask($user, $sight, $this->span($key, $sight, $asked), $this->only($report, $sight, $asked['only'] ?? []))];
    }

    /** What the page shows before anybody has chosen: this month so far, or the last one that is over. */
    public function usual(Sight $sight): Span
    {
        $today = DhakaTime::toDhaka($this->clock->now());

        return $sight === Sight::Rows
            ? Span::days(DhakaTime::date($today->startOfMonth()), DhakaTime::date($today))
            : Span::month($today->startOfMonth()->subMonth()->format('Y-m'));
    }

    /** @param  array<array-key, mixed>  $asked */
    private function span(string $key, Sight $sight, array $asked): Span
    {
        if (! isset($asked['from']) && ! isset($asked['to'])) {
            return $this->usual($sight);
        }
        [$from, $to] = [$asked['from'] ?? null, $asked['to'] ?? null];
        if (! is_string($from) || ! is_string($to) || ! self::isDay($from) || ! self::isDay($to)) {
            throw $this->wrong($key, 'days');
        }
        try {
            $span = Span::days($from, $to);
        } catch (InvalidArgumentException) {
            throw $this->wrong($key, 'days');
        }
        $most = $this->settings->int('reports.max_days');

        return match (true) {
            $span->length() > $most => throw $this->wrong($key, 'too_long', ['days' => $most]),
            $sight === Sight::Sums && ! $span->isMonthsThatAreOver($this->clock->now()) => throw $this->wrong($key, 'months'),
            default => $span,
        };
    }

    /** @return array<string, string> */
    private function only(Report $report, Sight $sight, mixed $asked): array
    {
        $only = [];
        foreach ($report->narrows($sight) as $part => $choices) {
            $which = is_array($asked) ? ($asked[$part] ?? null) : null;
            if ($which !== null && $which !== '') {
                $only[$part] = is_string($which) && isset($choices[$which]) ? $which : throw $this->wrong($report->key(), 'choice');
            }
        }

        return $only;
    }

    private static function isDay(string $day): bool
    {
        return preg_match('/\A20(\d{2})-(\d{2})-(\d{2})\z/', $day, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], 2000 + (int) $parts[1]);
    }

    /** @param  array<string, int>  $values */
    private function wrong(string $key, string $why, array $values = []): ValidationException
    {
        return ValidationException::withMessages(['from' => [Words::get("reports.wrong.{$why}", $values)]])->redirectTo(self::PAGE."/{$key}");
    }
}
