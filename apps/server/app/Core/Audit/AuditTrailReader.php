<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Audit\Models\AuditLog;
use App\Core\Database\Casts\PgArray;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Ids\SystemActor;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\ShortAuditActorLabels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The history of one record for the AuditTrail panel (plan-WP-06 decision 27, R22): newest first, cursor pages,
 * only that record's rows. It has no route: each module adds the route and the policy that decide who may see a
 * trail (first WP-09), then returns this envelope as an Inertia prop. The one list over many records is search().
 *
 *   $reader->forSubject('bookings', $booking->id, ListQuery::from($request))
 *
 * What a row shows: when, who (actor label and role, or "system"), the action, the reason, "acting for", and the
 * changed field NAMES. A value is shown only when the logger stored it in clear (AuditField::Clear, non-personal,
 * spec/03); a stored "hmac-sha256:..." hash or "<changed>" mark is shown as "changed" with no value, and so is the
 * other side of that field (a null next to a hash would tell that a personal field was empty). AuditLogger is the
 * only writer, so the stored shape is the classification. Never read: ip, request id, device session, row hash.
 *
 * A reader who may see some actions only gets a list of them ($actions); it is asked in the SQL, so a page is never
 * short. Null means every action, an empty list none.
 *
 * One query per page: audit_logs_subject_index (subject_type, subject_id, occurred_at DESC) on each partition,
 * keyset (occurred_at, id) for the cursor; actor labels are resolved for the whole page in one call.
 *
 * @phpstan-type AuditTrailActor array{kind: 'user'|'system', label: string|null, role: string|null}
 * @phpstan-type AuditTrailChange array{field: string, kind: 'clear'|'hidden', before: mixed, after: mixed}
 * @phpstan-type AuditTrailEntry array{id: string, occurred_at: string, action: string, actor: AuditTrailActor, acting_for: string|null, reason: string|null, changes: list<AuditTrailChange>}
 * @phpstan-type AuditFound array{id: string, occurred_at: string, action: string, actor: AuditTrailActor, acting_for: string|null, reason: string|null, changes: list<AuditTrailChange>, actor_user_id: string|null, subject_type: string, subject_id: string}
 */
final class AuditTrailReader
{
    private const COLUMNS = ['id', 'occurred_at', 'actor_user_id', 'actor_role', 'acting_for_person_id', 'action', 'before', 'after', 'reason'];

    public function __construct(private readonly AuditActorLabels $labels) {}

    /**
     * @param  list<string>|null  $actions  only these actions; null = all
     * @return Paginated<AuditTrailEntry>
     */
    public function forSubject(string $subjectType, string $subjectId, ListQuery $list, ?array $actions = null): Paginated
    {
        return $this->forSubjects([$subjectType], $subjectId, $list, $actions);
    }

    /**
     * One record kept in more than one table under the same key, as one trail (plan-WP-09 step 4: a staff account is
     * its `users` row and its `staff_profiles` row, both keyed by the user id). Each subject type is read through
     * audit_logs_subject_index; the pages are merged by the same keyset, newest first.
     *
     * @param  list<string>  $subjectTypes  at least one; an empty list is refused at run time (PHP cannot hold the type)
     * @param  list<string>|null  $actions  only these actions; null = all
     * @return Paginated<AuditTrailEntry>
     */
    public function forSubjects(array $subjectTypes, string $subjectId, ListQuery $list, ?array $actions = null): Paginated
    {
        if (! Str::isUuid($subjectId)) {
            throw new InvalidArgumentException('An audit trail subject id must be a uuid.');
        }
        if ($subjectTypes === []) {
            throw new InvalidArgumentException('An audit trail needs at least one subject type.');
        }

        // No client filters or sort choices: a trail is always newest first (any ?filter or ?sort is a 422).
        $page = $list->filters([])->sorts()->defaultSort('-occurred_at')->cursor(
            AuditLog::query()
                ->select(self::COLUMNS)
                ->whereIn('subject_type', array_values(array_unique($subjectTypes)))
                ->where('subject_id', strtolower($subjectId))
                ->when($actions !== null, fn ($query) => $query->whereIn('action', $actions ?? [])),
        );

        // A template type is widened on inference ('user' becomes string): state the element type.
        /** @var Paginated<AuditTrailEntry> $trail */
        $trail = new Paginated($this->entries($page->data), $page->meta, $page->links);

        return $trail;
    }

