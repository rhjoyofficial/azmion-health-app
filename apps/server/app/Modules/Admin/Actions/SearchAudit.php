<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditSearch;
use App\Core\Audit\AuditTrailReader;
use App\Core\DataRights\ThingsOfPeople;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PatientIds;
use App\Modules\Admin\Support\Audit\AuditReaders;
use App\Modules\Admin\Support\Audit\AuditSearches;
use App\Modules\Admin\Support\Audit\AuditThings;

/**
 * One page of the audit log for one reader (AD-56, plan-WP-24 decision 18). It is no door to a patient: an id of a person or of a
 * patient's login finds nothing, as an unknown one does; no row shows such an id; nobody sees rows about their own side.
 *
 * @phpstan-import-type AuditFound from AuditTrailReader
 * @phpstan-import-type AuditTrailChange from AuditTrailReader
 * @phpstan-import-type AuditAsked from AuditSearches
 *
 * @phpstan-type AuditRow array{id: string, occurredAt: string, action: string, actor: array{kind: 'user'|'patient'|'system', id: string|null, label: string|null, role: string|null}, thing: array{kind: string, id: string|null}, reason: string|null, hasReason: bool, changes: list<AuditTrailChange>}
 */
final class SearchAudit
{
    private const int ROWS = 50;

    private const string UUID = '/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i';

    public function __construct(
        private readonly AuditTrailReader $log,
        private readonly AuditReaders $readers,
        private readonly PatientIds $patients,
        private readonly ThingsOfPeople $things,
    ) {}

    /**
     * @param  AuditAsked  $asked
     * @return Paginated<AuditRow>
     */
    public function handle(User $reader, array $asked, ListQuery $list): Paginated
    {
        $side = $this->patients->sideOf($reader);
        $own = $this->things->ids($side['persons'], $side['logins']);
        $isPatient = $this->patients->among(array_values(array_filter([$asked['actor'], $asked['id']], is_string(...)))) !== [];
        $page = $this->log->search(new AuditSearch(
            from: DhakaTime::dayStart($asked['from']),
            until: DhakaTime::dayEnd($asked['to']),
            actorUserId: $asked['actor'],
            action: $asked['action'],
            subjectType: $asked['kind'],
            subjectId: $asked['id'],
            subjectTypes: $isPatient ? [] : ($this->readers->isLimited($reader) ? AuditThings::kinds(true) : null),
            withoutIds: $own,
        ), $list->defaultLimit(self::ROWS));

        $named = $this->idsIn($page->data);
        $hidden = $this->patients->among($named) + array_fill_keys($own, true);
        $office = $this->patients->office($named);

        /** @var Paginated<AuditRow> $rows */
        $rows = $page->through(static fn (array $row): array => self::shaped($row, $hidden, $office));

        return $rows;
    }

    /**
     * @param  AuditFound  $row
     * @param  array<string, true>  $hidden
     * @param  array<string, true>  $office
     * @return AuditRow
     */
    private static function shaped(array $row, array $hidden, array $office): array
    {
        $kind = $row['subject_type'];
        // A login that is not known as one of the office counts as a patient.
        $isNamed = ! isset($hidden[$row['subject_id']]) && $kind !== AuditThings::PERSON && ($kind !== AuditThings::LOGIN || isset($office[$row['subject_id']]));
        $isOpen = $isNamed && AuditThings::isOpen($kind, $row['action']);

        return [
            'id' => $row['id'],
            'occurredAt' => $row['occurred_at'],
            'action' => $row['action'],
            'actor' => match (true) {
                $row['actor_user_id'] === null => ['kind' => 'system', 'id' => null, 'label' => null, 'role' => null],
                isset($office[$row['actor_user_id']]) => ['kind' => 'user', 'id' => $row['actor_user_id'], 'label' => $row['actor']['label'], 'role' => $row['actor']['role']],
                default => ['kind' => 'patient', 'id' => null, 'label' => null, 'role' => null],
            },
            'thing' => ['kind' => $kind, 'id' => $isNamed ? $row['subject_id'] : null],
            'reason' => $isOpen && AuditThings::showsReason($kind, $row['action']) && ! self::names([$row['reason']], $hidden) ? $row['reason'] : null,
            'hasReason' => $isOpen && $row['reason'] !== null,
            'changes' => $isOpen ? array_map(static fn (array $change): array => self::names([$change['before'], $change['after']], $hidden)
                ? ['field' => $change['field'], 'kind' => 'hidden', 'before' => null, 'after' => null] : $change, $row['changes']) : [],
        ];
    }

    /**
     * @param  list<mixed>  $values
     * @param  array<string, true>  $hidden
     */
    private static function names(array $values, array $hidden): bool
    {
        return array_intersect_key(array_fill_keys(self::uuids($values), true), $hidden) !== [];
    }

    /**
     * @param  list<AuditFound>  $rows
     * @return list<string>
     */
    private function idsIn(array $rows): array
    {
        return self::uuids(array_map(static fn (array $row): array => [$row['subject_id'], $row['actor_user_id'], $row['reason'], array_column($row['changes'], 'before'), array_column($row['changes'], 'after')], $rows));
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string> every uuid in them, however deep, in small letters
     */
    private static function uuids(array $values): array
    {
        preg_match_all(self::UUID, json_encode($values, JSON_THROW_ON_ERROR), $found);

        return array_values(array_unique(array_map(strtolower(...), $found[0])));
    }
}
