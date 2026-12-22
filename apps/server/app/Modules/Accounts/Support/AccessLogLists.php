<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessLogReader;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Who opened my record" (plan-WP-08 decision 20): the openings of a person's record by somebody else, the newest first.
 * An entry says who as a role and a display label (decision 45; null when nobody names the account), on what basis and when; not which item, from where, or
 * the reason a staff member gave. The caller has asked for Scope::Manage: a caregiver never reads this list.
 */
final class AccessLogLists
{
    /** The people of the filter; no family is as large as this. */
    private const int PEOPLE = 50;

    public function __construct(private readonly PeopleLists $people, private readonly AccessLogReader $reader) {}

    /**
     * The own person and every dependant the viewer manages, or one of them by `filter[person]`; anybody else is a 404.
     *
     * @return array{people: list<array{personId: string, name: string}>, entries: Paginated<array{id: string, occurredAt: string, person: array{personId: string, name: string}, viewerLabel: string|null, viewerRole: string, basis: string, reviewedAt: null}>}
     */
    public function forPage(User $viewer, ListQuery $list): array
    {
        $people = $this->people->managed($viewer, self::PEOPLE);
        $names = array_column($people, null, 'personId');
        $users = array_fill_keys(array_keys($names), null);
        foreach (Person::query()->whereIn('id', array_keys($names))->whereNotNull('user_id')->pluck('user_id', 'id') as $personId => $userId) {
            $users[(string) $personId] = (string) $userId;
        }
        $page = $this->reader->forPeople($users, $list->filters(['person' => function (Builder $entries, string $personId) use ($names): void {
            if (! isset($names[strtolower($personId)])) {
                throw new NotFoundHttpException;
            }
            $entries->where('person_id', strtolower($personId));
        }]));

        return ['people' => $people, 'entries' => $page->through(fn (array $entry): array => [
            'id' => $entry['id'],
            'occurredAt' => PeopleLists::iso($entry['occurred_at']),
            'person' => $names[$entry['person_id']],
            'viewerLabel' => $entry['viewer_label'],
            'viewerRole' => $entry['viewer_role'],
            'basis' => $entry['basis'],
            // When an emergency opening was reviewed: WP-19 fills it.
            'reviewedAt' => null,
        ])];
    }

    /** @return Paginated<array{id: string, occurred_at: string, person_id: string, viewer_label: string|null, viewer_role: string, basis: string, reviewed_at: null}> the log of one person, with the API's names */
    public function forApi(Person $person, ListQuery $list): Paginated
    {
        return $this->reader->forPeople([$person->id => $person->user_id === null ? null : (string) $person->user_id], $list)
            ->through(fn (array $entry): array => [
                'id' => $entry['id'],
                'occurred_at' => PeopleLists::iso($entry['occurred_at']),
                'person_id' => $entry['person_id'],
                'viewer_label' => $entry['viewer_label'],
                'viewer_role' => $entry['viewer_role'],
                'basis' => $entry['basis'],
                'reviewed_at' => null,
            ]);
    }
}
