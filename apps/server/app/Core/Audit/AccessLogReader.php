<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AccessLog;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Who opened my record" (plan-WP-08 decision 20): the openings of these people's records by somebody else, the newest
 * first. As AuditTrailReader it has no route: the module that lists asks first who may see the log of a person.
 *
 * A row shows when, whose record, who (display label and role) and on what basis. An account nobody names has no label: the
 * end of a user id that a staff trail shows is not for the patient. Never read: which item, the address, the emergency access. One query a page on access_logs_person_index of each partition, and one call for the labels.
 */
final class AccessLogReader
{
    private const array COLUMNS = ['id', 'occurred_at', 'person_id', 'user_id', 'role', 'basis'];

    public function __construct(private readonly AuditActorLabels $labels) {}

    /**
     * @param  array<string, string|null>  $people  person id => the user id of that person, or null; openings by that user are left out
     * @param  ListQuery  $list  with the caller's filters, if it has any
     * @return Paginated<array{id: string, occurred_at: CarbonImmutable, person_id: string, viewer_label: string|null, viewer_role: string, basis: string}>
     */
    public function forPeople(array $people, ListQuery $list): Paginated
    {
        $rows = AccessLog::query()->select(self::COLUMNS)->whereIn('person_id', array_keys($people))->where('basis', '<>', AccessBasis::Own->value);
        foreach (array_filter($people) as $personId => $userId) {
            $rows->whereNot(fn (Builder $own) => $own->where('person_id', $personId)->where('user_id', $userId));
        }
        $page = $list->defaultSort('-occurred_at')->cursor($rows);
        $labels = $this->labelsOf($page->data);

        return $page->through(fn (AccessLog $row): array => [
            'id' => $row->id,
            'occurred_at' => $row->occurred_at,
            'person_id' => $row->person_id,
            'viewer_label' => $labels[$row->user_id.'|'.$row->role],
            'viewer_role' => $row->role,
            'basis' => $row->basis->value,
        ]);
    }

    /**
     * One question for the whole page (no N+1).
     *
     * @param  list<AccessLog>  $rows
     * @return array<string, string|null> "user id|role" => display label, null for an account nobody names
     */
    private function labelsOf(array $rows): array
    {
        $actors = [];
        foreach ($rows as $row) {
            $actors[$row->user_id.'|'.$row->role] = ['user_id' => $row->user_id, 'role' => $row->role];
        }
        $labels = $actors === [] ? [] : $this->labels->labels(array_values($actors));

        return array_combine(array_keys($actors), array_map(
            fn (?string $label, array $actor): ?string => $label === ShortAuditActorLabels::short($actor['user_id']) ? null : $label, $labels, array_values($actors),
        ));
    }
}
