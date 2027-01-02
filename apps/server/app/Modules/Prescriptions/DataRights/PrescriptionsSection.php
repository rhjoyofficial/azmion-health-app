<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Support\Facades\DB;

/**
 * `prescriptions.prescriptions` (plan-WP-17 decisions 20 and 40): the prescriptions of a person in the copy of their data (PrescriptionsCopy)
 * and at a deletion.
 *
 * A deletion keeps what was signed, with its paper: it is part of the health record, which has its own years, and an old paper can still be
 * checked at the pharmacy. The bells go now: nobody is woken for somebody who has left.
 */
final class PrescriptionsSection implements PersonDataSection
{
    public const string KEY = 'prescriptions.prescriptions';

    private const string RECORD = 'part of the health record, retention.health_records.years_after_last_activity, plan-WP-17 decision 40';

    public function __construct(private readonly PrescriptionsCopy $copy) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['prescriptions', 'medication_reminders'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $this->copy->write(self::KEY, $personId, $bundle);
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $bells = ErasureLog::delete($ctx, 'medication_reminders', 'DELETE FROM medication_reminders WHERE person_id = ? RETURNING id', [$personId]);

        $report = (new ErasureReport)->deleted('medication_reminders', $bells)
            ->kept('prescriptions', DB::table('prescriptions')->where('person_id', $personId)->count(), self::RECORD);
        $papers = DB::table('files')->where('owner_person_id', $personId)->whereNull('deleted_at')->whereRaw(PrescriptionPapers::CONDITION)->count();

        // Several sections speak about files, so this one only does when it keeps some.
        return $papers > 0 ? $report->kept('files', $papers, self::RECORD) : $report;
    }
}
