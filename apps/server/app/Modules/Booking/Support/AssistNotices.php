<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Models\DeviceSession;

/**
 * "NAME helps you now" (plan-WP-24 decision 22): to everybody who decides for the patient, with the page where it can be ended. The login of
 * the number that got the code also gets an SMS when it is signed in nowhere, for then nobody would read the notice in time.
 */
final readonly class AssistNotices
{
    public const string STARTED = 'assist.started';

    /** The type of the thing. */
    public const string SESSION = 'assist_session';

    public function __construct(private Notifier $notifier, private PersonSide $side, private AccountDisplayName $names) {}

    public function started(AssistSession $session, User $worker, string $phoneHash): void
    {
        $values = ['name' => $this->names->for($worker), 'time' => DateFormat::time($session->expires_at)];
        foreach (User::query()->whereIn('id', $this->side->userIds($session->person_id, Scope::Manage))->orderBy('id')->get() as $user) {
            $isTexted = is_string($user->phone_hash) && hash_equals($user->phone_hash, $phoneHash)
                && ! DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->whereNull('ended_at')->exists();
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, self::STARTED, $values, new NotificationLink(self::SESSION, $session->id), $session->person_id,
                once: implode(':', [self::STARTED, $session->id, $user->id]), validUntil: $session->expires_at, about: new MessageAbout(self::SESSION, $session->id), withSms: $isTexted));
        }
    }
}
