<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayee;
use App\Modules\Payments\Models\PayoutHold;

/**
 * May money go to this doctor now? (plan-WP-13 decisions 39 and 40) Asked when a batch is made and again when it is approved, with the row of the
 * doctor held. Whoever makes or approves is never the one who gets the money, nor of their family.
 */
final readonly class PayoutChecks
{
    public function __construct(private DoctorBalance $balance, private TwoPeople $people, private SettingsService $settings, private Clock $clock) {}

    /** @throws PaymentProblem own_money, payout_no_account, payout_on_hold, payout_account_new, payout_below_zero (409), with the doctor's name */
    public function assertMayPay(User $by, DoctorPayee $doctor): void
    {
        $this->people->assertNotOwn($by, $doctor->userId);
        $problem = $this->problem($doctor, $this->balance->holdReady($doctor->doctorId));
        if ($problem !== null) {
            throw new PaymentProblem($problem, facts: ['doctor' => $doctor->name]);
        }
    }

    /**
     * @param  bool|null  $isStopped  null: it is asked here; a page that has asked for all its rows says it
     * @param  int|null  $waitHours  the same for waitHours()
     * @return string|null a word of `payment_errors`; null: nothing stands in the way
     */
    public function problem(DoctorPayee $doctor, int $readyTaka, ?bool $isStopped = null, ?int $waitHours = null): ?string
    {
        return match (true) {
            $doctor->account === null => 'payout_no_account',
            $isStopped ?? PayoutHold::query()->where('doctor_id', $doctor->doctorId)->whereNull('lifted_at')->exists() => 'payout_on_hold',
            $this->isNew($doctor, $waitHours ?? $this->waitHours()) => 'payout_account_new',
            // A refund took more than was left since this withdrawal was agreed: first it is filled again.
            $readyTaka < 0 => 'payout_below_zero',
            default => null,
        };
    }

    /** So long no money goes to a new account. */
    public function waitHours(): int
    {
        return $this->settings->int('payouts.bank_change_cooloff_hours');
    }

    private function isNew(DoctorPayee $doctor, int $waitHours): bool
    {
        return $doctor->accountChangedAt !== null
            && $doctor->accountChangedAt->addHours($waitHours)->greaterThan($this->clock->now());
    }
}
