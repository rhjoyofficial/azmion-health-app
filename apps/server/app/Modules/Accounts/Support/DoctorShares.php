<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The shares of a person with doctors, for the module that owns the shared items (plan-WP-18, "Step 0: for the lead",
 * points 1 and 7): ids in, plain values out, so that module names neither our models nor our tables. A new share is
 * written by GrantAccess.
 *
 * It asks nobody's right: the caller has asked for Scope::Manage before it lists or ends a share. Whether a doctor may
 * open one item is PersonAccess's answer; liveSql() repeats its conditions for a list, here and nowhere else
 * (DoctorSharesTest holds the two together).
 */
final class DoctorShares
{
    /** For code outside Accounts that has to name the table of the grants and never asks it (AccessGrantsTest). */
    public const string TABLE = 'access_grants';

    /** "My shares" shows a share for this long after its end (plan-WP-18 decision 41). */
    public const int ENDED_DAYS = 30;

    /** "Extend" stops a share and gives the next one in one transaction: a gap up to this long is no end. */
    private const int EXTENDED_WITHIN_SECONDS = 5;

    private const string TIME = 'Y-m-d H:i:s.uP';

    public function __construct(
        private readonly RevokeAccess $revoke,
        private readonly AccessLogger $log,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * "This doctor holds a live share of this item" as an SQL condition for a list. Its three placeholders take liveValues().
     * What only the owner of the items knows (deleted, hidden) is the caller's to add.
     *
     * @param  literal-string  $person  the person id: a column or a placeholder, written in the code
     * @param  literal-string  $item  the item id, the same way
     * @return literal-string
     */
    public static function liveSql(string $person, string $item): string
    {
        return 'EXISTS (SELECT 1 '.self::liveFrom($person, $item).')';
    }

    /**
     * The last moment of that share, NULL when there is none; the placeholders are those of liveSql().
     *
     * @param  literal-string  $person
     * @param  literal-string  $item
     * @return literal-string
     */
    public static function liveUntilSql(string $person, string $item): string
    {
        return '(SELECT max(share.valid_until) '.self::liveFrom($person, $item).')';
    }

    /** @return list<string> the values of one liveSql() or liveUntilSql(), for the login of a doctor */
    public function liveValues(User $doctor): array
    {
        $now = $this->clock->now()->format(self::TIME);

        return [$doctor->id, $now, $now];
    }

    /**
     * What is shared with doctors now, the soonest end first, then by the doctor's name.
     *
     * @return list<DoctorShare>
     */
    public function live(string $personId): array
    {
        return $this->list($personId, 'over_at > ?', [$this->clock->now()], 'over_at, d.full_name, shown.id');
    }

    /**
     * What ended in the last ENDED_DAYS days, stopped or run out, the newest end first.
     *
     * @return list<DoctorShare>
     */
    public function ended(string $personId): array
    {
        $now = $this->clock->now();

        return $this->list($personId, 'over_at <= ? AND over_at > ?', [$now, $now->subDays(self::ENDED_DAYS)], 'over_at DESC, shown.id');
    }

    /**
     * What has become of the share that had this id: the live share of the same doctor and item, or the last one that ended,
     * however long ago; null when this person never had such a share. "Extend" gives a share a new id, and a page that is still
     * open holds the old one.
     */
    public function standing(string $personId, string $grantId): ?DoctorShare
    {
        $asked = self::asked($personId, $grantId);

        return $asked === null ? null : $this->list(
            $personId,
            'shown.grantee_id = ? AND shown.scope = ? AND shown.item_id IS NOT DISTINCT FROM ?',
            [$asked->grantee_id, $asked->scope, $asked->item_id],
            'over_at DESC, shown.id DESC',
        )[0] ?? null;
    }

    /**
     * Ends whatever is live of the doctor and item of the share that had this id: a stop from an old page is a stop.
     *
     * @return int|null how many; null when this person never had such a share
     */
    public function endStanding(string $personId, string $grantId, ?string $reason = null): ?int
    {
        $asked = self::asked($personId, $grantId);

        return $asked === null ? null
            : $this->end($personId, ['grantee_id' => $asked->grantee_id, 'scope' => $asked->scope, 'item_id' => $asked->item_id], $reason);
    }

    /** Ends every live share of one item. @return int how many */
    public function endOfItem(string $personId, string $itemId, ?string $reason = null): int
    {
        return Str::isUuid($itemId) ? $this->end($personId, ['item_id' => $itemId], $reason) : 0;
    }

    /** Ends every live share with one doctor, whatever was shared. @return int how many */
    public function endOfDoctor(string $personId, string $doctorId, ?string $reason = null): int
    {
        return Str::isUuid($doctorId) ? $this->end($personId, ['grantee_id' => $doctorId], $reason) : 0;
    }

    /** Ends one live share (DoctorShare::$id); false when this person has no such share. */
    public function endOne(string $personId, string $grantId, ?string $reason = null): bool
    {
        return Str::isUuid($grantId) && $this->end($personId, ['id' => $grantId], $reason) === 1;
    }

    /**
     * Gives one live share an earlier end; an end that is not ahead any more stops it now. Never a later one: that is GrantAccess, which
     * asks for the right.
     *
     * @return bool false when this person has no such live share, or it ends before that anyway
     */
    public function endEarlier(string $personId, string $grantId, CarbonImmutable $end, string $reason): bool
    {
        $now = $this->clock->now();
        if ($end->lessThanOrEqualTo($now)) {
            return $this->endOne($personId, $grantId, $reason);
        }

        return DB::transaction(function () use ($personId, $grantId, $end, $reason, $now): bool {
            $grant = self::asked($personId, $grantId);
            $at = $end->utc()->format(self::TIME);
            $changed = $grant === null ? 0 : AccessGrant::query()->whereKey($grant->id)->whereNull('revoked_at')->where('valid_until', '>', $at)
                ->update(['valid_until' => $at, 'updated_at' => $now->utc()->format(self::TIME)]);
            if ($grant === null || $changed === 0) {
                return false;
            }
            $this->audit->audit('access_grant.shortened', $grant, ['valid_until' => $grant->valid_until?->toIso8601ZuluString('microsecond')],
                ['valid_until' => $end->toIso8601ZuluString('microsecond')], $reason);

            return true;
        });
    }

    /** The access-log row of a page that lists what a person shared: its subject is the person, whose model only we may hold. */
    public function logListRead(string $personId, AccessBasis $basis): void
    {
        $this->log->log($personId, Person::query()->select('id')->findOrFail($personId), $basis);
    }

    /** The doctor share of this person that has or had this id, live or over. */
    private static function asked(string $personId, string $grantId): ?AccessGrant
    {
        return Str::isUuid($personId) && Str::isUuid($grantId)
            ? AccessGrant::query()->where('person_id', $personId)->where('source', 'doctor_share')->whereKey($grantId)->first()
            : null;
    }

    /**
     * One that starts later counts too: a stop leaves nothing that opens by itself. One that has run out stays as it ended.
     *
     * @param  array<string, string|null>  $which  columns and their values
     */
    private function end(string $personId, array $which, ?string $reason): int
    {
        if (! Str::isUuid($personId)) {
            return 0;
        }

        return DB::transaction(fn (): int => AccessGrant::query()->where('person_id', $personId)->where('source', 'doctor_share')->where($which)
            ->whereNull('revoked_at')->where('valid_until', '>', $this->clock->now()->format(self::TIME))->orderBy('id')->get()
            ->filter(fn (AccessGrant $grant): bool => $this->revoke->handle(null, $grant, $reason))->count());
    }

    /**
     * @param  literal-string  $person
     * @param  literal-string  $item
     * @return literal-string
     */
    private static function liveFrom(string $person, string $item): string
    {
        return "FROM access_grants share
            JOIN persons share_p ON share_p.id = share.person_id
            JOIN doctors share_d ON share_d.id = share.grantee_id
            JOIN users share_u ON share_u.id = share_d.user_id
            WHERE share.person_id = {$person} AND share.item_id = {$item} AND share.scope = 'vault_item'
              AND share.source = 'doctor_share' AND share.grantee_type = 'doctor'
              AND share_d.user_id = ? AND share_d.status = 'approved' AND share_u.status = 'active'
              AND share.revoked_at IS NULL AND share.valid_from <= ? AND share.valid_until > ?
              AND ".SwitchedOff::openSql('share_p');
    }

    /**
     * The shares of a person, an extended one as ONE from its first day on: its rows follow each other without a gap (a run),
     * and the newest row speaks for the run. So the row that "Extend" replaced is never shown as ended, and the list never
     * says that a doctor saw a paper for a shorter time than they did.
     *
     * @param  literal-string  $which  a condition on over_at, the real end, or on a column of `shown`
     * @param  list<CarbonImmutable|string|null>  $values  its values
     * @param  literal-string  $order
     * @return list<DoctorShare>
     */
    private function list(string $personId, string $which, array $values, string $order): array
    {
        if (! Str::isUuid($personId)) {
            return [];
        }
        $gap = self::EXTENDED_WITHIN_SECONDS;
        $present = SwitchedOff::presentSql('by_person');
        /** @var list<object{id: string, grantee_id: string, full_name: ?string, title: ?string, bmdc_number: ?string, scope: string, item_id: ?string, granted_by: string, display_name: ?string, started_at: string, valid_until: string, over_at: string}> $rows */
        $rows = DB::select(<<<SQL
            WITH share AS (
                SELECT g.*, least(g.revoked_at, g.valid_until) AS over_at,
                    lag(least(g.revoked_at, g.valid_until)) OVER (PARTITION BY g.grantee_id, g.scope, g.item_id ORDER BY g.valid_from, g.id) AS over_before
                FROM access_grants g WHERE g.person_id = ? AND g.source = 'doctor_share'
            ), run AS (
                SELECT share.*, count(*) FILTER (WHERE over_before IS NULL OR valid_from > over_before + interval '{$gap} seconds')
                    OVER (PARTITION BY grantee_id, scope, item_id ORDER BY valid_from, id) AS run_no
                FROM share
            ), shown AS (
                SELECT DISTINCT ON (grantee_id, scope, item_id, run_no) run.*, min(valid_from) OVER (PARTITION BY grantee_id, scope, item_id, run_no) AS started_at
                FROM run ORDER BY grantee_id, scope, item_id, run_no, valid_from DESC, id DESC
            )
            SELECT shown.id, shown.grantee_id, d.full_name, d.title, d.bmdc_number, shown.scope, shown.item_id, shown.granted_by, by_person.display_name,
                shown.started_at, shown.valid_until, shown.over_at
            FROM shown
            LEFT JOIN doctors d ON d.id = shown.grantee_id
            LEFT JOIN persons by_person ON by_person.user_id = shown.granted_by AND {$present}
            WHERE {$which} ORDER BY {$order}
            SQL, [$personId, ...array_map(fn (CarbonImmutable|string|null $value): ?string => $value instanceof CarbonImmutable ? $value->format(self::TIME) : $value, $values)]);

        $now = $this->clock->now();
        $time = fn (string $at): CarbonImmutable => CarbonImmutable::parse($at)->utc();

        return array_map(fn (object $row): DoctorShare => new DoctorShare(
            $row->id,
            $row->grantee_id,
            $row->title,
            $row->full_name,
            $row->bmdc_number,
            $row->scope,
            $row->item_id,
            $row->granted_by,
            $row->display_name,
            $time($row->started_at),
            $time($row->valid_until),
            $time($row->over_at)->greaterThan($now) ? null : $time($row->over_at),
        ), $rows);
    }
}
