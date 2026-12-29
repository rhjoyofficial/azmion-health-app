<?php

declare(strict_types=1);

namespace App\Modules\Booking\Jobs;

use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\DoctorPortal\Support\Interventions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every minute: an offer of a dearer doctor that nobody answered in time is over (plan-WP-19 decision 17). Its time goes back on sale, and
 * the patient hears that they choose another time or get their money back. It comes before ReleaseUnpaidBookingsJob, whose safety net lets
 * a forgotten hold go five minutes after its end.
 */
final class PassOfferLapseJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function handle(Interventions $interventions, AnswerPass $answer): void
    {
        foreach ($interventions->ranOut(self::AT_ONCE) as $offer) {
            try {
                $answer->lapse($offer->id);
            } catch (Throwable $e) {
                // One offer that fails does not keep the times of the others.
                report($e);
            }
        }
    }
}
