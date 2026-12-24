<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Modules\Accounts\Models\DataRightsRequest;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Marks the request whose job gave up after three tries, and tells staff (plan-WP-08 decision 51, `failed`). It asks for the
 * locks of a deletion first. When those are what failed, it is reported and only the row of the request is locked: a stop
 * writes nothing else, and a request that nobody hears of is worse than one marked beside the other locks.
 */
final class FailedDeletion
{
    public function __construct(private readonly DeletionLocks $locks, private readonly DeletionStops $stops) {}

    public function mark(string $requestId): void
    {
        try {
            $this->locks->transaction(function () use ($requestId): void {
                $this->fail($this->locks->take($requestId));
            });
        } catch (Throwable $again) {
            report($again);
            DB::transaction(function () use ($requestId): void {
                $this->fail(DataRightsRequest::query()->whereKey($requestId)->where('type', 'deletion')->where('status', 'switched_off')->lockForUpdate()->first());
            }, 2);
        }
    }

    private function fail(?DataRightsRequest $request): void
    {
        if ($request !== null && $request->stopped_at === null) {
            $this->stops->fail($request);
        }
    }
}
