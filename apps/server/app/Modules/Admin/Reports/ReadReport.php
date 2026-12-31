<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Report;
use App\Core\Reports\Reports;
use App\Core\Reports\SaysNow;
use App\Core\Reports\Sight;
use App\Core\Settings\SettingsService;
use App\Models\User;
use Carbon\CarbonImmutable;

/** A report as a page: its sums and its first rows, read at one moment (plan-WP-24 decision 8). The file holds the rest. */
final readonly class ReadReport
{
    private const int ROWS = 50;

    private const int MOST_SECONDS = 15;

    public function __construct(private Reports $reports, private Question $question, private OneMoment $moment, private SettingsService $settings) {}

    /** @return list<array{key: string, url: string}> the reports this person may see */
    public function all(User $user): array
    {
        return array_map(static fn (string $key): array => ['key' => $key, 'url' => "/admin/reports/{$key}"], array_keys($this->reports->of($user)));
    }

    /**
     * @param  array<array-key, mixed>  $asked
     * @return array<string, mixed> of AdminReportPage
     */
    public function page(User $user, string $key, array $asked): array
    {
        [$report, $ask] = $this->question->of($user, $key, $asked);

        return [
            'report' => $key,
            'reports' => $this->all($user),
            'onlyMonths' => $ask->sight === Sight::Sums,
            'from' => $ask->span->from,
            'to' => $ask->span->to,
            'maxDays' => $this->settings->int('reports.max_days'),
            'minCell' => $ask->sight === Sight::Sums ? $this->settings->int('reports.min_cell_size') : null,
            'choices' => array_map(static fn (string $part, array $choices): array => ['part' => $part, 'value' => $ask->only[$part] ?? null,
                'options' => array_map(static fn (string $value, string $word): array => ['value' => $value, 'label' => $word], array_map(strval(...), array_keys($choices)), $choices)],
                array_keys($all = $report->narrows($ask->sight)), $all),
            'columns' => array_map(static fn (Column $column): array => ['key' => $column->key, 'unit' => $column->unit?->value, 'adds' => $column->adds], $report->columns($ask->sight)),
            ...$this->moment->read(fn (CarbonImmutable $asOf): array => $this->read($report, $ask, $asOf), self::MOST_SECONDS),
            'orderUrl' => $user->can(Question::EXPORT_RIGHT) ? '/admin/exports' : null,
        ];
    }

    /** @return array<string, mixed> */
    private function read(Report $report, Ask $ask, CarbonImmutable $asOf): array
    {
        $rows = [];
        foreach ($report->rows($ask) as $row) {
            $rows[] = $row;
            if (count($rows) > self::ROWS) {
                break;
            }
        }

        return [
            'asOf' => $asOf->toIso8601ZuluString(),
            'rows' => array_slice($rows, 0, self::ROWS),
            'hasMore' => count($rows) > self::ROWS,
            // As an object also when there is nothing in it.
            'sums' => (object) $report->sums($ask),
            'now' => $report instanceof SaysNow
                ? array_map(static fn (string $key, array $one): array => ['key' => $key, 'unit' => $one['unit']->value, 'value' => $one['value']], array_keys($now = $report->now($ask->sight)), $now)
                : [],
        ];
    }
}
