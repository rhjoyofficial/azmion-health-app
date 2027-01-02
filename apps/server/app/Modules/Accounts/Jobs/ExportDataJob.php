<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Files\Scan\FileScans;
use App\Core\Files\Scan\ScanState;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AskerRight;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Export\CarriedFiles;
use App\Modules\Accounts\Support\Export\ExportFile;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Accounts\Support\Export\NotIncluded;
use App\Modules\Accounts\Support\Export\ZipWriter;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\Sections\SecuritySection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Builds the file of one "my data" export (plan-WP-08 decision 30), on the `reports` queue. Queued by MakeDataRequest
 * once the request has committed; it carries the export job id only.
 *
 * It asks every registered person section for its part (never a user section: those are for logins without a person)
 * and stores one encrypted zip. The file holds the data of the one person asked for. `foundation.security` (the number
 * and the devices of that person's login) goes in only when that login itself asked: a family manager who exports
 * someone gets no login data, neither the other person's nor their own (decisions 48 and 49).
 *
 * Safe to run twice: only a `queued` export is built, or a `running` one whose worker died, and it becomes `ready` under the person row lock
 * only while the person is not erased, the request is still open and the one who asked still may (the same question is
 * asked before anything is read); otherwise the export is `expired` and the file deleted again. A section that gives something ExportFile does not write, or a stored file that may not
 * go in (CarriedFiles), fails the export: nothing is left out in silence. In the place of a file the scanner has not found clean lies a text that says so (NotIncluded). Every try first deletes what an earlier one left in the store. After 3 tries the export is `failed`, operations are told, and the request stays open for them.
 */
final class ExportDataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = ExportJobs::TRY_SECONDS;

    /** Seconds until a delivery that met a running try asks again: longer than that try can last. */
    private const int ASK_AGAIN = 330;

    /** So long files are scanned on the way; what is left then is named in the copy, not in it. */
    private const int SCAN_SECONDS = 100;

    /** @var list<int> seconds before the second and the third try */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $exportJobId)
    {
        $this->onQueue(QueueName::Reports);
    }

    public function handle(
        ExportJobs $jobs,
        DataRequests $requests,
        LostRequests $lost,
        PersonDataRegistry $registry,
        FileStore $files,
        SettingsService $settings,
        AuditLogger $audit,
        Clock $clock,
    ): void {
        $job = $jobs->find($this->exportJobId);
        if ($job === null || ! in_array($job->status, ['queued', 'running'], true)) {
            return;
        }
        [$person, $started] = DB::transaction(function () use ($job, $jobs, $requests, $lost): array {
            $person = $requests->lockPerson($job->person_id);
            if ($this->wanted($person, $requests, $lost) === null) {
                return [null, false];
            }

            return [$person, $jobs->start($job->id)];
        }, 2);
        if ($person === null) {
            $jobs->stop($job->id, 'expired');

            return;
        }
        if (! $started) {
            // The same export is being built by another worker: nothing is touched, and this delivery looks again later.
            $this->release(self::ASK_AGAIN);

            return;
        }

        try {
            $this->build($person, $job, $jobs, $requests, $lost, $registry, $files, $settings, $audit, $clock);
        } catch (Throwable $problem) {
            // The next try would find it `running` and wait for a worker that is no more.
            $jobs->waitAgain($job->id);
            throw $problem;
        }
    }

    /** @param  object{id: string, status: string, person_id: string, requested_by: string, file_id: ?string, expires_at: ?string, download_count: int}  $job */
    private function build(
        Person $person,
        object $job,
        ExportJobs $jobs,
        DataRequests $requests,
        LostRequests $lost,
        PersonDataRegistry $registry,
        FileStore $files,
        SettingsService $settings,
        AuditLogger $audit,
        Clock $clock,
    ): void {
        // Under the person row lock, as the last step below: a try that is still running either has named its file, and then it
        // is no leftover, or finds it deleted and stops.
        DB::transaction(function () use ($jobs, $requests, $files, $job): void {
            $requests->lockPerson($job->person_id);
            foreach ($jobs->leftovers($job->id) as $left) {
                $files->delete($left, 'an earlier try of this export was stopped');
            }
        }, 2);

        $bundle = new ExportBundle;
        $ownLogin = $person->user_id !== null && $person->user_id === $job->requested_by;
        foreach ($registry->sections() as $section) {
            if ($section->key() !== SecuritySection::KEY || $ownLogin) {
                $section->export($person->id, $bundle);
            }
        }
        $built = ExportFile::build($person, $bundle, $clock->now());
        $shape = FhirShape::check($built['bundle']);
        if (! $shape['valid']) {
            // The errors name resources and fields, never a value (FhirShape).
            throw new RuntimeException('the export did not pass its shape check: '.implode('; ', $shape['errors']));
        }

        // Every stored file is looked at before the first one is read, so a refusal costs nothing.
        $carried = CarriedFiles::of($bundle, $person->id);
        $scans = app(FileScans::class);
        $scanUntil = hrtime(true) + self::SCAN_SECONDS * 1_000_000_000;
        $zip = new ZipWriter($clock->now());
        try {
            foreach ($built['texts'] as $name => $text) {
                $zip->add($name, $text);
            }
            foreach ($carried as ['name' => $name, 'file' => $stored]) {
                // Scanned here when nobody has yet: the person waits for the whole copy anyway.
                $state = $stored->scan_state->mayLeave() ? $files->stateOf($stored) : ScanState::Waiting;
                if (! $state->mayLeave() && hrtime(true) < $scanUntil) {
                    $state = $scans->look($stored->id);
                }
                if ($state->mayLeave()) {
                    $zip->addStored($name, $files->chunks($stored), $stored->size_bytes);
                } else {
                    $zip->add($name.NotIncluded::ENDING, NotIncluded::text($state));
                }
            }
            $file = $files->storeGenerated(ObjectPath::export($job->id), $zip->finish(), 'application/zip', 'my-data.zip', $person->id, $job->requested_by);
        } finally {
            $zip->close();
        }
        try {
            $ready = DB::transaction(function () use ($jobs, $requests, $lost, $settings, $audit, $clock, $job, $file, $built, $shape): bool {
                $person = $requests->lockPerson($job->person_id);
                $request = $this->wanted($person, $requests, $lost);
                if ($request === null) {
                    return false;
                }
                if (StoredFile::query()->whereKey($file->id)->whereNull('deleted_at')->lockForUpdate()->doesntExist()) {
                    throw new RuntimeException('another try of this export deleted its file');
                }
                $expiresAt = $clock->now()->addHours($settings->int('data_rights.export_link_hours'));
                if (! $jobs->ready($job->id, $file->id, $built['resources'], $shape, $expiresAt)) {
                    return false;
                }
                $before = $request->status;
                if ($before !== 'in_progress') {
                    // received and waiting_patient reach done only through in_progress (the trigger of migration 003060).
                    $request->forceFill(['status' => 'in_progress', 'updated_at' => $clock->now()])->save();
                }
                $request->forceFill(['status' => 'done', 'updated_at' => $clock->now()])->save();
                $audit->audit('data_request.updated', $request, before: ['status' => $before], after: ['status' => 'done']);
                foreach ($requests->readersOf($request) as $reader) {
                    AccountNotices::sendAfterCommit($reader, 'accounts.export_ready', personId: $person->id);
                }

                return true;
            }, 2);
        } catch (Throwable $problem) {
            $now = $jobs->find($job->id);
            if ($now?->status === 'ready' && $now->file_id === $file->id) {
                // It has committed and only a notice after it failed: the page offers this file, so it stays.
                report($problem);

                return;
            }
            $files->delete($file, 'the export was not finished');
            throw $problem;
        }
        if (! $ready) {
            $files->delete($file, 'the export is no longer wanted');
            $jobs->stop($job->id, 'expired');
        }
    }

    /** After the last try: the export is failed, operations are told once, the request stays open for them. */
    public function failed(?Throwable $problem): void
    {
        if (! app(ExportJobs::class)->stop($this->exportJobId, 'failed')) {
            return;
        }
        DB::transaction(function (): void {
            $request = $this->request()->first();
            if ($request !== null) {
                app(AuditLogger::class)->audit('export.failed', $request, after: ['export_job_id' => $this->exportJobId, 'export_status' => 'failed']);
            }
            foreach (DataRequests::operations() as $staff) {
                AccountNotices::sendAfterCommit($staff, 'accounts.export_failed');
            }
        });
    }

    /**
     * The open request this export is made for, its row locked, when its file may be made now; else null. Asked under the
     * person row lock. A request whose asker may ask no more is closed here; one whose asker is locked stays open, and
     * operations can start its export again after the unlock.
     */
    private function wanted(Person $person, DataRequests $requests, LostRequests $lost): ?DataRightsRequest
    {
        $request = $person->erased_at === null ? $this->request()->lockForUpdate()->first() : null;
        $right = $request === null ? null : $requests->askerRight($request);
        if ($request !== null && $right === AskerRight::Lost) {
            $lost->close($request);
        }

        return $right === AskerRight::Holds ? $request : null;
    }

    /** @return Builder<DataRightsRequest> the open request this export belongs to: none when it was cancelled or closed */
    private function request(): Builder
    {
        return DataRightsRequest::query()->where('export_job_id', $this->exportJobId)->whereIn('status', DataRequests::OPEN);
    }
}
