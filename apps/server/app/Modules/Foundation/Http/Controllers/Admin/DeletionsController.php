<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Modules\Foundation\Actions\ReleaseRetentionRun;
use App\Modules\Foundation\Actions\ShowDeletions;
use App\Modules\Foundation\Http\Requests\Admin\ReleaseRunRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AD-58, the deletions of the night (plan-WP-25, "Pages and routes"): the list, and the release of a run the brake stopped. */
final class DeletionsController
{
    private const string PAGE = '/admin/deletions';

    public function index(Request $request, ShowDeletions $show): Response
    {
        return Inertia::render('admin/deletions/index', [...$show->handle($request), 'reasonMin' => ReleaseRunRequest::REASON_MIN]);
    }

    public function release(ReleaseRunRequest $request, string $run, ReleaseRetentionRun $release): RedirectResponse
    {
        $release->handle(StaffController::actor($request), strtolower($run), (string) $request->validated('reason'));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_deletions.toast.released')]);

        return new RedirectResponse(PublicUrl::to(self::PAGE), 303);
    }
}
