<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\Models\AccessLog;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Who opened my record" (plan-WP-08 decision 20): the openings of a person's record by somebody else, the newest first.
 * An entry says who as a role and a display label (decision 45), on what basis and when; not which item, from where, or
 * the reason a staff member gave. The caller has asked for Scope::Manage: a caregiver never reads this list.
 */
final class AccessLogLists
{
    /** The people of the filter; no family is as large as this. */
    private const int PEOPLE = 50;

    public function __construct(private readonly PeopleLists $people, private readonly AuditActorLabels $labels) {}

    /**
     * The own person and every dependant the viewer manages, or one of them by `filter[person]`; anybody else is a 404.
     *
     * @return array{people: list<array{personId: string, name: string}>, entries: Paginated<array{id: string, occurredAt: string, person: array{personId: string, name: string}, viewerLabel: string, viewerRole: string, basis: string, reviewedAt: null}>}
     */
    public function forPage(User $viewer, ListQuery $list): array
    {
        $people = $this->people->managed($viewer, self::PEOPLE);
        $names = array_column($people, null, 'personId');
        $page = $list->filters(['person' => function (Builder $entries, string $personId) use ($names): void {
            if (! isset($names[strtolower($personId)])) {
                throw new NotFoundHttpException;
            }
            $entries->where('person_id', strtolower($personId));
        }])->defaultSort('-occurred_at')->cursor(self::byOthers(array_keys($names)));
        $labels = $this->labelsOf($page->data);

        return ['people' => $people, 'entries' => $page->through(fn (AccessLog $entry): array => [
            'id' => $entry->id,
            'occurredAt' => PeopleLists::iso($entry->occurred_at),
            'person' => $names[$entry->person_id],
            'viewerLabel' => $labels[$entry->user_id.'|'.$entry->role],
            'viewerRole' => $entry->role,
            'basis' => $entry->basis->value,
            // When an emergency opening was reviewed: WP-19 fills it.
            'reviewedAt' => null,
        ])];
    }

    /** @return Paginated<array{id: string, occurred_at: string, person_id: string, viewer_label: string, viewer_role: string, basis: string, reviewed_at: null}> the log of one person, with the API's names */
    public function forApi(Person $person, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-occurred_at')->cursor(self::byOthers([$person->id]));
        $labels = $this->labelsOf($page->data);

        return $page->through(fn (AccessLog $entry): array => [
            'id' => $entry->id,
            'occurred_at' => PeopleLists::iso($entry->occurred_at),
            'person_id' => $entry->person_id,
            'viewer_label' => $labels[$entry->user_id.'|'.$entry->role],
            'viewer_role' => $entry->role,
            'basis' => $entry->basis->value,
            'reviewed_at' => null,
        ]);
    }

    /**
     * @param  list<string>  $personIds
     * @return Builder<AccessLog>
     */
    private static function byOthers(array $personIds): Builder
    {
        return AccessLog::query()->whereIn('access_logs.person_id', $personIds)->where('access_logs.basis', '<>', AccessBasis::Own->value)
            ->whereNotExists(fn ($own) => $own->selectRaw('1')->from('persons')
                ->whereColumn('persons.id', 'access_logs.person_id')->whereColumn('persons.user_id', 'access_logs.user_id'));
    }

    /**
     * One question for the whole page (no N+1).
     *
     * @param  list<AccessLog>  $entries
     * @return array<string, string> "user id|role" => display label
     */
    private function labelsOf(array $entries): array
    {
        $actors = [];
        foreach ($entries as $entry) {
            $actors[$entry->user_id.'|'.$entry->role] = ['user_id' => $entry->user_id, 'role' => $entry->role];
        }
        $labels = $actors === [] ? [] : $this->labels->labels(array_values($actors));

        // The contract gives a label for every actor; the role alone is the last word if one is ever missing.
        return array_combine(array_keys($actors), array_map(fn (?string $label, array $actor): string => $label ?? $actor['role'], $labels, array_values($actors)));
    }
}
