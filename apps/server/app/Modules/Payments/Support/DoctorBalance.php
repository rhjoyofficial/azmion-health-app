<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Ledger\OwnerBalances;

/** What stands in the books for one doctor: waiting (2100), ready to withdraw (2110), agreed and on its way (2120). */
final readonly class DoctorBalance
{
    public const string WAITING = '2100-doctor-payable-pending';

    public const string READY = '2110-doctor-payable-available';

    public const string IN_PAYOUT = '2120-doctor-payable-in-payout';

    public function __construct(private OwnerBalances $balances) {}

    public function waiting(string $doctorId): int
    {
        return $this->balances->of(self::WAITING, $doctorId);
    }

    /** Below zero: a refund came after the share was withdrawn. The next shares fill it. */
    public function ready(string $doctorId): int
    {
        return $this->balances->of(self::READY, $doctorId);
    }

    /**
     * @param  list<string>  $doctorIds
     * @return array<string, int> by doctor; one without an account in the books is missing
     */
    public function readyOf(array $doctorIds): array
    {
        return $this->balances->ofMany(self::READY, $doctorIds);
    }

    /**
     * @param  list<string>  $doctorIds
     * @return array<string, int> by doctor; one without an account in the books is missing
     */
    public function waitingOf(array $doctorIds): array
    {
        return $this->balances->ofMany(self::WAITING, $doctorIds);
    }

    public function inPayout(string $doctorId): int
    {
        return $this->balances->of(self::IN_PAYOUT, $doctorId);
    }

    /** Last in the lock order: nobody takes from it or adds to it until this transaction ends. */
    public function holdReady(string $doctorId): int
    {
        return $this->balances->hold(self::READY, $doctorId);
    }
}
