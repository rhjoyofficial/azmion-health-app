<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\ServicePermissions;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Support\Facades\DB;

/**
 * A pause, the way back, and the end of a partner (plan-WP-22 decision 13). Paused: no new order, the open ones go on. The end is refused
 * while an order is open, takes every login off the partner and is for good; who comes back is written down anew.
 * Each of them carries the version of the page it was pressed on: whoever looked at an old page is refused.
 */
final class SetPartnerStatus
{
    /** An order that waits for its payment is open too: it could be paid a moment later. */
    public const array OPEN = ['requested', 'accepted', 'scheduled', 'in_progress'];

    public function __construct(
        private readonly PartnerBook $partners,
        private readonly AccessGuard $guard,
        private readonly RemovePartnerUser $logins,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws StaleWrite
     * @throws ServiceProblem partner_ended (409)
     */
    public function pause(User $by, string $partnerId, string $reason, ?string $version): void
    {
        $this->change($by, $partnerId, 'paused', $reason, $version);
    }

    /**
     * @throws StaleWrite
     * @throws ServiceProblem partner_ended (409)
     */
    public function resume(User $by, string $partnerId, string $reason, ?string $version): void
    {
        $this->change($by, $partnerId, 'active', $reason, $version);
    }

    /**
     * @throws StaleWrite
     * @throws ServiceProblem partner_ended, orders_open (409)
     */
    public function end(User $by, string $partnerId, string $reason, ?string $version): void
    {
        $reason = $this->guard->check($by, ServicePermissions::PARTNERS, $reason);
        DB::transaction(function () use ($by, $partnerId, $reason, $version): void {
            $partner = $this->partners->lockLiving($partnerId);
            ETag::check('partners', $partner->id, $version);
            $open = ServiceOrder::query()->where('partner_id', $partner->id)->whereIn('status', self::OPEN)->count();
            if ($open > 0) {
                throw new ServiceProblem('orders_open', facts: ['open' => $open]);
            }
            foreach ($partner->users()->whereNull('revoked_at')->orderBy('user_id')->get() as $login) {
                $this->logins->remove($by, $login, $reason);
            }
            $this->write($partner, 'ended', $reason);
        }, 3);
    }

    private function change(User $by, string $partnerId, string $status, string $reason, ?string $version): void
    {
        $reason = $this->guard->check($by, ServicePermissions::PARTNERS, $reason, stepUp: false);
        DB::transaction(function () use ($partnerId, $status, $reason, $version): void {
            $partner = $this->partners->lockLiving($partnerId);
            // A second tap changes nothing and writes nothing.
            if ($partner->status !== $status) {
                ETag::check('partners', $partner->id, $version);
                $this->write($partner, $status, $reason);
            }
        }, 3);
    }

    private function write(Partner $partner, string $status, string $reason): void
    {
        $before = $partner->status;
        $partner->forceFill(['status' => $status])->save();
        ETag::touch('partners', $partner->id);
        $this->audit->audit("partner.{$status}", $partner, ['status' => $before], ['status' => $status], $reason);
    }
}
