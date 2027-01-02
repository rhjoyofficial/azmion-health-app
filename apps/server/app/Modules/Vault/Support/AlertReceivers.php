<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Contracts\AlertDoor;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use Carbon\CarbonImmutable;

/**
 * Who hears on the patient's side that no doctor has answered (plan-WP-18 decision 36): the logins that answer for the person, and the
 * caregiver who typed the value, or one that joined the alert, while their link is live and that value is not hidden from them. Asked when it
 * is written, and again when the SMS leaves.
 */
final readonly class AlertReceivers implements AlertDoor, MayStillHear, StillTrue
{
    /** What the messages are about. The notices write the word out: a test reads it there. */
    public const string ABOUT = 'critical_alert';

    public function __construct(private Families $families, private VaultAccess $access) {}

    /** @return list<User> */
    public function of(CriticalAlert $alert): array
    {
        $first = $alert->observation()->firstOrFail();
        $users = [];
        foreach ($this->families->managersOfId($first->person_id) as $user) {
            $users[$user->id] = $user;
        }
        $typed = $alert->joined()->get()->prepend($first)->groupBy('entered_by')->diffKeys($users);
        foreach (User::query()->where('status', 'active')->whereIn('id', $typed->keys())->orderBy('id')->get() as $user) {
            if ($this->access->basis($user, $first->person_id, VaultRight::Read) === PersonBasis::Caregiver
                && $typed[$user->id]->contains(fn (Observation $value): bool => $this->access->seesValue($user, $value))) {
                $users[$user->id] = $user;
            }
        }

        return array_values(array_filter($users, static fn (User $user): bool => $user->status !== 'erased'));
    }

    /** The same people, and with them a caregiver who typed nothing: whoever may read the value may know that a doctor called because of it. */
    public function mayKnow(User $viewer, string $alertId): bool
    {
        $alert = CriticalAlert::query()->find($alertId);
        $first = $alert?->observation()->first();
        if ($alert === null || $first === null) {
            return false;
        }

        return array_any($this->families->managersOfId($first->person_id), static fn (User $user): bool => $user->id === $viewer->id)
            || $alert->joined()->get()->prepend($first)->contains(fn (Observation $value): bool => $this->access->seesValue($viewer, $value));
    }

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $alert = $about?->type !== self::ABOUT ? null : CriticalAlert::query()
            ->whereIn('observation_id', Observation::query()->select('id')->where('person_id', $personId))->find($about->id);

        return $alert !== null && array_any($this->of($alert), static fn (User $user): bool => $user->id === $userId);
    }

    /** A doctor who has reached them in the meantime has said more than the message could. */
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $alert = CriticalAlert::query()->find($id);

        return $alert !== null && $alert->escalated_at !== null && AlertOutcome::isOpen($alert);
    }
}
