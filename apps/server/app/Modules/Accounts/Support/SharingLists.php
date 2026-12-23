<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * PA-91 (plan-WP-08 decision 17): what others may see of one person, in a fixed number of queries. It lists; SetSharing
 * asks again before it writes. The version and the ticks come from the same rows, so a page never shows newer ticks
 * beside an older version.
 */
final class SharingLists
{
    /** The scopes an adult may be given, in the order of the page. Acting for someone is a caregiver's, never a share's. */
    public const array SCOPES = ['profile', 'bookings', 'consults', 'prescriptions', 'vault_all', 'payments'];

    public function __construct(
        private readonly CaregiverLinks $links,
        private readonly HiddenItemLists $hidden,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array{version: string, grantees: list<array{userId: string, name: string, notInUse: bool, scopes: list<string>}>, caregivers: list<array{linkId: string, name: string, notInUse: bool, scopes: list<string>, validUntil: string|null, url: string}>, hidden: list<array{ruleId: string, itemType: string, itemId: string, hiddenFrom: array{id: string, name: string}|null, hiddenAt: string, unhideUrl: string}>}
     */
    public function forPage(Person $person): array
    {
        $grants = $this->grants($person->id);
        $shared = $this->sharedScopes($grants);
        $links = $this->links->live()->where('person_id', $person->id)->orderByDesc('accepted_at')->orderBy('id')->get();
        // With the switched-off ones: their row stays, with the name and "Not in use now" (decision 51).
        $caregivers = Person::query()->present()->whereIn('user_id', $links->pluck('caregiver_user_id'))->select(['id', 'user_id', 'display_name'])
            ->selectRaw(SwitchedOff::sql('persons.id').' AS is_off')->get()->keyBy('user_id');
        $adults = array_values(array_filter($this->adults($person->id), fn (array $adult): bool => $adult['active'] || isset($shared[$adult['userId']])));

        return [
            'version' => self::version($grants),
            'grantees' => array_map(fn (array $adult): array => ['userId' => $adult['userId'], 'name' => $adult['name'], 'notInUse' => $adult['notInUse'], 'scopes' => $shared[$adult['userId']] ?? []], $adults),
            'caregivers' => array_values($links->map(fn (CaregiverLink $link): array => [
                'linkId' => $link->id,
                'name' => (string) $caregivers->get((string) $link->caregiver_user_id)?->display_name,
                'notInUse' => (bool) $caregivers->get((string) $link->caregiver_user_id)?->getAttribute('is_off'),
                'scopes' => CaregiverLinks::ordered($grants->where('caregiver_link_id', $link->id)->pluck('scope')->map(strval(...))->all()),
                'validUntil' => CaregiverLists::until($link),
                // A switched-off caregiver: nothing to change for now, but the list is where the link can be removed.
                'url' => (bool) $caregivers->get((string) $link->caregiver_user_id)?->getAttribute('is_off') ? '/app/caregivers' : "/app/caregiver-links/{$link->id}",
            ])->all()),
            'hidden' => $this->hidden->of($person->id),
        ];
    }

    /**
     * The same with the API's names; the version goes in the ETag header.
     *
     * @param  array{grantees: list<array{userId: string, name: string, notInUse: bool, scopes: list<string>}>, caregivers: list<array{linkId: string, name: string, notInUse: bool, scopes: list<string>, validUntil: string|null, url: string}>, hidden: list<array{ruleId: string, itemType: string, itemId: string, hiddenFrom: array{id: string, name: string}|null, hiddenAt: string, unhideUrl: string}>}  $page
     * @return array<string, mixed>
     */
    public function forApi(Person $person, array $page): array
    {
        return [
            'person_id' => $person->id,
            'grantees' => array_map(fn (array $row): array => ['user_id' => $row['userId'], 'name' => $row['name'], 'in_use' => ! $row['notInUse'], 'scopes' => $row['scopes']], $page['grantees']),
            'caregivers' => array_map(fn (array $row): array => [
                'link_id' => $row['linkId'], 'name' => $row['name'], 'in_use' => ! $row['notInUse'], 'scopes' => $row['scopes'], 'valid_until' => $row['validUntil'],
            ], $page['caregivers']),
            'hidden' => HiddenItemLists::forApi($page['hidden']),
        ];
    }

    /**
     * Every grant row of the person that is not revoked, whatever its source: the set the version stands for.
     *
     * @return Collection<int, AccessGrant>
     */
    public function grants(string $personId): Collection
    {
        return AccessGrant::query()->where('person_id', $personId)->whereNull('revoked_at')->orderBy('id')->get();
    }

    /** @param  Collection<int, AccessGrant>  $grants */
    public static function version(Collection $grants): string
    {
        return ETag::ofSet('person_sharing', $grants->map(fn (AccessGrant $grant): string => $grant->id)->all());
    }

    /**
     * The family shares that work now; a row past its end date is none.
     *
     * @param  Collection<int, AccessGrant>  $grants
     * @return array<string, list<string>> user id => scopes in page order
     */
    public function sharedScopes(Collection $grants): array
    {
        $now = $this->clock->now();
        $scopes = [];
        foreach ($grants as $grant) {
            if ($grant->getAttribute('source') === 'family_share' && ($grant->valid_until === null || $now->lessThan($grant->valid_until))) {
                $scopes[(string) $grant->grantee_id][] = (string) $grant->scope;
            }
        }

        return array_map(self::ordered(...), $scopes);
    }

    /**
     * The adults of a common family, by name: a patient account, not the person themselves, and nobody who manages the
     * person (they see everything already). `active` is false while the account is off for now, locked or closed: nothing
     * new can be shared with such an adult, but what they hold wakes up with the account, so the page lists them while
     * they hold a share, and an item can be hidden from them. Without that row the next save would end their share, because
     * a save names every share there is to be. `notInUse` is said of a switched-off adult only (decision 51), never of a
     * locked one.
     *
     * @return list<array{userId: string, name: string, active: bool, notInUse: bool}>
     */
    public function adults(string $personId): array
    {
        $families = fn (bool $asDependant): Builder => FamilyMember::query()->select('family_group_id')->where('person_id', $personId)->whereNull('left_at')
            ->when($asDependant, fn (Builder $own) => $own->where('member_role', 'dependant'));
        $adults = fn (Builder $families): Builder => FamilyMember::query()->select('person_id')->whereIn('family_group_id', $families)
            ->whereNull('left_at')->whereIn('member_role', ['holder', 'adult']);

        return array_values(Person::query()->present()->whereKeyNot($personId)
            ->whereIn('id', $adults($families(false)))
            ->whereNotIn('id', $adults($families(true))->where('can_manage_dependants', true))
            ->whereIn('user_id', User::query()->select('id')->whereIn('status', ['active', 'locked', 'closed'])->where('account_kind', 'patient'))
            ->select(['id', 'user_id', 'display_name'])->selectSub(User::query()->select('status')->whereColumn('users.id', 'persons.user_id'), 'account_status')
            ->selectRaw(SwitchedOff::sql('persons.id').' AS is_off')
            ->orderBy('display_name')->orderBy('id')->get()
            ->map(fn (Person $adult): array => [
                'userId' => (string) $adult->user_id, 'name' => $adult->display_name, 'active' => $adult->getAttribute('account_status') === 'active',
                'notInUse' => (bool) $adult->getAttribute('is_off'),
            ])->all());
    }

    /**
     * These scopes once each, in the order of the page; anything that cannot be shared is left out.
     *
     * @param  array<array-key, mixed>  $scopes
     * @return list<string>
     */
    public static function ordered(array $scopes): array
    {
        return array_values(array_filter(self::SCOPES, fn (string $scope): bool => in_array($scope, $scopes, true)));
    }
}
