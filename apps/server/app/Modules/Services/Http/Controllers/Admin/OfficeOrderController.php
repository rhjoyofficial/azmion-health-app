<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Admin;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\Support\AuthPages;
use App\Modules\Services\Actions\Office\MarkPhoned;
use App\Modules\Services\Actions\Office\StopOrder;
use App\Modules\Services\Http\Requests\OfficeWithdrawRequest;
use App\Modules\Services\Http\Requests\StopOrderRequest;
use App\Modules\Services\Http\Support\OfficeOrderPages;
use App\Modules\Services\Http\Support\OwedPage;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The orders at partners in the hands of the office (AD-49), and what we owe the partners. Finance sees the money and nothing else. */
final class OfficeOrderController
{
    public function index(Request $request, #[CurrentUser] User $user, OfficeOrderPages $pages): Response
    {
        return AuthPages::render('admin/service-orders/index', $pages->list($user, $request));
    }

    public function show(string $order, #[CurrentUser] User $user, OfficeOrderPages $pages): Response
    {
        return AuthPages::render('admin/service-orders/show', $pages->show($user, $order));
    }

    public function owed(Request $request, #[CurrentUser] User $user, OwedPage $page): Response
    {
        return AuthPages::render('admin/service-orders/owed', $page->props($user, $request));
    }

    public function stop(StopOrderRequest $request, string $order, #[CurrentUser] User $user, StopOrder $stop): RedirectResponse
    {
        $stop->handle($user, $order, $request->reason());

        return self::back($order, 'stopped');
    }

    public function withdraw(OfficeWithdrawRequest $request, string $order, string $item, #[CurrentUser] User $user, WithdrawLabReport $withdraw): RedirectResponse
    {
        $withdraw->handle($user, $order, $item, $request->reason());

        return self::back($order, 'withdrawn');
    }

    /** Somebody of ours has phoned about a parcel whose prescription does not count any more. */
    public function handled(string $order, #[CurrentUser] User $user, MarkPhoned $phoned): RedirectResponse
    {
        $phoned->handle($user, $order);

        return self::back($order, 'handled');
    }

    /** The number is only ever in this answer, never in the props of the page. */
    public function phone(string $order, OfficeOrderPages $pages): JsonResponse
    {
        return new JsonResponse(['data' => $pages->phone($order)], headers: ['Cache-Control' => 'no-store, private']);
    }

    private static function back(string $order, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("office_orders.toast.{$toast}")]);

        return redirect(OfficeOrderPages::LIST."/{$order}", 303);
    }
}
