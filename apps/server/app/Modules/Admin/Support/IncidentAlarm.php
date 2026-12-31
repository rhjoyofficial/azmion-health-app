<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Support\Support\StaffWho;

/**
 * A severe incident is told at once to the admins and the medical lead, in the app and by SMS (plan-WP-24 decision 16): that one waits, and
 * nothing of it. Not to whom it is about or their family; if that is everybody, all are told, so somebody can hand it on.
 */
final readonly class IncidentAlarm
{
    public const string TEXT = 'staff.incident_waits';

    public const string LINK = 'incident';

    public function __construct(private Notifier $notifier, private IncidentReaders $readers) {}

    /** Inside the transaction that writes the incident. */
    public function tell(Incident $incident): void
    {
        if (! in_array($incident->severity, IncidentSeverity::atOnce(), true)) {
            return;
        }
        $all = StaffWho::hold('ADM', 'ML');
        $free = array_filter($all, fn (User $one): bool => $this->readers->readable($one)->whereKey($incident->id)->exists());
        foreach ($free === [] ? $all : $free as $one) {
            $this->notifier->notify($one, self::TEXT, [], new NotificationLink(self::LINK, $incident->id), once: self::TEXT.":{$incident->id}:{$one->id}");
        }
    }
}
