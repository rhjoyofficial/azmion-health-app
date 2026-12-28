<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Payments\Enums\PaperKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The next number of a paper: RCT-2027-000042. One row per kind and year of Dhaka, held until the transaction of the paper ends: the next
 * one waits, and when the paper fails its number goes back with it. So no number is used twice and none is left out. The letters are a
 * setting; new letters change nothing in the count.
 *
 * The last lock of all (plan-WP-13 "Lock order", row 16): take nothing after it.
 */
final class PaperNumbers
{
    public function __construct(private readonly SettingsService $settings) {}

    public function next(PaperKind $kind, CarbonImmutable $at): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a number of a paper needs the transaction of its paper');
        }
        $letters = $this->settings->fresh('documents.number_prefix');
        $prefix = is_array($letters) ? ($letters[$kind->value] ?? null) : null;
        if (! is_string($prefix)) {
            throw new LogicException("no letters for a paper of the kind {$kind->value}");
        }
        $year = self::year($at);
        $number = DB::scalar(<<<'SQL'
            INSERT INTO invoice_number_counters (kind, year, last_no) VALUES (?, ?, 1)
            ON CONFLICT (kind, year) DO UPDATE SET last_no = invoice_number_counters.last_no + 1, updated_at = now()
            RETURNING last_no
            SQL, [$kind->value, $year], false);

        return sprintf('%s-%d-%06d', $prefix, $year, $number);
    }

    /** The calendar year in Dhaka, not the tax year. The accountant's word may change it: here, and nowhere else (question A2). */
    private static function year(CarbonImmutable $at): int
    {
        return DhakaTime::toDhaka($at)->year;
    }
}
