<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use Illuminate\Support\Collection;

/**
 * PA-90 (plan-WP-08 decision 21): the links on the people the viewer manages, the invitations that wait for them, and
 * the people the viewer cares for, in a fixed number of queries whatever the number of links. It lists; who may change
 * or end a link is asked again by each Action.
 */
final class CaregiverLists
{
    /** Each list of the page shows this many at most, the newest first. */
    private const int ON_PAGE = 50;

    public function __construct(private readonly CaregiverLinks $links, private readonly PeopleLists $people, private readonly CaregiverAgreement $agreement, private readonly Clock $clock) {}

    /** @return array{given: list<array<string, mixed>>, pending: list<array<string, mixed>>, caringFor: list<array<string, mixed>>, notInUseCaringFor: list<array{linkId: string, name: string, removeUrl: string}>, formerCaringFor: list<array{linkId: string, relationship: string|null, removeUrl: string}>, people: list<array<string, mixed>>} */
    public function forPage(User $viewer): array
    {
        $managed = $this->people->managed($viewer, self::ON_PAGE);
        $refs = array_column($managed, null, 'personId');
        $given = $this->links->live()->whereIn('person_id', array_keys($refs))->orderByDesc('accepted_at')->orderByDesc('id')->limit(self::ON_PAGE)->get();
        $caring = $this->links->live()->where('caregiver_user_id', $viewer->id)
            ->whereIn('person_id', Person::query()->open()->select('id'))
            ->orderByDesc('accepted_at')->orderByDesc('id')->limit(self::ON_PAGE)->get();
        $links = $given->concat($caring)->pluck('id');
        $scopes = $this->scopes($links);
        $covered = $this->agreement->among($links->all(), CaregiverAgreement::CONSULT_FORM);
        $formClosed = fn (CaregiverLink $link): bool => in_array(Scope::Bookings->value, $scopes[$link->id] ?? [], true) && ! isset($covered[$link->id]);
        $caregivers = Person::query()->whereIn('user_id', $given->pluck('caregiver_user_id'))->select(['id', 'user_id', 'display_name'])
            ->selectRaw(SwitchedOff::sql('persons.id').' AS is_off')->get()->keyBy('user_id');
        $caredFor = Person::query()->whereIn('id', $caring->pluck('person_id'))->pluck('display_name', 'id');
        $pending = AccountInvitation::query()->where('kind', 'caregiver')->whereIn('person_id', array_keys($refs))->where('status', 'pending')
            ->where('expires_at', '>', $this->clock->now())->orderByDesc('created_at')->orderByDesc('id')->limit(self::ON_PAGE)->get();

        return [
            'given' => array_values($given->map(fn (CaregiverLink $link): array => [
                'linkId' => $link->id,
                'person' => $refs[(string) $link->person_id],
                'caregiverName' => (string) $caregivers->get((string) $link->caregiver_user_id)?->display_name,
                'notInUse' => (bool) $caregivers->get((string) $link->caregiver_user_id)?->getAttribute('is_off'),
                'scopes' => $scopes[$link->id] ?? [],
                'formClosed' => $formClosed($link),
                'validUntil' => self::until($link),
                'acceptedAt' => PeopleLists::iso($link->accepted_at),
                'url' => "/app/caregiver-links/{$link->id}",
                'removeUrl' => "/app/caregiver-links/{$link->id}",
            ])->all()),
            'pending' => array_values($pending->map(fn (AccountInvitation $row): array => [
                'invitationId' => $row->id,
                'person' => $refs[(string) $row->person_id],
                'phoneMasked' => '*******'.$row->phone_last3,
                'scopes' => CaregiverLinks::ordered($row->scopes ?? []),
                'linkValidUntil' => $row->link_valid_until === null ? null : PeopleLists::iso($row->link_valid_until),
                'expiresAt' => PeopleLists::iso($row->expires_at),
                'cancelUrl' => "/app/people/{$row->person_id}/caregiver-invitations/{$row->id}",
            ])->all()),
            'caringFor' => array_values($caring->map(fn (CaregiverLink $link): array => [
                'linkId' => $link->id,
                'person' => ['personId' => (string) $link->person_id, 'name' => (string) $caredFor->get((string) $link->person_id, '')],
                'scopes' => $scopes[$link->id] ?? [],
                'formClosed' => $formClosed($link),
                'validUntil' => self::until($link),
                'personUrl' => "/app/people/{$link->person_id}",
                'removeUrl' => "/app/caregiver-links/{$link->id}",
            ])->all()),
            'notInUseCaringFor' => $this->notInUse($viewer),
            'formerCaringFor' => $this->former($viewer),
            'people' => array_map(fn (array $ref): array => $ref + ['inviteUrl' => "/app/people/{$ref['personId']}/caregivers/new"], $managed),
        ];
    }

    /**
     * The viewer's live links to people who are switched off (decision 51): the row stays with the name, without a link to
     * the record, without what was shared and without a reason. The caregiver may still end it.
     *
     * @return list<array{linkId: string, name: string, removeUrl: string}>
     */
    private function notInUse(User $viewer): array
    {
        $off = Person::query()->whereNull('deleted_at')->whereNull('erased_at')->whereRaw(SwitchedOff::sql('persons.id'));
        $links = $this->links->live()->where('caregiver_user_id', $viewer->id)->whereIn('person_id', (clone $off)->select('id'))
            ->orderByDesc('accepted_at')->orderByDesc('id')->limit(self::ON_PAGE)->get();
        $names = $off->whereIn('id', $links->pluck('person_id'))->pluck('display_name', 'id');

        return array_values($links->map(fn (CaregiverLink $link): array => [
            'linkId' => $link->id,
            'name' => (string) $names->get((string) $link->person_id, ''),
            'removeUrl' => "/app/caregiver-links/{$link->id}",
        ])->all());
    }

    /**
     * The viewer's live links to people who were removed from their family. The caregiver may still end such a link, so that
     * a restore finds none; the row names the relation and nothing else of the person.
     *
     * @return list<array{linkId: string, relationship: string|null, removeUrl: string}>
     */
    private function former(User $viewer): array
    {
        $links = $this->links->live()->where('caregiver_user_id', $viewer->id)
            ->whereIn('person_id', Person::query()->select('id')->whereNotNull('deleted_at')->whereNull('erased_at'))
            ->orderByDesc('accepted_at')->orderByDesc('id')->limit(self::ON_PAGE)->get();
        // The last row wins: the newest membership of each person.
        $relations = FamilyMember::query()->whereIn('person_id', $links->pluck('person_id'))->where('member_role', 'dependant')
            ->orderBy('joined_at')->orderBy('id')->pluck('relationship', 'person_id');

        return array_values($links->map(fn (CaregiverLink $link): array => [
            'linkId' => $link->id,
            'relationship' => $relations->get((string) $link->person_id),
            'removeUrl' => "/app/caregiver-links/{$link->id}",
        ])->all());
    }

    public static function until(CaregiverLink $link): ?string
    {
        return $link->valid_until === null ? null : PeopleLists::iso($link->valid_until);
    }

    /**
     * @param  Collection<int, mixed>  $linkIds
     * @return array<string, list<string>> link id => its live ticked scopes
     */
    private function scopes(Collection $linkIds): array
    {
        $scopes = [];
        foreach (AccessGrant::query()->whereIn('caregiver_link_id', $linkIds)->whereNull('revoked_at')->get(['caregiver_link_id', 'scope']) as $grant) {
            $scopes[(string) $grant->caregiver_link_id][] = (string) $grant->scope;
        }

        return array_map(CaregiverLinks::ordered(...), $scopes);
    }
}
