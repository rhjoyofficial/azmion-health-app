<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Stops everything one doctor can open, also under another end time (plan-WP-18 decision 41): all on one moment, no PIN. */
final class StopSharesWithDoctor
{
    public function __construct(private readonly ShareGuard $guard, private readonly DoctorShares $shares) {}

    public function handle(User $actor, string $personId, string $doctorId): void
    {
        $this->guard->authorize($actor, $personId);
        $isTheirs = fn (DoctorShare $share): bool => $share->doctorId === strtolower($doctorId);
        if (! array_any([...$this->shares->live($personId), ...$this->shares->ended($personId)], $isTheirs)) {
            throw new NotFoundHttpException;
        }

        DB::transaction(function () use ($actor, $personId, $doctorId): void {
            $this->guard->hold($actor, $personId);
            ShareMoment::take()->shares->endOfDoctor($personId, $doctorId, 'stopped');
        }, 2);
    }
}
