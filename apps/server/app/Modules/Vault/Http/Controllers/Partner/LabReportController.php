<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Controllers\Partner;

use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Vault\Actions\Reports\KeepLabReport;
use App\Modules\Vault\Actions\Reports\WithdrawLabReport;
use App\Modules\Vault\Actions\Uploads\AbandonUpload;
use App\Modules\Vault\Actions\Uploads\AddUploadPage;
use App\Modules\Vault\Actions\Uploads\OpenUpload;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use App\Modules\Vault\Contracts\ReportOrder;
use App\Modules\Vault\Http\Requests\OpenUploadRequest;
use App\Modules\Vault\Http\Requests\ReportPageRequest;
use App\Modules\Vault\Http\Requests\WithdrawReportRequest;
use App\Modules\Vault\Support\UploadProblem;
use App\Modules\Vault\Support\UploadRules;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as EmptyResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A lab adds the report of its order (plan-WP-22 decisions 15 to 17). The address names the order; whose record that is, the order says.
 * It is the path of every upload, drawn again page by page, and the PDF a report came as is never kept: nobody has looked for a virus in it.
 */
final class LabReportController
{
    public function __construct(private readonly PartnerOrderRight $orders) {}

    public function create(Request $request, #[CurrentUser] User $user, SettingsService $settings): Response
    {
        $orderId = self::order($request);
        $order = $this->orders->toShow($user, $orderId) ?? throw new NotFoundHttpException;
        $url = self::address($orderId);

        return AuthPages::render('admin/partner/report', [
            'number' => $order->number,
            'partner' => $order->partnerName,
            'patient' => ['name' => $order->personName, 'age' => $order->personAge],
            'title' => $order->title,
            'rules' => UploadRules::of($settings),
            'openUrl' => "{$url}/report/uploads",
            'saveUrl' => "{$url}/report",
            'backUrl' => $url,
        ]);
    }

    public function open(OpenUploadRequest $request, #[CurrentUser] User $user, OpenUpload $open): JsonResponse
    {
        $order = $this->mayAdd($user, $request);
        $upload = $open->handle($user, $order->personId, $request->pageCount(), false, $request->originalBytes(), $order->id);
        $address = self::address($order->id)."/report/uploads/{$upload->id}";

        return response()->json(['uploadId' => $upload->id, 'pagesUrl' => "{$address}/pages", 'originalUrl' => null, 'abandonUrl' => $address], 201)
            ->header('Cache-Control', 'no-store');
    }

    public function page(ReportPageRequest $request, #[CurrentUser] User $user, AddUploadPage $add): JsonResponse
    {
        $order = $this->mayAdd($user, $request);
        UploadProblem::answer(fn () => $add->handle($user, $order->personId, self::upload($request), $request->pageNo(), $request->picture(), $order->id));

        return response()->json(['page' => $request->pageNo()])->header('Cache-Control', 'no-store');
    }

    public function giveUp(Request $request, #[CurrentUser] User $user, AbandonUpload $abandon): EmptyResponse
    {
        $order = $this->mayAdd($user, $request);
        $abandon->handle($user, $order->personId, self::upload($request), $order->id);

        return response()->noContent();
    }

    public function store(Request $request, #[CurrentUser] User $user, KeepLabReport $keep): RedirectResponse
    {
        $uploadId = $request->validate(['upload_id' => ['bail', 'required', 'string', 'uuid']])['upload_id'];
        $keep->handle($user, self::order($request), strtolower((string) $uploadId));

        return self::back(self::order($request), 'report_added');
    }

    public function withdraw(WithdrawReportRequest $request, #[CurrentUser] User $user, WithdrawLabReport $withdraw): RedirectResponse
    {
        $withdraw->handle($user, self::order($request), strtolower((string) $request->route('item')), $request->reason());

        return self::back(self::order($request), 'report_withdrawn');
    }

    /** Only whose record it is: each step asks again under its locks, in the transaction that writes. */
    private function mayAdd(User $user, Request $request): ReportOrder
    {
        return $this->orders->mayAdd($user, self::order($request)) ?? throw new NotFoundHttpException;
    }

    private static function back(string $orderId, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("partner_desk.toast.{$toast}")]);

        return redirect(self::address($orderId), 303);
    }

    private static function address(string $orderId): string
    {
        return "/admin/partner/orders/{$orderId}";
    }

    private static function order(Request $request): string
    {
        return strtolower((string) $request->route('order'));
    }

    private static function upload(Request $request): string
    {
        return strtolower((string) $request->route('upload'));
    }
}
