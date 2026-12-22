<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataRegistry;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Export\ExportFile;
use App\Modules\Accounts\Support\Export\FhirShape;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\Sections\SecuritySection;
use Illuminate\Contracts\Queue\ShouldQueue;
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
 * Safe to run twice: only a `queued` or `running` export is built, and it becomes `ready` under the person row lock
 * only while the person is not erased and the request is still open; otherwise the export is `expired` and the file
 * deleted again. A section that gives something ExportFile does not write fails the export: nothing is left out in
 * silence. After 3 tries the export is `failed`, operations are told, and the request stays open for them.
 */
final class ExportDataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /** @var list<int> seconds before the second and the third try */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $exportJobId)
    {
        $this->onQueue('reports');
    }

    public function handle(
        ExportJobs $jobs,
        DataRequests $requests,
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
        $person = Person::query()->find($job->person_id);
        if ($person === null || ! $this->wanted($person) || ! $jobs->start($job->id)) {
            $jobs->stop($job->id, 'expired');

            return;
        }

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

        $file = $files->storeGenerated(ObjectPath::export($job->id), $built['zip'], 'application/zip', 'my-data.zip', $person->id, $job->requested_by);
        try {
            $ready = DB::transaction(function () use ($jobs, $requests, $settings, $audit, $clock, $job, $file, $built, $shape): bool {
                $person = $requests->lockPerson($job->person_id);
                $request = $this->request(lock: true);
                if ($request === null || ! $this->wanted($person)) {
                    return false;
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
                $requester = User::query()->find($request->requested_by);
                if ($requester !== null) {
                    AccountNotices::sendAfterCommit($requester, 'accounts.export_ready', personId: $person->id);
                }

                return true;
            }, 2);
        } catch (Throwable $problem) {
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
            $request = $this->request(lock: false);
            if ($request !== null) {
                app(AuditLogger::class)->audit('export.failed', $request, after: ['export_job_id' => $this->exportJobId, 'export_status' => 'failed']);
            }
            foreach (DataRequests::operations() as $staff) {
                AccountNotices::sendAfterCommit($staff, 'accounts.export_failed');
            }
        });
    }

    /** The open request this export belongs to, or null (cancelled, closed, gone). */
    private function request(bool $lock): ?DataRightsRequest
    {
        $query = DataRightsRequest::query()->where('export_job_id', $this->exportJobId)->whereIn('status', DataRequests::OPEN);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function wanted(Person $person): bool
    {
        return $person->erased_at === null && $this->request(lock: false) !== null;
    }
}
