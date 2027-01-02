<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Modules\Foundation\Actions\Fraud\DecideFraudSignal;
use App\Modules\Foundation\Actions\Fraud\ListFraudSignals;
use App\Modules\Foundation\Actions\Fraud\ShowFraudSignal;
use App\Modules\Foundation\Http\Requests\Admin\DecideFraudRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** AD-24, the list of misuse (plan-WP-25, "Pages and routes"). */
final class FraudController
{
    public function index(Request $request, ListFraudSignals $list): Response
    {
        return Inertia::render('admin/fraud/index', $list->handle($request, StaffController::actor($request)));
    }

    public function show(Request $request, string $signal, ShowFraudSignal $show): Response
    {
        return Inertia::render('admin/fraud/show', [...$show->handle(StaffController::actor($request), strtolower($signal)), 'noteMin' => DecideFraudRequest::NOTE_MIN]);
    }

    public function decide(DecideFraudRequest $request, string $signal, DecideFraudSignal $decide): RedirectResponse
    {
        $decide->handle(StaffController::actor($request), strtolower($signal), $request->decision(), (string) $request->validated('note'));

        return StaffController::done('/admin/fraud', 'admin_fraud.toast.decided');
    }
}
