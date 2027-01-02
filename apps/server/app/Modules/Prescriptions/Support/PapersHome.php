<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Audit\AccessLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\Prescriptions\Http\Support\PatientPage;
use Carbon\CarbonImmutable;

/**
 * The next visit a doctor asked for, and the way to the prescriptions, on the home page (PA-15, FR-RX-11, WP-26). The visit is shown from
 * `reminders.medicine_end_notice_days` before its day until as many days after it, and no longer than until a consult with that doctor is booked.
 */
final readonly class PapersHome implements HomePart
{
    /** More visits than this are never due in one week; the first that is not booked is shown. */
    private const int MOST = 3;

    public function __construct(
        private PersonGuard $guard,
        private PatientPapers $papers,
        private UpcomingBookings $bookings,
        private SettingsService $settings,
        private AccessLogger $accessLog,
        private Clock $clock,
    ) {}

    public function for(HomeAsk $ask): array
    {
        return [
            self::WAITS => fn (): array => $this->waits($ask),
            self::WAYS => fn (): array => $ask->viewer->can(RxPermissions::READ) && $this->guard->basisOf($ask->viewer, $ask->personId, Scope::Prescriptions) !== null
                ? ['prescriptions' => "/app/people/{$ask->personId}/prescriptions"] : [],
        ];
    }

    /** @return list<HomeLine> */
    private function waits(HomeAsk $ask): array
    {
        $basis = $this->guard->basisOf($ask->viewer, $ask->personId, Scope::Prescriptions);
        // Who may book from the paper (PatientPage), and nobody else, is reminded to.
        if ($basis === null || ! PatientPapers::isOwnSide($basis) || ! $ask->viewer->can(RxPermissions::READ)) {
            return [];
        }
        $days = $this->settings->int('reminders.medicine_end_notice_days');
        $now = $this->clock->now();
        $due = $this->papers->of($ask->viewer, $ask->personId)->where('prescriptions.status', '<>', 'cancelled')
            ->join('follow_up_plans as plan', 'plan.version_id', '=', 'prescriptions.current_version_id')
            ->join('prescription_versions as paper', 'paper.id', '=', 'prescriptions.current_version_id')
            ->where('plan.status', 'planned')->whereNotNull('paper.signed_at')
            ->whereBetween('plan.due_on', [DhakaTime::date($now->subDays($days)), DhakaTime::date($now->addDays($days))])
            ->orderBy('plan.due_on')->orderBy('prescriptions.id')->limit(self::MOST)
            ->get(['prescriptions.*', 'plan.due_on as due_on', 'paper.signed_at as signed_at']);
        foreach ($due as $paper) {
            // The consult the paper is from may still have its own time before it, when the call began early: the next one is on another day.
            if ($this->bookings->hasWithDoctor($ask->personId, $paper->doctor_id, DhakaTime::dayEnd(CarbonImmutable::parse((string) $paper->getAttribute('signed_at'))))) {
                continue;
            }
            if ($basis !== PersonBasis::Own && ! $ask->isAgain) {
                $this->accessLog->logMany([['person' => $ask->personId, 'subject' => $paper]], PersonAccess::accessBasis($basis));
            }

            return [new HomeLine('follow_up', PatientPage::bookUrl($ask->personId, $paper->doctor_id), at: (string) $paper->getAttribute('due_on'))];
        }

        return [];
    }
}
