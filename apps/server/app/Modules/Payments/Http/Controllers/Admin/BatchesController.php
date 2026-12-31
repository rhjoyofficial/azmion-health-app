<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Sheets\SheetWriter;
use App\Core\Ui\Words;
use App\Modules\Payments\Actions\Payouts\ApproveBatch;
use App\Modules\Payments\Actions\Payouts\BankList;
use App\Modules\Payments\Actions\Payouts\CancelBatch;
use App\Modules\Payments\Actions\Payouts\ItemFailed;
use App\Modules\Payments\Actions\Payouts\MakeBatch;
use App\Modules\Payments\Actions\Payouts\PayItem;
use App\Modules\Payments\Actions\Payouts\ReadItemAccount;
use App\Modules\Payments\Http\Requests\MakeBatchRequest;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Requests\PaidItemRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use App\Modules\Payments\Http\Support\PayoutPages;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The batches for the bank: one makes it, another one approves it, and then each line is marked as the bank did it. */
final class BatchesController
{
    public function index(Request $request): Response
    {
        $page = ListQuery::from($request)->defaultSort('-id')->cursor(PayoutRun::query()->withCount('items'))->through(PayoutPages::batch(...));

        return Inertia::render('admin/money/batches', ['batches' => ['data' => $page->data, 'meta' => $page->meta]]);
    }

    public function show(Request $request, string $run, PayoutPages $pages): Response
    {
        return Inertia::render('admin/money/batch', $pages->whole(MoneyToast::staff($request), PayoutRun::query()->findOrFail(strtolower($run))));
    }

    /** To the new batch: there the next person approves it. */
    public function store(MakeBatchRequest $request, MakeBatch $make): RedirectResponse
    {
        $run = $make->handle(MoneyToast::staff($request), $request->ids(), $request->day());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('money_office.toast.batch_made')]);

        return redirect()->to(PublicUrl::to(MoneyAddress::batch($run->id)), 303);
    }

    public function approve(Request $request, string $run, ApproveBatch $approve): RedirectResponse
    {
        $approve->handle(MoneyToast::staff($request), strtolower($run));

        return self::back('batch_approved', $run);
    }

    public function cancel(Request $request, string $run, CancelBatch $cancel): RedirectResponse
    {
        $cancel->handle(MoneyToast::staff($request), strtolower($run));

        return self::back('batch_cancelled', $run);
    }

    public function paid(PaidItemRequest $request, string $run, string $item, PayItem $pay): RedirectResponse
    {
        $pay->handle(MoneyToast::staff($request), self::item($run, $item), $request->reference());

        return self::back('item_paid', $run);
    }

    /** JSON and never kept: the number stands on the screen of whoever asked, and nowhere else. */
    public function account(Request $request, string $run, string $item, ReadItemAccount $read): JsonResponse
    {
        return new JsonResponse($read->handle(MoneyToast::staff($request), self::item($run, $item)), headers: ['Cache-Control' => 'no-store, private']);
    }

    /**
     * JSON as well: the file stands in the answer and in no folder of ours.
     *
     * @param  key-of<SheetWriter::MIME>  $format
     */
    public function bankList(Request $request, string $run, string $format, BankList $list): JsonResponse
    {
        return new JsonResponse($list->handle(MoneyToast::staff($request), strtolower($run), $format), headers: ['Cache-Control' => 'no-store, private']);
    }

    public function failed(MoneyNoteRequest $request, string $run, string $item, ItemFailed $failed): RedirectResponse
    {
        $failed->ask(MoneyToast::staff($request), self::item($run, $item), ItemFailed::FAILED, $request->note());

        return self::back('waits', $run);
    }

    public function returned(MoneyNoteRequest $request, string $run, string $item, ItemFailed $failed): RedirectResponse
    {
        $failed->ask(MoneyToast::staff($request), self::item($run, $item), ItemFailed::RETURNED, $request->note());

        return self::back('waits', $run);
    }

    /** @throws NotFoundHttpException an item of another batch */
    private static function item(string $run, string $item): string
    {
        $id = PayoutItem::query()->whereKey(strtolower($item))->where('payout_run_id', strtolower($run))->value('id');

        return is_string($id) ? $id : throw new NotFoundHttpException;
    }

    private static function back(string $what, string $run): RedirectResponse
    {
        return MoneyToast::back($what, MoneyAddress::batch(strtolower($run)));
    }
}
