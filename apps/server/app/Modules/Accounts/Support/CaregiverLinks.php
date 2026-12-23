<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\GrantAccess;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\SecondStepLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the caregiver Actions share (plan-WP-08 decisions 15, 21, 22): the scopes a patient may tick, the live links, and
 * the grant rows of one link. A link is live while it is `active` and its end date has not passed, whether or not the
 * hourly job has been by; a passed one is found by nobody here.
 */
final class CaregiverLinks
{
    /** The ticks of decision 21 in the order of the page. `profile` comes with every link and is never one of them. */
    private const array SCOPES = [
        Scope::Bookings, Scope::Consults, Scope::ConsultOnBehalf, Scope::Prescriptions, Scope::VaultAll, Scope::Payments, Scope::ActFor, Scope::Recordings,
    ];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly GrantAccess $grant,
        private readonly RevokeAccess $revoke,
        private readonly SecondStepLock $rows,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return list<string> `recordings` only while `caregiver.may_share_recordings` is on */
    public function offered(): array
    {
        $recordings = $this->settings->get('caregiver.may_share_recordings') === true;

        return array_values(array_filter(self::all(), fn (string $scope): bool => $recordings || $scope !== Scope::Recordings->value));
    }

    /** @return list<int> */
    public function endPresets(): array
    {
        return array_values(array_map(intval(...), (array) $this->settings->get('caregiver.link_end_presets_days')));
    }

    /**
     * These scopes once each, in the order of the page; anything that is no tick (`profile`) is left out.
     *
     * @param  array<array-key, string>  $scopes
     * @return list<string>
     */
    public static function ordered(array $scopes): array
    {
        return array_values(array_intersect(self::all(), $scopes));
    }

    /** @return Builder<CaregiverLink> */
    public function live(): Builder
    {
        $now = $this->clock->now();

        return CaregiverLink::query()->where('status', 'active')->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $now));
    }

    /** The live link with this id, else 404. The caller asks who may use it. */
    public function find(string $linkId, bool $lock = false): CaregiverLink
    {
        $link = Str::isUuid($linkId) ? $this->live()->whereKey($linkId)->when($lock, fn (Builder $q) => $q->lockForUpdate())->first() : null;

        return $link ?? throw new NotFoundHttpException;
    }

    /**
     * The logins of the two people of a link, locked in id order and before the link itself: the lock order of an erasure
     * (plan-WP-08 decision 33), which takes both logins and then the links. A dependant has no login. Call it with the link as
     * it was read without a lock, inside a transaction that is tried twice; its two people never change.
     */
    public function lockLogins(CaregiverLink $link): void
    {
        $logins = array_filter([(string) $link->caregiver_user_id, (string) Person::query()->whereKey($link->person_id)->value('user_id')]);
        sort($logins);
        foreach (array_unique($logins) as $userId) {
            $this->rows->lockUser($userId);
        }
    }

    /** @return list<string> the ticked scopes the link has now */
    public function scopesOf(CaregiverLink $link): array
    {
        return self::ordered(array_values($this->grantsOf($link)->pluck('scope')->map(strval(...))->all()));
    }

    /**
     * Opens `profile` and these scopes on the link, until its end date.
     *
     * @param  list<string>  $scopes
     */
    public function open(User $grantor, CaregiverLink $link, array $scopes): void
    {
        foreach ([Scope::Profile->value, ...$scopes] as $scope) {
            $this->grant->handle(
                $grantor, (string) $link->person_id, 'caregiver_link', 'user', (string) $link->caregiver_user_id, Scope::from($scope),
                caregiverLinkId: (string) $link->id, validUntil: $link->valid_until,
            );
        }
    }

    /**
     * Revokes the live grants of this link and of no other basis: all of them, or only these scopes.
     *
     * @param  list<string>|null  $only
     */
    public function close(User $actor, CaregiverLink $link, string $reason, ?array $only = null): void
    {
        foreach ($this->grantsOf($link)->when($only !== null, fn (Builder $q) => $q->whereIn('scope', $only ?? []))->orderBy('id')->get() as $grant) {
            $this->revoke->handle($actor, $grant, $reason);
        }
    }

    /**
     * Marks one link whose end date has passed (decision 15) and revokes its grants; false when another run or an end was
     * first. Access stopped at the end date itself: this only tidies up.
     */
    public function expire(CaregiverLink $link): bool
    {
        $now = $this->clock->now();
        $changed = CaregiverLink::query()->whereKey($link->id)->where('status', 'active')->where('valid_until', '<=', $now)
            ->update(['status' => 'expired', 'updated_at' => $now]);
        if ($changed === 0) {
            return false;
        }
        $this->audit->audit('caregiver_link.expired', $link, before: ['status' => 'active'], after: ['status' => 'expired']);
        // RevokeAccess names who asked only to its caller; the audit rows take their actor from the request or the job.
        $this->close(User::query()->findOrFail($link->invited_by), $link, 'expired');

        return true;
    }

    /** An open row of the same two people whose end date has passed would hold `caregiver_links_open_unique`. */
    public function expirePassed(string $personId, string $caregiverUserId): void
    {
        CaregiverLink::query()->where('person_id', $personId)->where('caregiver_user_id', $caregiverUserId)->where('status', 'active')
            ->where('valid_until', '<=', $this->clock->now())->get()->each(fn (CaregiverLink $link): bool => $this->expire($link));
    }

    public function endOf(?int $presetDays): ?CarbonImmutable
    {
        return $presetDays === null ? null : $this->clock->now()->addDays($presetDays);
    }

    /** @return Builder<AccessGrant> */
    private function grantsOf(CaregiverLink $link): Builder
    {
        return AccessGrant::query()->where('caregiver_link_id', $link->id)->where('source', 'caregiver_link')->whereNull('revoked_at');
    }

    /** @return list<string> */
    private static function all(): array
    {
        return array_map(fn (Scope $scope): string => $scope->value, self::SCOPES);
    }
}
