<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One download of a ready export (plan-WP-08 decision 30; FL-31 step 3). Who: the person, a family manager, or the
 * manager of a dependant removed inside the restore window (decision 49); anyone else 404. Then a fresh step-up and the
 * PIN-reset cool-off (decision 46): the file is the whole record, so a stolen session alone never gets it.
 *
 * A download is taken by one conditional UPDATE (ready, not past its hour, below `data_rights.export_max_downloads`),
 * so two downloads racing for the last one cannot both pass. With it, in the same transaction: the `access_logs` row
 * and the audit row `export.downloaded`. The file is then streamed by this same request, decrypted chunk by chunk:
 * there is no link to the file that could be passed on or used again, and no public address.
 */
final class DownloadExport
{
    public function __construct(
        private readonly DataRequests $requests,
        private readonly SensitiveAction $sensitive,
        private readonly ExportJobs $exports,
        private readonly SettingsService $settings,
        private readonly FileStore $files,
        private readonly AccessLogger $accessLog,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws NotFoundHttpException not the actor's to see, or not an export
     * @throws AccountsProblem export_not_ready (409) while the file is being made; export_gone (410) once the export failed,
     *                         its hour passed, its downloads are used up or its file was deleted
     */
    public function handle(User $actor, string $requestId): StreamedResponse
    {
        $request = $this->requests->find($requestId);
        $basis = $this->requests->authorize($actor, $request->person_id, 'export');
        if ($request->type !== 'export' || $request->export_job_id === null) {
            throw new NotFoundHttpException;
        }
        $this->sensitive->check($actor);

        [$file, $chunks] = DB::transaction(function () use ($request, $basis): array {
            $job = $this->exports->find($request->export_job_id) ?? throw new NotFoundHttpException;
            $count = $this->exports->takeDownload($job->id, $this->settings->int('data_rights.export_max_downloads'));
            if ($count === null) {
                throw in_array($job->status, ['queued', 'running'], true)
                    ? new AccountsProblem('export_not_ready', 409)
                    : new AccountsProblem('export_gone', 410);
            }
            $file = $job->file_id === null ? null : StoredFile::query()->find($job->file_id);
            if ($file === null || $file->isDeleted()) {
                // Rolls the taken download back with the transaction.
                throw new AccountsProblem('export_gone', 410);
            }
            $this->accessLog->log($request->person_id, $request, PersonAccess::accessBasis($basis));
            $this->audit->audit('export.downloaded', $request, after: ['export_job_id' => $job->id, 'download_count' => $count]);

            // The first piece is read here: a store that does not answer rolls the count back instead of using a download up.
            $chunks = $this->files->chunks($file);
            $chunks->valid();

            return [$file, $chunks];
        }, 3);

        return new StreamedResponse(function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'my-data.zip'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
