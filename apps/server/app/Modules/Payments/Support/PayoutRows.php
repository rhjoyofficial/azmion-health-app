<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;
use App\Modules\Payments\Models\WithdrawalRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Takes the rows of a payout in one order for everybody: the doctors (DoctorPayees), the requests, the batch, its items, and last the balance.
 * Each row is written without a change: one that is only locked does not stop the later one at REPEATABLE READ.
 */
final class PayoutRows
{
    /**
     * @param  array<array-key, string>  $ids
     * @return Collection<string, WithdrawalRequest> by id, in the order of the ids
     */
    public function lockRequests(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            WithdrawalRequest::query()->whereKey($id)->toBase()->update(['updated_at' => DB::raw('updated_at')]);
        }

        return WithdrawalRequest::query()->whereKey($ids)->orderBy('id')->get()->keyBy('id');
    }

    public function lockRequest(string $id): WithdrawalRequest
    {
        return $this->lockRequests([$id])->get($id) ?? throw new NotFoundHttpException;
    }

    public function lockRun(string $id): PayoutRun
    {
        PayoutRun::query()->whereKey($id)->toBase()->update(['updated_at' => DB::raw('updated_at')]);

        return PayoutRun::query()->find($id) ?? throw new NotFoundHttpException;
    }

    /** The request, the batch and the item, in this order. The batch of an item and its request never change. */
    public function lockItem(string $id): PayoutItem
    {
        $item = PayoutItem::query()->find($id) ?? throw new NotFoundHttpException;
        $this->lockRequest($item->withdrawal_request_id);
        $this->lockRun($item->payout_run_id);
        PayoutItem::query()->whereKey($id)->toBase()->update(['updated_at' => DB::raw('updated_at')]);

        return $item->refresh();
    }
}
