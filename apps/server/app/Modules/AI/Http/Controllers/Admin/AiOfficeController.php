<?php

declare(strict_types=1);

namespace App\Modules\AI\Http\Controllers\Admin;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\AI\Actions\ShowAiOffice;
use App\Modules\AI\Actions\TryTheAi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AD-31, the page "AI" of the office (plan-WP-20, "Routes"). */
final class AiOfficeController
{
    public function show(Request $request, ShowAiOffice $show): Response
    {
        $user = $request->user();
        $month = $request->query('month');

        return Inertia::render('admin/ai/index', $show->handle($user instanceof User ? $user : abort(401), is_string($month) ? $month : null));
    }

    public function try(TryTheAi $try): RedirectResponse
    {
        $job = $try->handle();
        $isAsked = in_array($job->status, ['queued', 'running', 'succeeded'], true);
        Inertia::flash('toast', ['type' => $isAsked ? 'success' : 'error', 'message' => Words::get($isAsked ? 'admin_ai.toast.asked' : 'admin_ai.toast.not_asked')]);

        return new RedirectResponse('/admin/ai', 303);
    }
}
