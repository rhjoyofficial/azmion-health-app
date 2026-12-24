<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Models\DoctorFeeOffer;
use Illuminate\Support\Facades\DB;

/**
 * The open fee offer of an application that is being rejected ends with it, in the same transaction (plan-WP-11
 * decision 30). Called by the rejection and by nothing else; every other end of an offer is an answer of one side.
 */
final class CloseOpenOffer
{
    public const string REASON = 'application rejected';

    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @return bool false when no offer was open (an answer that came first stands) */
    public function handle(string $doctorId, User $reviewer): bool
    {
        return DB::transaction(function () use ($doctorId, $reviewer): bool {
            $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
            // The partial unique index allows one open offer per doctor.
            $rows = DB::select(
                "UPDATE doctor_fee_offers SET status = 'withdrawn', answered_by = ?, answered_at = ?, answer_reason = ?, updated_at = ?
                  WHERE doctor_id = ? AND status = 'open' RETURNING id",
                [$reviewer->id, $now, self::REASON, $now, $doctorId],
            );
            if ($rows === []) {
                return false;
            }

            $offer = DoctorFeeOffer::query()->whereKey($rows[0]->id)->sole();
            $this->audit->audit('fee_offer.withdrawn', $offer, ['status' => 'open'],
                ['status' => 'withdrawn', 'fee_taka' => $offer->fee_taka, 'mode' => $offer->mode], self::REASON);

            return true;
        });
    }
}
