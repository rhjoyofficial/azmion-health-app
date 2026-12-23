<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lists of "My data rights" (plan-WP-08 decisions 29 and 49, PA-97): the people the viewer may ask for (the own
 * person, each dependant managed, and a dependant removed inside the restore window), and the requests about them. For
 * a removed dependant only its export requests show, past the window only one that operations opened (review RW8D1, H1);
 * nobody else's request ever does. A dependant who is switched off (CR-28) is nobody one may ask for; of their requests
 * only the accepted deletion shows. The same rules as PersonAccess (Scope::Manage, Scope::RemovedRecord and
 * Scope::SwitchedOffRecord) and FormerFamily, written as SQL so a list is one query.
 */
final class DataRightsLists
{
    private const int PEOPLE = 50;

    /** The viewer (one placeholder) is a live managing adult of the group this person is a dependant of. */
    private const string MANAGES = <<<'SQL'
        EXISTS (
            SELECT 1 FROM family_members d
            JOIN family_members m ON m.family_group_id = d.family_group_id
            JOIN persons mp ON mp.id = m.person_id
            WHERE d.person_id = persons.id AND d.member_role = 'dependant' AND d.left_at IS NULL
              AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants
              AND mp.user_id = ? AND mp.erased_at IS NULL
        )
        SQL;

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings, private readonly FormerFamily $former) {}

    /** @return list<array{personId: string, name: string, removed: bool}> the own person, the dependants by name, then the removed */
    public function people(User $viewer): array
    {
        $people = Person::query()->where(fn (Builder $query) => $this->live($query, $viewer)->orWhere(fn (Builder $removed) => $this->removed($removed, $viewer)))
            ->orderByRaw('(deleted_at IS NOT NULL)')->orderByRaw('(user_id IS NOT DISTINCT FROM ?) DESC', [$viewer->id])
            ->orderBy('display_name')->orderBy('id')->limit(self::PEOPLE)->get(['id', 'display_name', 'deleted_at']);

        return array_values($people->map(fn (Person $person): array => [
            'personId' => $person->id, 'name' => $person->display_name, 'removed' => $person->deleted_at !== null,
        ])->all());
    }

    /**
     * The names of the dependants the viewer alone could keep now: the question of DeletionChecks::keepers() without the
     * viewer. If the viewer asks for the deletion of their own account, these must be settled first (the "two waits").
     * A dependant who is switched off counts.
     *
     * @return list<string> by name
     */
    public function soleManagerOf(User $viewer): array
    {
        $open = SwitchedOff::openSql('op');

        return array_values(Person::query()->whereNull('persons.user_id')->whereNull('persons.deleted_at')->whereNull('persons.erased_at')
            ->whereRaw(self::MANAGES, [$viewer->id])
            ->whereRaw(<<<SQL
                NOT EXISTS (
                    SELECT 1 FROM family_members d
                    JOIN family_members o ON o.family_group_id = d.family_group_id
                    JOIN persons op ON op.id = o.person_id
                    JOIN users ou ON ou.id = op.user_id
                    WHERE d.person_id = persons.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                      AND o.member_role IN ('holder', 'adult') AND o.left_at IS NULL AND o.can_manage_dependants
                      AND ou.id <> ? AND ou.status = 'active' AND {$open}
                      AND NOT EXISTS (SELECT 1 FROM phone_change_requests move WHERE move.user_id = ou.id AND move.method = 'support_check' AND move.status IN ('pending', 'verified'))
                )
                SQL, [$viewer->id])
            ->orderBy('display_name')->orderBy('id')->limit(self::PEOPLE)->pluck('display_name')->map(strval(...))->all());
    }

    /**
     * The requests about the people the viewer may ask for, newest first.
     *
     * @return Paginated<DataRightsRequest>
     */
    public function requests(User $viewer, ListQuery $list): Paginated
    {
        $query = DataRightsRequest::query()->where(function (Builder $requests) use ($viewer): void {
            $requests->whereIn('person_id', $this->live(Person::query(), $viewer)->select('id'))
                ->orWhere(fn (Builder $deletions) => $deletions->where('type', 'deletion')->where('status', 'switched_off')
                    ->whereIn('person_id', Person::query()->whereNull('persons.user_id')->whereNull('persons.deleted_at')->whereNull('persons.erased_at')
                        ->whereRaw(self::MANAGES, [$viewer->id])->select('id')))
                ->orWhere(fn (Builder $exports) => $exports->where('type', 'export')->whereIn('person_id', $this->removed(Person::query(), $viewer)->select('id')))
                ->orWhere(fn (Builder $exports) => $exports->where('type', 'export')->where('origin', 'operations')
                    ->whereIn('person_id', $this->former->managedBy(Person::query(), $viewer)->select('id')));
        });

        return $list->sorts('created_at')->cursor($query);
    }

    /**
     * The requests about one person the viewer was let through to (BindDataSubject): a removed dependant's exports only, and
     * past the restore window only what operations opened. Of a dependant who is switched off only the accepted deletion.
     *
     * @return Paginated<DataRightsRequest>
     */
    public function requestsOf(Person $person, ListQuery $list): Paginated
    {
        $query = DataRightsRequest::query()->where('person_id', $person->id)
            ->when(SwitchedOff::requestsOf([$person->id]) !== [], fn (Builder $requests) => $requests->where('type', 'deletion')->where('status', 'switched_off'))
            ->when($person->deleted_at !== null, fn (Builder $requests) => $requests->where('type', 'export'))
            ->when($person->deleted_at !== null && ! CarbonImmutable::parse($person->deleted_at)->greaterThan($this->windowStart()),
                fn (Builder $requests) => $requests->where('origin', 'operations'));

        return $list->sorts('created_at')->cursor($query);
    }

    /**
     * @param  Builder<Person>  $people
     * @return Builder<Person>
     */
    private function live(Builder $people, User $viewer): Builder
    {
        return $people->whereRaw(SwitchedOff::openSql('persons'))
            ->where(fn (Builder $query) => $query->where('persons.user_id', $viewer->id)->orWhereRaw(self::MANAGES, [$viewer->id]));
    }

    /**
     * @param  Builder<Person>  $people
     * @return Builder<Person>
     */
    private function removed(Builder $people, User $viewer): Builder
    {
        return $this->former->managedBy($people->where('persons.deleted_at', '>', $this->windowStart()->format('Y-m-d H:i:s.uP')), $viewer);
    }

    /** Whoever was removed after this moment is inside the restore window. */
    private function windowStart(): CarbonImmutable
    {
        return $this->clock->now()->subDays($this->settings->int('accounts.dependant_restore_days'));
    }
}
