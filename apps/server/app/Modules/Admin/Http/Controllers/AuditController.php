<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Contracts\AuditActorLabels;
use App\Models\User;
use App\Modules\Accounts\Support\PatientIds;
use App\Modules\Admin\Actions\ListRecordingViews;
use App\Modules\Admin\Actions\SearchAudit;
use App\Modules\Admin\Http\Requests\Audit\AuditSearchRequest;
use App\Modules\Admin\Support\Audit\AuditReaders;
use App\Modules\Admin\Support\Audit\AuditSearches;
use App\Modules\Admin\Support\Audit\AuditThings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The audit log of the office (AD-56) and who looked at recordings (plan-WP-24 decisions 18 and 19). A search goes by POST, so that its
 * reason and the ids typed into it stand in no address; the answer leads (303) to the list with the id of the search.
 */
final class AuditController
{
    private const string PAGE = '/admin/audit';

    /** Names to choose from. Everybody else is found by the name in a row. */
    private const int STAFF = 300;

    public function index(Request $request, AuditSearches $searches, SearchAudit $log, AuditReaders $readers, AuditActorLabels $labels, PatientIds $patients): Response
    {
        $reader = self::reader($request);
        $id = $request->query('search');
        $asked = is_string($id) && Str::isUuid($id) ? $searches->find($reader, $request->session(), strtolower($id)) : null;
        // Only a login of the office is named; whatever else was typed stays the id that it was.
        $isOffice = $asked !== null && $asked['actor'] !== null && $patients->office([$asked['actor']]) !== [];

        return Inertia::render('admin/audit/index', [
            'rows' => $asked === null ? null : $log->handle($reader, $asked, ListQuery::from($request))->toArray(),
            'asked' => $asked === null ? null : [...$asked, 'actorName' => $isOffice ? ($labels->labels([['user_id' => (string) $asked['actor'], 'role' => null]])[0] ?? null) : null],
            'isOver' => $id !== null && $asked === null,
            'needsReason' => $readers->isLimited($reader),
            'mostDays' => AuditSearchRequest::MOST_DAYS,
            'kinds' => AuditThings::kinds($readers->isLimited($reader)),
            'staff' => self::staff($labels),
            'searchUrl' => PublicUrl::to(self::PAGE.'/search'),
        ]);
    }

    public function search(AuditSearchRequest $request, AuditSearches $searches): RedirectResponse
    {
        $id = $searches->open(self::reader($request), $request->session(), $request->asked(), $request->reason());

        return new RedirectResponse(PublicUrl::to(self::PAGE).'?search='.$id, 303);
    }

    public function recordings(Request $request, ListRecordingViews $views): Response
    {
        return Inertia::render('admin/audit/recordings', $views->handle(self::reader($request), $request));
    }

    /** @return list<array{id: string, name: string}> by name */
    private static function staff(AuditActorLabels $labels): array
    {
        $ids = array_values(array_map(strval(...), User::query()->where('account_kind', 'staff')->orderBy('id')->limit(self::STAFF)->pluck('id')->all()));
        $names = $labels->labels(array_map(static fn (string $id): array => ['user_id' => $id, 'role' => null], $ids));
        $staff = array_map(static fn (string $id, ?string $name): array => ['id' => $id, 'name' => $name ?? ''], $ids, $names);
        usort($staff, static fn (array $one, array $two): int => strcoll($one['name'], $two['name']));

        return $staff;
    }

    private static function reader(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