    /**
     * The rows of a time, over every record (AD-56), newest first by cursor. It gives everything a row holds for a trail, and what it is
     * about: the caller shapes each row for its reader and sends none of it on as it is. A time with an end bounds the months that are
     * read; every way in has an index with the time in it.
     *
     * @return Paginated<AuditFound>
     */
    public function search(AuditSearch $asked, ListQuery $list): Paginated
    {
        $without = PgArray::literal($asked->withoutIds);
        $page = $list->filters([])->sorts()->defaultSort('-occurred_at')->cursor(
            AuditLog::query()
                ->select([...self::COLUMNS, 'subject_type', 'subject_id'])
                ->where('occurred_at', '>=', AuditRowHash::time($asked->from))
                ->where('occurred_at', '<', AuditRowHash::time($asked->until))
                ->when($asked->actorUserId !== null, fn ($query) => $query->where('actor_user_id', $asked->actorUserId))
                ->when($asked->action !== null, fn ($query) => $query->where('action', $asked->action))
                ->when($asked->subjectType !== null, fn ($query) => $query->where('subject_type', $asked->subjectType))
                ->when($asked->subjectId !== null, fn ($query) => $query->where('subject_id', $asked->subjectId))
                ->when($asked->subjectTypes !== null, fn ($query) => $query->whereIn('subject_type', $asked->subjectTypes ?? []))
                ->when($asked->withoutIds !== [], fn ($query) => $query->whereRaw('subject_id <> ALL (?::uuid[])', [$without])
                    ->whereRaw('(actor_user_id IS NULL OR actor_user_id <> ALL (?::uuid[]))', [$without])
                    ->whereRaw('(acting_for_person_id IS NULL OR acting_for_person_id <> ALL (?::uuid[]))', [$without])
                    // However deep it stands: a search of the log says there what was looked for.
                    ->whereRaw(<<<'SQL'
                        NOT EXISTS (
                            SELECT 1 FROM (VALUES (before), (after)) AS kept (fields), jsonb_path_query(kept.fields, 'strict $.**') AS one (value)
                            WHERE jsonb_typeof(one.value) = 'string' AND lower(one.value #>> '{}') = ANY (?::text[])
                        )
                        SQL, [$without])),
        );

        $data = [];
        foreach ($this->entries($page->data) as $index => $entry) {
            $row = $page->data[$index];
            $data[] = [...$entry, 'actor_user_id' => $this->isSystem($row->actor_user_id) ? null : $row->actor_user_id, 'subject_type' => $row->subject_type, 'subject_id' => $row->subject_id];
        }
        /** @var Paginated<AuditFound> $found */
        $found = new Paginated($data, $page->meta, $page->links);

        return $found;
    }

    /**
     * Same for a loaded model: its table and key.
     *
     * @param  list<string>|null  $actions  only these actions; null = all
     * @return Paginated<AuditTrailEntry>
     */
    public function forModel(Model $subject, ListQuery $list, ?array $actions = null): Paginated
    {
        $key = $subject->getKey();
        if (! is_string($key)) {
            throw new InvalidArgumentException('An audit trail subject needs a uuid key.');
        }

        return $this->forSubject($subject->getTable(), $key, $list, $actions);
    }

    /**
     * @param  list<AuditLog>  $rows
     * @return list<AuditTrailEntry>
     */
    private function entries(array $rows): array
    {
        $labels = $this->actorLabels($rows);
        $data = [];
        foreach ($rows as $index => $row) {
            $data[] = [
                'id' => $row->id,
                'occurred_at' => $row->occurred_at->utc()->format('Y-m-d\TH:i:s.v\Z'),
                'action' => $row->action,
                'actor' => $labels[$index],
                'acting_for' => $row->acting_for_person_id,
                'reason' => $row->reason,
                'changes' => $this->changes($row->before ?? [], $row->after ?? []),
            ];
        }

        return $data;
    }

    /**
     * @param  list<AuditLog>  $rows
     * @return list<AuditTrailActor>
     */
    private function actorLabels(array $rows): array
    {
        $users = [];
        foreach ($rows as $index => $row) {
            if (! $this->isSystem($row->actor_user_id)) {
                $users[$index] = ['user_id' => (string) $row->actor_user_id, 'role' => $row->actor_role];
            }
        }

        $resolved = $users === [] ? [] : array_combine(array_keys($users), $this->labels->labels(array_values($users)));

        $out = [];
        foreach ($rows as $index => $row) {
            $out[] = isset($users[$index])
                ? [
                    'kind' => 'user',
                    'label' => $resolved[$index] ?? ShortAuditActorLabels::short($users[$index]['user_id']),
                    'role' => $row->actor_role,
                ]
                : ['kind' => 'system', 'label' => null, 'role' => null];
        }

        return $out;
    }

    private function isSystem(?string $userId): bool
    {
        return $userId === null || strtolower($userId) === SystemActor::ID;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<AuditTrailChange>
     */
    private function changes(array $before, array $after): array
    {
        // jsonb keeps keys in its own order (by length): sort the names so the panel reads the same every time.
        $fields = array_map('strval', array_keys($before + $after));
        sort($fields, SORT_STRING);

        $changes = [];
        foreach ($fields as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            $hidden = $this->isMasked($old) || $this->isMasked($new);

            $changes[] = [
                'field' => $field,
                'kind' => $hidden ? 'hidden' : 'clear',
                'before' => $hidden ? null : $old,
                'after' => $hidden ? null : $new,
            ];
        }

        return $changes;
    }

    private function isMasked(mixed $value): bool
    {
        return is_string($value) && ($value === AuditLogger::CHANGED || str_starts_with($value, AuditLogger::HMAC_PREFIX));
    }
}
