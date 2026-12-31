<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Models\ReportExport;
use App\Modules\Admin\Reports\OrderReport;
use App\Modules\Admin\Reports\ReportRights;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Reports as files (plan-WP-24 decision 11): ordered, waited for, and taken only by whoever ordered them and still may. */
final readonly class ReportFileController
{
    public function __construct(private ReportRights $rights, private FileStore $files, private Clock $clock) {}

    public function store(Request $request, #[CurrentUser] User $staff, OrderReport $order): RedirectResponse
    {
        $request->validate(['report' => ['required', 'string', 'max:40'], 'format' => ['required', 'string', 'max:10']]);
        $order->handle($staff, $request->string('report')->toString(), $request->only(['from', 'to', 'only']), $request->string('format')->toString());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('reports.files.ordered')]);

        return redirect('/admin/exports', 303);
    }

    public function index(Request $request, #[CurrentUser] User $staff): Response
    {
        $now = $this->clock->now();
        $page = ListQuery::from($request)->defaultSort('-created_at')->cursor(ReportExport::query()->where('requested_by', $staff->id));

        return Inertia::render('admin/reports/files', ['files' => $page->through(static function (ReportExport $one) use ($now): array {
            $state = $one->status === 'ready' && $one->expires_at?->greaterThan($now) !== true ? 'expired' : $one->status;

            return [
                'id' => $one->id,
                'report' => $one->params['report'],
                'from' => $one->params['from'],
                'to' => $one->params['to'],
                'format' => $one->format,
                'state' => $state,
                'failedReason' => $one->failed_reason,
                'orderedAt' => $one->created_at->toIso8601ZuluString(),
                'asOf' => $one->as_of?->toIso8601ZuluString(),
                'rows' => $one->row_count,
                'expiresAt' => $state === 'ready' ? $one->expires_at?->toIso8601ZuluString() : null,
                'url' => $state === 'ready' ? "/admin/exports/{$one->id}/file" : null,
            ];
        })->toArray()]);
    }

    /** To the address of the file, which is signed and lives for some minutes: a page that stood open for long still finds it. */
    public function open(string $export, #[CurrentUser] User $staff): RedirectResponse
    {
        [$one, $file] = $this->mine($export, $staff);

        return redirect()->away($this->files->link($file, 'admin.exports.file', ['export' => $one->id], $one->expires_at));
    }

    public function file(string $export, string $file, Request $request, #[CurrentUser] User $staff, AuditLogger $audit): StreamedResponse
    {
        [$one, $stored] = $this->mine($export, $staff);
        $answer = $this->files->serve($request, $stored, static fn (): bool => true);
        $one->increment('download_count');
        $audit->audit('report.taken', $one, reason: OrderReport::about($one));

        return $answer;
    }

    /**
     * @return array{0: ReportExport, 1: StoredFile}
     *
     * @throws NotFoundHttpException not theirs, not ready, over, or no longer allowed: all the same to whoever asks
     */
    private function mine(string $export, User $staff): array
    {
        $one = ReportExport::query()->whereKey($export)->where('requested_by', $staff->id)->where('status', 'ready')->where('expires_at', '>', $this->clock->now())->first();
        $file = $one === null || $this->rights->still($staff, $one) === null ? null : StoredFile::query()->whereKey($one->file_id)->first();

        return $one === null || $file === null ? throw new NotFoundHttpException : [$one, $file];
    }
}
