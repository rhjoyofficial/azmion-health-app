<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use Carbon\CarbonImmutable;

/** The numbers of the open alerts for doctors on duty and supervisors (plan-WP-18 decision 31): in the menu of the console and in the word of its pages. */
final readonly class OpenAlertCount
{
    private const string KEPT = 'vault.waiting_alerts';

    public function __construct(private AlertDesk $desk) {}

    /** Null: the menu item is not for this login now. */
    public function for(User $user): ?int
    {
        return $this->seenBy($user)?->open;
    }

    /** Null: this login has no seat at the desk of the alerts now. */
    public function seenBy(User $user): ?WaitingAlerts
    {
        $seat = $this->desk->seat($user);
        if ($seat === null) {
            return null;
        }
        $row = $this->desk->openFor($seat)->toBase()->selectRaw('count(*) AS open, count(*) FILTER (WHERE critical_alerts.acknowledged_at IS NULL) AS untaken, '
            .'max(critical_alerts.raised_at) FILTER (WHERE critical_alerts.acknowledged_at IS NULL) AS newest_at')->sole();

        return new WaitingAlerts((int) $row->open, (int) $row->untaken, $row->newest_at === null ? null : CarbonImmutable::parse($row->newest_at)->utc(), $seat);
    }

    /** The same once for one answer of the server: the menu and the word of the page stand on one question. */
    public function onThisPage(User $user): ?WaitingAlerts
    {
        $kept = request()->attributes;
        if (! $kept->has(self::KEPT)) {
            $kept->set(self::KEPT, $this->seenBy($user));
        }

        return $kept->get(self::KEPT);
    }
}
