<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Incidents;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentReaders;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Support\Support\LoginNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The incidents this login may read, the newest first (AD-29): without a patient and without a word of what happened. */
final class ListIncidents
{
    public function __construct(private readonly IncidentReaders $readers) {}

    /** @return Paginated<array{id: string, number: string, kind: string, severity: string, state: string, createdAt: string, investigator: string|null, isSelfClosed: bool, url: string}> */
    public function handle(User $staff, Request $request, string $base): Paginated
    {
        $page = ListQuery::from($request)->filters([
            'state' => 'status',
            'severity' => 'severity',
            'mine' => fn (Builder $query, string $on): Builder => $query->where('investigator_id', $on === '1' ? $staff->id : throw InvalidListQuery::filter('mine', 'Only 1.')),
            'waits' => fn (Builder $query, string $on): Builder => $on === '1' ? self::waiting($query) : throw InvalidListQuery::filter('waits', 'Only 1.'),
        ])->defaultSort('-created_at')->pages($this->readers->readable($staff));
        $names = LoginNames::of(array_column($page->data, 'investigator_id'));
        $selfClosed = self::selfClosed($page->data);

        return $page->through(static fn (Incident $one): array => [
            'id' => $one->id,
            'number' => $one->number,
            'kind' => $one->category,
            'severity' => $one->severity,
            'state' => $one->status,
            'createdAt' => $one->created_at->toIso8601ZuluString(),
            'investigator' => $names[$one->investigator_id] ?? null,
            'isSelfClosed' => isset($selfClosed[$one->id]),
            'url' => "{$base}/{$one->id}",
        ]);
    }

    /**
     * Severe, and nobody has it yet: what stands on the desk.
     *
     * @param  Builder<covariant Model>  $query
     * @return Builder<covariant Model>
     */
    public static function waiting(Builder $query): Builder
    {
        return $query->where('status', 'reported')->whereIn('severity', IncidentSeverity::atOnce());
    }

    /**
     * @param  list<Incident>  $incidents
     * @return array<string, true> those that whoever reported them has closed
     */
    public static function selfClosed(array $incidents): array
    {
        $closed = array_filter($incidents, static fn (Incident $one): bool => $one->status === 'closed');
        if ($closed === []) {
            return [];
        }
        $rows = DB::table('incident_events as e')->join('incidents as i', 'i.id', '=', 'e.incident_id')->whereIn('i.id', array_column($closed, 'id'))
            ->whereRaw('e.seq = (SELECT max(l.seq) FROM incident_events l WHERE l.incident_id = i.id)')->whereColumn('e.by_user_id', 'i.reported_by')->pluck('i.id')->all();

        return array_fill_keys(array_map(strval(...), $rows), true);
    }
}
