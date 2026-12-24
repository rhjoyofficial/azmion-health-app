<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Stops one share at once (plan-WP-18 decision 41). It asks for no PIN and no cool-off: a stop is always one tap. What is stopped
 * is the paper for that doctor, not the id alone: an extension that came in between gave the share a new id.
 */
final class StopShare
{
    public function __construct(private readonly ShareGuard $guard, private readonly DoctorShares $shares) {}

    public function handle(User $actor, string $personId, string $shareId): void
    {
        $this->guard->authorize($actor, $personId);
        $isAsked = fn (DoctorShare $share): bool => $share->id === strtolower($shareId);
        $asked = array_find($this->shares->live($personId), $isAsked);
        if ($asked === null) {
            // A second tap on a share that is over does no harm.
            array_any($this->shares->ended($personId), $isAsked) || throw new NotFoundHttpException;

            return;
        }

        DB::transaction(function () use ($actor, $personId, $asked): void {
            $this->guard->hold($actor, $personId);
            foreach ($this->shares->live($personId) as $share) {
                if ($share->doctorId === $asked->doctorId && $share->scope === $asked->scope && $share->itemId === $asked->itemId) {
                    $this->shares->endOne($personId, $share->id, 'stopped');
                }
            }
        }, 2);
    }
}
