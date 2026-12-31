<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Database\Eloquent\Builder;

/** What a doctor did about an alert (`critical_alerts.outcome`, plan-WP-18 decision 34). */
enum AlertOutcome: string
{
    /** Spoken with, by a telephone outside the platform. */
    case ContactedPatient = 'contacted_patient';
    /** Spoken with in the consult of this alert (CallAfterAlert); the server knows whether that is true. */
    case CalledInApp = 'called_in_app';
    case AdvisedEmergency = 'advised_emergency';
    case NotReached = 'not_reached';
    case FalseAlarm = 'false_alarm';
    case Other = 'other';

    /** Nobody reached: the alert stays open until somebody is. The one rule for the lists, the count, the locks and the health line. */
    public function isFinal(): bool
    {
        return $this !== self::NotReached;
    }

    public function needsNote(): bool
    {
        return $this === self::FalseAlarm || $this === self::Other;
    }

    /**
     * The open ones: the words of the index critical_alerts_open_index.
     *
     * @param  Builder<CriticalAlert>  $alerts
     * @return Builder<CriticalAlert>
     */
    public static function open(Builder $alerts): Builder
    {
        return $alerts->whereRaw("(critical_alerts.outcome IS NULL OR critical_alerts.outcome = 'not_reached')");
    }

    public static function isOpen(CriticalAlert $alert): bool
    {
        return $alert->outcome === null || ! self::from($alert->outcome)->isFinal();
    }
}
