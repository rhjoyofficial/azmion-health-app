<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\HealthRecord\HealthRecordYears;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Time\Clock;
use App\Modules\Accounts\Jobs\DeleteErasedFilesJob;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\LegalHolds;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The half of an erasure that EraseAccount and EraseDependant share (plan-WP-08 decision 33): every section erases its own
 * tables, the `persons` row becomes a tombstone other records can point at, the outcome is written on the request, and the
 * files go after the commit. All of it in the caller's transaction: when one section fails, nothing was erased.
 */
final class ErasedRecord
{
    public const string NAME = 'Erased person';

    /** Files a job: what one worker deletes inside its 60 seconds. */
    public const int FILES_AT_ONCE = 100;

    /** What the tombstone loses; the plan names these and no others. */
    public const array EMPTIED = ['display_name', 'birth_date', 'upazila_id', 'blood_group'];

    public function __construct(
        private readonly PersonDataRegistry $registry,
        private readonly LegalHolds $holds,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** The last question before anything is lost. RunDeletion has asked it all already; whoever comes another way is stopped here. */
    public function personFor(DataRightsRequest $request): Person
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('an erasure runs in the transaction and under the locks of RunDeletion');
        }
        $person = Person::query()->findOrFail($request->person_id);
        if ($request->type !== 'deletion' || $request->status !== 'switched_off' || $person->erased_at !== null) {
            throw new LogicException('only a person whose accepted deletion still waits is erased');
        }
        // The database lets a stopped request end (review RW8F0), so the code does not.
        if ($request->stopped_at !== null) {
            throw new LogicException('a stopped deletion erases nobody');
        }
        if ($this->holds->blocks($person->id)) {
            throw new LogicException('a person under a legal hold is not erased');
        }

        return $person;
    }

    public function erase(DataRightsRequest $request, Person $person, ErasureContext $ctx): void
    {
        $reports = array_map(fn ($section): ErasureReport => $section->erase($person->id, $ctx), $this->registry->sections());

        $now = $this->clock->now();
        $person->refresh()->forceFill(['display_name' => self::NAME, 'birth_date' => null, 'upazila_id' => null, 'blood_group' => null,
            // The years of the health record of a child start at the 18th birthday; for somebody of age nothing is left.
            'of_age_on' => HealthRecordYears::comesOfAge($person->birth_date, $now), 'erased_at' => $now, 'updated_at' => $now])->save();
        ErasureLog::write($ctx, 'persons', [$person->id], 'tombstoned');
        $this->audit->audit('deletion.erased', $request, after: ['person_id' => $person->id, 'erased_at' => $now->toIso8601ZuluString('microsecond')]);

        $request->forceFill(['outcome_enc' => self::outcome($reports), 'details_enc' => null]);

        $files = array_values(array_unique(array_merge(...array_map(fn (ErasureReport $report): array => $report->fileIds(), $reports))));
        DB::afterCommit(static function () use ($files, $ctx): void {
            self::queueFiles($files, $ctx);
        });
    }

    /**
     * The person is erased by now, whatever the queue says. A job that cannot be queued is reported and holds up neither the
     * other files nor the last text; the daily jobs that delete old ID photos and old exports find its files again.
     *
     * @param  list<string>  $files
     */
    private static function queueFiles(array $files, ErasureContext $ctx): void
    {
        foreach (array_chunk($files, self::FILES_AT_ONCE) as $some) {
            try {
                DeleteErasedFilesJob::dispatch($some, $ctx->run->ruleValue, $ctx->run->jobRunId);
            } catch (Throwable $away) {
                report($away);
            }
        }
    }

    /**
     * What was deleted, emptied and kept, and why: one line a table, for staff. Tables and numbers only, nothing of the person.
     * What is kept is named also with 0, so that a table that was looked at is not taken for one that was forgotten.
     *
     * @param  list<ErasureReport>  $reports
     */
    private static function outcome(array $reports): string
    {
        $lines = [];
        foreach ($reports as $report) {
            foreach ($report->lines() as $line) {
                if ($line['rows'] > 0 || $line['method'] === 'kept') {
                    $lines[] = "{$line['table']}: {$line['rows']} {$line['method']}".($line['detail'] === null ? '' : " ({$line['detail']})");
                }
            }
            if ($report->fileIds() !== []) {
                $lines[] = 'files: '.count($report->fileIds()).' to be deleted';
            }
        }

        return implode("\n", $lines);
    }
}
