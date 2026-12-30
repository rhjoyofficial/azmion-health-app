<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Notify\Contracts\MayStillHear;
use App\Core\Notify\Contracts\StillTrue;
use App\Core\Notify\MessageAbout;
use App\Models\User;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Vault\Models\CriticalAlert;
use App\Modules\Vault\Models\Observation;
use Carbon\CarbonImmutable;

/**
 * Who hears on the patient's side that no doctor has answered (plan-WP-18 decision 36): the logins that answer for the person, and the
 * caregiver who typed the value while their link is live and the value is not hidden from them. Asked when it is written, and again when the
 * SMS leaves.
 */
final readonly class AlertReceivers implements MayStillHear, StillTrue
{
    /** What the messages are about. The notices write the word out: a test reads it there. */
    public const string ABOUT = 'critical_alert';

    public function __construct(private Families $families, private VaultAccess $access) {}

    /** @return list<User> */
    public function of(Observation $value): array
    {
        $users = [];
        foreach ($this->families->managersOfId($value->person_id) as $user) {
            $users[$user->id] = $user;
        }
        $typedBy = isset($users[$value->entered_by]) ? null : User::query()->where('status', 'active')->find($value->entered_by);
        if ($typedBy !== null && $this->access->basis($typedBy, $value->person_id, VaultRight::Read) === PersonBasis::Caregiver && $this->access->seesValue($typedBy, $value)) {
            $users[$typedBy->id] = $typedBy;
        }

        return array_values(array_filter($users, static fn (User $user): bool => $user->status !== 'erased'));
    }

    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool
    {
        $value = $about?->type !== self::ABOUT ? null : Observation::query()->where('person_id', $personId)
            ->whereIn('id', CriticalAlert::query()->select('observation_id')->whereKey($about->id))->first();

        return $value !== null && array_any($this->of($value), static fn (User $user): bool => $user->id === $userId);
    }

    /** A doctor who has reached them in the meantime has said more than the message could. */
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $alert = CriticalAlert::query()->find($id);

        return $alert !== null && $alert->escalated_at !== null && AlertOutcome::isOpen($alert);
    }
}
