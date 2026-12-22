<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\PlaceLegalHold;
use App\Modules\Accounts\Actions\DataRights\ReleaseLegalHold;
use App\Modules\Accounts\Http\Requests\Admin\PlaceLegalHoldRequest;
use App\Modules\Accounts\Http\Requests\Admin\ReleaseLegalHoldRequest;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Accounts\Support\PeopleLists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Legal holds of the admin panel (plan-WP-08 decision 34): the list, live holds first, and the two writes. ADM only. */
final class LegalHoldController
{
    private const string LIST = '/admin/legal-holds';

    public function index(Request $request, AuditActorLabels $labels, LegalHolds $live): Response
    {
        Gate::authorize('viewAny', LegalHold::class);
        // Live holds first, then the newest (the ids are uuidv7, so ListQuery's own tie-break by id is the time).
        $holds = LegalHold::query()->fromSub(DB::table('legal_holds')->select('*')->selectRaw('released_at IS NULL AS live'), 'legal_holds');
        $page = ListQuery::from($request)->defaultSort('-live')->pages($holds);

        $consults = array_values(array_filter(array_map(fn (LegalHold $hold): ?string => $hold->consult_id, $page->data)));
        $personOf = DB::table('consults')->whereIn('id', $consults)->pluck('person_id', 'id');
        $subject = fn (LegalHold $hold): string => (string) ($hold->person_id ?? $personOf[$hold->consult_id] ?? '');
        $held = array_values(array_unique(array_filter(array_map($subject, $page->data))));
        $people = Person::query()->whereIn('id', $held)->pluck('display_name', 'id');
        $holdsOn = $live->countLive($held);
        $staff = [];
        foreach ($page->data as $hold) {
            foreach (array_filter([$hold->placed_by, $hold->released_by]) as $id) {
                $staff[$id] = $id;
            }
        }
        $names = array_combine(array_keys($staff), $labels->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], array_values($staff))));

        return Inertia::render('admin/legal-holds', [
            'holds' => $page->through(fn (LegalHold $hold): array => [
                'holdId' => $hold->id,
                'subject' => [
                    'type' => $hold->person_id !== null ? 'person' : 'consult',
                    'id' => (string) ($hold->person_id ?? $hold->consult_id),
                    'label' => (string) ($people[$subject($hold)] ?? ''),
                ],
                'reason' => $hold->reason,
                'placedByName' => (string) ($names[$hold->placed_by] ?? ''),
                'placedAt' => PeopleLists::iso($hold->placed_at),
                'releasedByName' => $hold->released_by === null ? null : (string) ($names[$hold->released_by] ?? ''),
                'releasedAt' => $hold->released_at === null ? null : PeopleLists::iso($hold->released_at),
                'releaseReason' => $hold->release_reason,
                'otherHoldRemains' => ($holdsOn[$subject($hold)] ?? 0) > ($hold->released_at === null ? 1 : 0),
                'releaseUrl' => $hold->released_at === null ? PublicUrl::to(self::LIST.'/'.$hold->id) : null,
            ])->toArray(),
            'actions' => ['place' => PublicUrl::to(self::LIST)],
        ]);
    }

    public function store(PlaceLegalHoldRequest $request, PlaceLegalHold $place): RedirectResponse
    {
        $place->handle(self::actor($request), $request->on(), $request->subjectId(), (string) $request->input('reason'));

        return self::saved('accounts.admin.toast.hold_placed');
    }

    public function destroy(ReleaseLegalHoldRequest $request, string $hold, ReleaseLegalHold $release): RedirectResponse
    {
        $release->handle(self::actor($request), $hold, (string) $request->input('reason'));

        return self::saved('accounts.admin.toast.hold_released');
    }

    private static function saved(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return new RedirectResponse(PublicUrl::to(self::LIST), 303);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
