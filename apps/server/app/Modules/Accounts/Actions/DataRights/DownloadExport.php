<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\SensitiveAction;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One download of a ready export (plan-WP-08 decision 30; FL-31 step 3). Who: the person, a family manager, or the
 * manager of a dependant removed inside the restore window (decision 49), and for an export operations opened after it
 * the managers of the group the person was removed from (review RW8D1, H1); anyone else 404. Then a fresh step-up and the
 * PIN-reset cool-off (decision 46): the file is the whole record, so a stolen session alone never gets it.
 *
 * A download is taken by one conditional UPDATE (ready, not past its hour, below `data_rights.export_max_downloads`),
 * so two downloads racing for the last one cannot both pass. With it, in the same transaction: the `access_logs` row
 * and the audit row `export.downloaded`. The file is then streamed by this same request, decrypted chunk by chunk:
 * there is no link to the file that could be passed on or used again, and no public address.
 */
final class DownloadExport
{
    private const array HEADERS = [
        'Content-Type' => 'application/zip',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'private, no-store',
        'Content-Security-Policy' => "default-src 'none'; sandbox",
    ];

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
     * Every check of a download and nothing else: no count, no access log row, no audit row. For a HEAD, and for the page's
     * own request, which cannot save a file and is only sent on to the plain GET; that GET asks everything again. Throws
     * as handle().
     */
    public function check(User $actor, string $requestId): void
    {
        [$request] = $this->allowed($actor, $requestId);
        $job = $this->exports->find($request->export_job_id) ?? throw new NotFoundHttpException;
        $view = $this->exports->view($job, $this->settings->int('data_rights.export_max_downloads'));
        if ($view['status'] !== 'ready' || $view['downloadsLeft'] === 0) {
            throw self::refusal($job->status);
        }
        self::file($job->file_id);
    }

    /** The answer to a HEAD: what a GET would say, without the file, and no download is used up (review RW8D1, L2). */
    public function head(User $actor, string $requestId): Response
    {
        $this->check($actor, $requestId);

        return new Response('', 200, self::HEADERS + ['Content-Disposition' => self::disposition()]);
    }

    /**
     * @throws NotFoundHttpException not the actor's to see, or not an export
     * @throws AccountsProblem export_not_ready (409) while the file is being made; export_gone (410) once the export failed,
     *                         its hour passed, its downloads are used up or its file was deleted
     */
    public function handle(User $actor, string $requestId): StreamedResponse
    {
        [$request, $basis] = $this->allowed($actor, $requestId);

        [$file, $chunks] = DB::transaction(function () use ($request, $basis): array {
            $job = $this->exports->find($request->export_job_id) ?? throw new NotFoundHttpException;
            $count = $this->exports->takeDownload($job->id, $this->settings->int('data_rights.export_max_downloads'));
            if ($count === null) {
                throw self::refusal($job->status);
            }
            // A refusal here rolls the taken download back with the transaction.
            $file = self::file($job->file_id);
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
        }, 200, self::HEADERS + ['Content-Length' => (string) $file->size_bytes, 'Content-Disposition' => self::disposition()]);
    }

    private static function disposition(): string
    {
        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'my-data.zip');
    }

    /** @return array{DataRightsRequest, PersonBasis} the export request, once the actor may take it here and now */
    private function allowed(User $actor, string $requestId): array
    {
        $request = $this->requests->find($requestId);
        $basis = $this->requests->authorizeExport($actor, $request);
        if ($request->type !== 'export' || $request->export_job_id === null) {
            throw new NotFoundHttpException;
        }
        $this->sensitive->check($actor);

        return [$request, $basis];
    }

    private static function refusal(string $jobStatus): AccountsProblem
    {
        return in_array($jobStatus, ['queued', 'running'], true) ? new AccountsProblem('export_not_ready', 409) : new AccountsProblem('export_gone', 410);
    }

    private static function file(?string $fileId): StoredFile
    {
        $file = $fileId === null ? null : StoredFile::query()->find($fileId);

        return $file === null || $file->isDeleted() ? throw new AccountsProblem('export_gone', 410) : $file;
    }
}
