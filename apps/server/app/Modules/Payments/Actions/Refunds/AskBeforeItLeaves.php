<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Modules\Payments\Enums\EarlierSays;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\EarlierNumbers;
use App\Modules\Payments\Support\PaymentProblem;

/**
 * The one question before the money of a refund leaves, whatever way it takes: to the bank again, or into the wallet. Did an earlier number of
 * it arrive, or may it still? Called before a transaction opens, so no row is held while the bank is asked. The caller looks at its row
 * again under the lock.
 */
final class AskBeforeItLeaves
{
    public function __construct(private readonly EarlierNumbers $earlier, private readonly RecordRefundAnswer $record) {}

    /** Only `Nothing` lets it go. Everything else is written down here. */
    public function look(Refund $refund): EarlierSays
    {
        $answer = $this->earlier->ask($refund);
        match ($answer->says) {
            EarlierSays::Arrived => $this->record->arrivedEarlier($refund->id, (string) $answer->bankRef),
            EarlierSays::OnItsWay, EarlierSays::Unknown => $this->record->waitsForEarlier($refund->id, $answer->numbers),
            EarlierSays::Nothing => null,
        };

        return $answer->says;
    }

    /**
     * For a press of a button.
     *
     * @throws PaymentProblem bank_says_arrived, bank_still_working, bank_gives_no_answer, bank_checks_refund (409)
     */
    public function orRefuse(Refund $refund, bool $isPayer = false): void
    {
        $says = $this->look($refund);
        $problem = match (true) {
            $says === EarlierSays::Nothing => null,
            $says === EarlierSays::Arrived => 'bank_says_arrived',
            $isPayer => 'bank_checks_refund',
            $says === EarlierSays::OnItsWay => 'bank_still_working',
            default => 'bank_gives_no_answer',
        };
        if ($problem !== null) {
            throw new PaymentProblem($problem);
        }
    }
}
