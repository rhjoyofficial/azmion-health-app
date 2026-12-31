<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\ClosePartnerLogin;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\ServicePermissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Takes a login off its partner (plan-WP-22 decision 13): signed out everywhere at once, and the next request opens no order. */
final class RemovePartnerUser
{
    public function __construct(
        private readonly PartnerBook $partners,
        private readonly AccessGuard $guard,
        private readonly ClosePartnerLogin $close,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $by, string $partnerId, string $userId, string $reason): void
    {
        $reason = $this->guard->check($by, ServicePermissions::PARTNERS, $reason);
        DB::transaction(function () use ($by, $partnerId, $userId, $reason): void {
            $partner = $this->partners->lock($partnerId);
            $row = PartnerUser::query()->where('partner_id', $partner->id)->where('user_id', $userId)->whereNull('revoked_at')->first() ?? throw new NotFoundHttpException;
            $this->remove($by, $row, $reason);
        }, 3);
    }

    /** One login, inside the transaction that holds the partner. */
    public function remove(User $by, PartnerUser $row, string $reason): void
    {
        $now = $this->clock->now();
        // The login first: the end of this row ends the role as well, and nobody would write down who took it.
        $this->close->handle($by, User::query()->findOrFail($row->user_id), $row->partner_id, $reason);
        $row->forceFill(['revoked_at' => $now])->save();
        $this->audit->audit('partner_user.removed', $row, ['revoked_at' => null], ['revoked_at' => $now], $reason);
    }
}
