<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Bank;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\NightRun;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\NightRows;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One batch of a night (plan-WP-13 decision 42): the next rows behind the kept place, one question after the other, and no new one after
 * 40 seconds. The bank is asked while no row is held; then place, differences and mark are written together, or none of them.
 *
 * Three questions in a row without an answer end the batch: the bank is away, and the place stays before them. If the same rows stop it a
 * second time, it goes on behind them, and they count as not asked. A paid one comes again the next night by itself (compared_at).
 */
final class CompareBatch
{
    private const int ROWS = 100;

    private const int NO_NEW_QUESTION_AFTER_SECONDS = 40;

    private const int SILENCES = 3;

    public function __construct(
        private readonly NightRuns $runs,
        private readonly NightRows $rows,
        private readonly GatewayBinding $gateways,
        private readonly ComparePayment $compare,
        private readonly CloseNightPart $close,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @param NightRun $run taken by this batch. Returns whether the next batch may come at once. */
    public function handle(NightRun $run): bool
    {
        $begin = $this->clock->now();
        $most = min(self::ROWS, $this->settings->int('payments.nightly_check_limit') - $this->runs->used($run));
        if ($most <= 0) {
            return $this->close->handle($run, $this->rows->count($run)) && $this->runs->isAnyOpen();
        }

        $ids = $this->rows->next($run, $most);
        $asked = 0;
        $hasMoved = false;
        $silent = [];
        foreach ($ids as $id) {
            if ($begin->diffInSeconds($this->clock->now()) >= self::NO_NEW_QUESTION_AFTER_SECONDS) {
                break;
            }
            $asked++;
            $isAnswered = $this->ask($run, $id, count($silent));
            if ($isAnswered === null) {
                return false;
            }
            if ($isAnswered) {
                $silent = [];
                $hasMoved = true;
            } else {
                $silent[] = $id;
            }
            if (count($silent) === self::SILENCES) {
                if (! $this->passOver($run, $silent)) {
                    return false;
                }
                $silent = [];
                $hasMoved = true;
            }
        }

        $isEnd = $asked === count($ids) && count($ids) < $most;
        if ($silent !== [] && ($isEnd || ! $hasMoved) && ! $this->passOver($run, $silent)) {
            return false;
        }

        return $isEnd ? $this->close->handle($run) && $this->runs->isAnyOpen() : $this->runs->write($run, ['busy_until' => null]);
    }

    /**
     * @param  int  $silent  so many before this one gave no answer; with this answer they are passed over
     * @return bool|null null: another batch has the night now
     */
    private function ask(NightRun $run, string $paymentId, int $silent): ?bool
    {
        $payment = Payment::query()->findOrFail($paymentId);
        try {
            // By our number only: one question of 15 seconds at most. A validation would be a second one.
            $tries = $this->gateways->for($payment->gateway)->ask($payment->tran_id);
        } catch (GatewayFailed $e) {
            Log::warning('payments.no_answer', ['payment_id' => $payment->id, 'reason' => $e->why]);

            return false;
        }

        return DB::transaction(function () use ($run, $payment, $tries, $silent): ?bool {
            if (! $this->runs->write($run, ['last_id' => $payment->id, 'asked' => $run->asked + 1, 'not_asked' => $run->not_asked + $silent])) {
                return null;
            }
            try {
                DB::transaction(fn () => $this->compare->handle($payment, $tries));
            } catch (Throwable $e) {
                // One that cannot be written down does not keep the night from the others.
                report($e);
            }

            return true;
        });
    }

    /**
     * The first time they stop the batch, the place stays before them and the night waits for the sweep. The second time it goes on.
     *
     * @param  non-empty-list<string>  $silent
     */
    private function passOver(NightRun $run, array $silent): bool
    {
        if ($run->stopped_at_id !== $silent[0]) {
            $this->runs->write($run, ['stopped_at_id' => $silent[0], 'busy_until' => null]);

            return false;
        }

        return $this->runs->write($run, ['last_id' => $silent[count($silent) - 1], 'not_asked' => $run->not_asked + count($silent), 'stopped_at_id' => null]);
    }
}
