<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Report;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Settings\SettingsService;
use App\Core\Sheets\SheetWriter;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use Carbon\CarbonImmutable;

/**
 * Writes a report to a file (plan-WP-24 decisions 8 and 11): what it is and as of when, the heads, every row, and the sums as the last row.
 * The sums are asked on their own; when the rows do not add up to them, there is no file.
 */
final readonly class ReportFile
{
    private const int MOST_SECONDS = 240;

    public function __construct(private OneMoment $moment, private SettingsService $settings) {}

    /**
     * @param  string  $folder  for the parts of an XLSX while it is written
     * @return array{asOf: CarbonImmutable, rows: int}
     *
     * @throws ReportRefused too_many_rows, sums_differ
     */
    public function write(Report $report, Ask $ask, string $format, string $path, string $folder): array
    {
        $sheet = SheetWriter::open($path, $format, $folder);
        try {
            return $this->moment->read(fn (CarbonImmutable $asOf): array => ['asOf' => $asOf, 'rows' => $this->table($sheet, $report, $ask, $asOf)], self::MOST_SECONDS);
        } finally {
            $sheet->close();
        }
    }

    private function table(SheetWriter $sheet, Report $report, Ask $ask, CarbonImmutable $asOf): int
    {
        $columns = $report->columns($ask->sight);
        $hidden = Words::get('reports.hidden');
        $most = $this->settings->int('reports.max_rows');

        $sheet->row([Words::get('reports.file.about', [
            'name' => Words::get("reports.{$report->key()}.name"), 'from' => $ask->span->from, 'to' => $ask->span->to,
            'time' => DhakaTime::toDhaka($asOf)->format('Y-m-d H:i'),
        ])]);
        $sheet->row(array_map(self::head(...), $columns));

        $rows = 0;
        $added = array_fill_keys(array_column(array_filter($columns, static fn (Column $column): bool => $column->adds), 'key'), 0);
        $isPart = [];
        foreach ($report->rows($ask) as $row) {
            if (++$rows > $most) {
                throw new ReportRefused(ReportRefused::TOO_MANY_ROWS, (string) $most);
            }
            $sheet->row(array_map(static fn (Column $column): int|string|null => array_key_exists($column->key, $row) ? $row[$column->key] : $hidden, $columns));
            foreach ($added as $key => $sum) {
                $added[$key] = $sum + (int) ($row[$key] ?? 0);
                $isPart[$key] = ($isPart[$key] ?? false) || ! array_key_exists($key, $row);
            }
        }

        $sums = $report->sums($ask);
        foreach ($added as $key => $sum) {
            // Whoever sees sums only may miss cells; whoever sees rows misses none, so a sum that is not there is a mistake.
            $mayDiffer = $ask->sight === Sight::Sums && (($isPart[$key] ?? false) || ! isset($sums[$key]));
            if (! $mayDiffer && ($sums[$key] ?? null) !== $sum) {
                throw new ReportRefused(ReportRefused::SUMS_DIFFER, $key);
            }
        }
        $sheet->row(array_map(static fn (Column $column, int $at): int|string|null => match (true) {
            $column->adds => $sums[$column->key] ?? $hidden,
            $at === 0 => Words::get('reports.sum'),
            default => null,
        }, $columns, array_keys($columns)));

        return $rows;
    }

    private static function head(Column $column): string
    {
        $name = Words::get("reports.column.{$column->key}");

        return match ($column->unit) {
            Unit::Taka => Words::get('reports.file.taka', ['name' => $name]),
            Unit::Seconds => Words::get('reports.file.seconds', ['name' => $name]),
            default => $name,
        };
    }
}
