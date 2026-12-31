<?php

declare(strict_types=1);

namespace App\Modules\Perks\Support;

use App\Modules\Payments\Contracts\ConsultFinal;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The row that waits (plan-WP-14 decision 6). Only a basket that was paid with money gets one: nobody earns by a consult that was free. The
 * booking is asked and not the earning of the doctor, because a consult of the duty hours has none.
 */
final readonly class ConsultCredits implements ConsultFinal
{
    public function __construct(private ConcurrencyErrorDetector $errors) {}

    public function credit(string $bookingId): void
    {
        try {
            // A transaction in that of the caller is a savepoint: what fails here is undone alone. Both days are written by the database.
            DB::transaction(static fn () => DB::insert(<<<'SQL'
                INSERT INTO perk_credits (checkout_id, user_id, consult_ended_at, ready_at)
                SELECT k.id, k.payer_user_id, now(), now() FROM checkouts k
                WHERE k.purpose_type = 'booking' AND k.purpose_id = ? AND k.status IN ('paid','partially_refunded') AND k.money_paid_taka > 0
                ON CONFLICT (checkout_id) DO NOTHING
                SQL, [$bookingId]));
        } catch (Throwable $e) {
            if ($this->errors->causedByConcurrencyError($e)) {
                throw $e;
            }
            report($e);
        }
    }
}
