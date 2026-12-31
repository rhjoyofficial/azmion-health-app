<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Models\User;
use App\Modules\Admin\Reports\ReadReport;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The reports of the staff (plan-WP-24 decisions 6 to 9). */
final class ReportController
{
    /** Straight to the first report that is theirs. */
    public function index(#[CurrentUser] User $staff, ReadReport $reports): RedirectResponse
    {
        return redirect($reports->all($staff)[0]['url'] ?? throw new NotFoundHttpException);
    }

    public function show(string $report, Request $request, #[CurrentUser] User $staff, ReadReport $reports): Response
    {
        return Inertia::render('admin/reports/show', $reports->page($staff, $report, $request->only(['from', 'to', 'only'])));
    }
}
