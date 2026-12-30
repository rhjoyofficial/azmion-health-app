<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Database\Eloquent\Collection;

/** What a booking stands at: paid, given back, still owed, and the doctor's part of it. Read under the locks by ConsultMoneyReader. */
final readonly class ConsultMoney
{
    /**
     * @param  int  $priceTaka  of now, our charge included
     * @param  list<PaidBasket>  $baskets
     * @param  Collection<string, PatientDue>  $dues  the open ones of this booking, oldest first
     * @param  DoctorEarning|null  $earning  null: the doctor is paid by the hour
     * @param  int  $chargeTaka  our charge in the price; it was paid with the booking, and no pass changes it
     */
    public function __construct(
        public int $priceTaka,
        public bool $passThrough,
        public array $baskets,
        public Collection $dues,
        public ?DoctorEarning $earning,
        public int $chargeTaka = 0,
    ) {}

    /** Paid for it over all baskets, without what went back. */
    public function paidNetTaka(): int
    {
        return array_sum(array_column($this->baskets, 'roomTaka'));
    }

    public function owedTaka(): int
    {
        return (int) $this->dues->sum('owed_taka');
    }

    /** What leaves us when $backTaka go back: an open due is closed first (decision 27). */
    public function leavingTaka(int $backTaka): int
    {
        return max(0, $backTaka - $this->owedTaka());
    }

    /** The share of the doctor without what was taken back. */
    public function shareLeftTaka(): int
    {
        return $this->earning === null ? 0 : $this->earning->share_taka - $this->earning->clawed_back_taka;
    }

    /** What this booking still leaves to us; more than that is goodwill ("our line", decision 17). */
    public function leftToUsTaka(): int
    {
        return max(0, $this->paidNetTaka() + $this->owedTaka() - $this->shareLeftTaka());
    }

    public function share(): ConsultShare
    {
        return $this->earning === null ? ConsultShare::none()
            : new ConsultShare($this->earning->doctor_id, $this->earning->share_taka, $this->passThrough, $this->earning->released_at !== null);
    }
}
