<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Http\Support\FinanceRows;
use App\Modules\Payments\Http\Support\LeftShareRows;
use App\Modules\Payments\Http\Support\WaitingRows;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\RefundQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The page of refunds: what waits for somebody first, then all of them, newest first, by cursor. */
final readonly class ListRefunds
{
    private const int AT_ONCE = WaitingRows::AT_ONCE;

    public function __construct(private FinanceRows $rows, private WaitingRows $waiting, private RefundQueue $queue, private LeftShareRows $left) {}

    /**
     * @return array<string, mixed> FinanceRefundsPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): array
    {
        $stuck = $this->queue->stuck()->orderBy('id')->limit(self::AT_ONCE + 1)->get();
        $requests = RefundRequest::query()->with('checkout')->where('status', 'open')->orderBy('created_at')->orderBy('id')->limit(self::AT_ONCE + 1)->get();
        $page = ListQuery::from($request)->filters([
            'status' => static fn (Builder $query, string $status) => $query->where('status', RefundStatus::tryFrom($status)->value ?? throw InvalidListQuery::filter('status', 'Not a state of a refund.')),
        ])->defaultSort('-id')->cursor(Refund::query());

        return [
            'waiting' => $this->waiting->list($viewer),
            'stuck' => ['rows' => $this->rows->refunds($viewer, $stuck->take(self::AT_ONCE)), 'hasMore' => $stuck->count() > self::AT_ONCE],
            'requests' => ['rows' => FinanceRows::requests($requests->take(self::AT_ONCE)), 'hasMore' => $requests->count() > self::AT_ONCE],
            'leftShares' => $this->left->of($viewer),
            'request' => $this->rows->openRequest($viewer, self::opened($request)),
            'refunds' => ['data' => $this->rows->refunds($viewer, $page->data), 'meta' => $page->meta],
        ];
    }

    private static function opened(Request $request): ?RefundRequest
    {
        $id = $request->query('request');

        return is_string($id) && Str::isUuid($id) ? RefundRequest::query()->with('checkout')->find(strtolower($id)) : null;
    }
}
