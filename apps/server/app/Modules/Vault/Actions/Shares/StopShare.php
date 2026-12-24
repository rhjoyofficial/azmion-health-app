<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Stops one share at once (plan-WP-18 decision 41). It asks for no PIN and no cool-off: a stop is always one tap. What is stopped
 * is the paper for that doctor, not the id alone: an extension gave the share a new id, and a page that is older than it still
 * sends the old one. Whoever presses "stop" can be sure that it is over. A second tap does no harm.
 */
final class StopShare
{
    public function __construct(private readonly ShareGuard $guard, private readonly DoctorShares $shares) {}

    public function handle(User $actor, string $personId, string $shareId): void
    {
        $this->guard->authorize($actor, $personId);

        DB::transaction(function () use ($actor, $personId, $shareId): void {
            // An extension holds the person too: what is live is read when it is over.
            $this->guard->hold($actor, $personId);
            $this->shares->endStanding($personId, $shareId, 'stopped') ?? throw new NotFoundHttpException;
        }, 2);
    }
}
