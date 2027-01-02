<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Modules\Foundation\Actions\SeeServiceAlarm;
use App\Modules\Foundation\Actions\ShowSystem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AD-59, our services and the backups (plan-WP-26 part 26g). Nothing can be started, stopped or restored from here. */
final class SystemController
{
    public function index(Request $request, ShowSystem $show): Response
    {
        return Inertia::render('admin/system/index', $show->handle($request));
    }

    public function seen(Request $request, string $alarm, SeeServiceAlarm $see): RedirectResponse
    {
        $see->handle(StaffController::actor($request), strtolower($alarm));
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_system.toast.seen')]);

        return new RedirectResponse(PublicUrl::to('/admin/system'), 303);
    }
}
