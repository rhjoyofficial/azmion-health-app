<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Support\NightRows;
use App\Modules\Payments\Support\NightRuns;
use Throwable;

/**
 * The third part of a night: the refunds on their way, one question after the other (plan-WP-13 decision 42). What the bank says is written
 * down by AskBankAboutRefund, no answer too, and with it the day of the next question. So the net of DueRefundsJob has nothing to ask
 * again until the next night is over.
 */
final class AskRefundsBatch
{
    public const int ROWS = 100;

    private const int NO_NEW_QUESTION_AFTER_SECONDS = 40;

    public function __construct(
        private readonly NightRuns $runs,
        private readonly NightRows $rows,
        private readonly AskBankAboutRefund $ask,
        private readonly CloseNightPart $close,
        private readonly Clock $clock,
    ) {}

    /** @param NightRun $run taken by this batch. Returns whether the next batch may come at once. */
    public function handle(NightRun $run): bool
    {
        $begin = $this->clock->now();
        $ids = $this->rows->refunds($run, self::ROWS);
        $asked = 0;
        foreach ($ids as $id) {
            if ($begin->diffInSeconds($this->clock->now()) >= self::NO_NEW_QUESTION_AFTER_SECONDS) {
                break;
            }
            $asked++;
            try {
                $this->ask->handle($id);
            } catch (Throwable $e) {
                // One that fails does not keep the night from the others.
                report($e);
            }
            if (! $this->runs->write($run, ['last_id' => $id, 'asked' => $run->asked + 1])) {
                return false;
            }
        }
        $isEnd = $asked === count($ids) && $asked < self::ROWS;

        return $isEnd ? $this->close->handle($run) && $this->runs->isAnyOpen() : $this->runs->write($run, ['busy_until' => null]);
    }
}
