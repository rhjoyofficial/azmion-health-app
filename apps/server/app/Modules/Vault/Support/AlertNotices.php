<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Models\User;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;

/**
 * The messages of the alerts (plan-WP-18 decisions 31, 35 and 36). None holds a name, a value or a word about health: a phone shows them
 * on a locked screen.
 */
final readonly class AlertNotices
{
    public const string WAITING = 'vault.critical_alert.raised';

    public const string ESCALATED = 'vault.critical_alert.escalated';

    public const string ANSWERED = 'vault.critical_alert.doctor_acted';

    public function __construct(private Notifier $notifier) {}

    /** To a doctor on duty, in the app alone: their list refreshes by itself. No person stands in the row, so no name can stand beside it. */
    public function waiting(User $doctor, CriticalAlert $alert, string $valueId): void
    {
        BesideTheChange::write(fn () => $this->notifier->notify($doctor, self::WAITING, link: new NotificationLink('critical_alert', $alert->id),
            channels: [NotifyChannel::InApp], once: self::WAITING.":{$alert->id}:{$valueId}:{$doctor->id}"));
    }

    /**
     * "No doctor has answered yet", to one login of the patient's side, in the transaction of the escalation. A message that fails never
     * takes the escalation back; without its SMS the notice in the app is tried once more alone.
     *
     * @return array{isTold: bool, hasSms: bool}
     */
    public function escalated(User $user, CriticalAlert $alert, Observation $value, bool $withSms): array
    {
        $write = fn (bool $sms): bool => BesideTheChange::write(fn () => $this->notifier->notify($user, self::ESCALATED, link: new NotificationLink('critical_alert', $alert->id),
            personId: $value->person_id, channels: $sms ? [NotifyChannel::InApp, NotifyChannel::Sms] : [NotifyChannel::InApp],
            once: self::ESCALATED.":{$alert->id}:{$user->id}", about: new MessageAbout('critical_alert', $alert->id)));
        if ($withSms && $write(true)) {
            return ['isTold' => true, 'hasSms' => true];
        }

        return ['isTold' => $write(false), 'hasSms' => false];
    }

    /** A doctor has finished the alert: in the app alone, the doctor has spoken with them or they read it there. */
    public function answered(User $user, CriticalAlert $alert, Observation $value): void
    {
        BesideTheChange::write(fn () => $this->notifier->notify($user, self::ANSWERED, link: new NotificationLink('critical_alert', $alert->id),
            personId: $value->person_id, channels: [NotifyChannel::InApp], once: self::ANSWERED.":{$alert->id}:{$user->id}"));
    }
}
