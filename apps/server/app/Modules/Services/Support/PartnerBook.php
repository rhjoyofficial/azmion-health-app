<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Payments\Contracts\PartnerShares;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The row of a partner under its lock, and what the Payments module asks about its share. */
final class PartnerBook implements PartnerShares
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The one lock of a partner: whoever orders there, changes it or ends it writes this row, without a change. An order that is placed
     * and an end that is pressed at the same moment therefore see each other at both isolation levels.
     */
    public function lock(string $partnerId): Partner
    {
        if (! Str::isUuid($partnerId) || DB::update('UPDATE partners SET status = status WHERE id = ?', [$partnerId]) === 0) {
            throw new NotFoundHttpException;
        }

        return Partner::query()->findOrFail($partnerId);
    }

    /** @throws ServiceProblem partner_ended (409) */
    public function lockLiving(string $partnerId): Partner
    {
        $partner = $this->lock($partnerId);

        return $partner->status === 'ended' ? throw new ServiceProblem('partner_ended') : $partner;
    }

    public function hold(string $partnerId): ?array
    {
        try {
            return ['shareBp' => $this->lock($partnerId)->commission_bp];
        } catch (NotFoundHttpException) {
            return null;
        }
    }

    public function loginsOf(array $partnerIds): array
    {
        $logins = [];
        foreach (PartnerUser::query()->whereIn('partner_id', $partnerIds)->orderBy('id')->get(['partner_id', 'user_id']) as $row) {
            $logins[$row->partner_id][] = $row->user_id;
        }

        return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $logins);
    }

    public function names(array $partnerIds): array
    {
        return Partner::query()->whereKey($partnerIds)->pluck('name', 'id')->all();
    }

    public function put(string $partnerId, ?int $shareBp): void
    {
        $partner = Partner::query()->findOrFail($partnerId);
        $before = $partner->commission_bp;
        $partner->forceFill(['commission_bp' => $shareBp])->save();
        $this->audit->audit('partner.share_changed', $partner, ['commission_bp' => $before], ['commission_bp' => $shareBp]);
    }
}
