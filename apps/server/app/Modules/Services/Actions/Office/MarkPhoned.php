<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Models\User;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Services\Support\OrderMoves;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Our office has phoned about a parcel whose prescription does not count any more (plan-WP-22 decision 6). A second tap changes nothing. */
final class MarkPhoned
{
    public function __construct(private readonly AccessGuard $guard, private readonly OrderMoves $moves, private readonly StillSignedIn $signedIn) {}

    public function handle(User $by, string $orderId): void
    {
        $this->guard->check($by, ServicePermissions::PARTNERS, 'The office phoned about the order.', stepUp: false);
        DB::transaction(function () use ($by, $orderId): void {
            $order = $this->moves->hold($orderId) ?? throw new NotFoundHttpException;
            $this->signedIn->assert($by->id);
            if ($order->call_due_at !== null) {
                $this->moves->change($order, 'phoned', ['call_due_at' => null], 'office_phoned', $by->id);
            }
        }, 3);
    }
}
