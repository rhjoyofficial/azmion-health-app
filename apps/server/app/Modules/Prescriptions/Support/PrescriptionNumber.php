<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;

/**
 * The number of a new prescription: RX-2027-000456 (plan-WP-17 decision 1). A sequence and not a counter row as for the papers of money:
 * a draft that is thrown away leaves a hole, and no doctor waits for another. The count never starts again.
 */
final class PrescriptionNumber
{
    public const string KIND = 'prescription';

    /** For a value of the setting that was saved before prescriptions had letters. */
    public const string LETTERS = 'RX';

    public function __construct(private readonly SettingsService $settings) {}

    public function next(CarbonImmutable $at): string
    {
        $letters = $this->settings->fresh('documents.number_prefix');
        $prefix = is_array($letters) ? ($letters[self::KIND] ?? null) : null;
        $no = DB::scalar("SELECT nextval('prescription_number_seq')", [], false);

        return sprintf('%s-%d-%06d', is_string($prefix) ? $prefix : self::LETTERS, DhakaTime::toDhaka($at)->year, $no);
    }
}
