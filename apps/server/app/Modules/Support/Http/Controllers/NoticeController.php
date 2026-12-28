<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Time\Clock;
use App\Core\Ui\UiPreferences;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Notices\ListNotices;
use App\Modules\Support\Actions\Notices\MarkNoticesRead;
use App\Modules\Support\Actions\Notices\NoticeAddresses;
use App\Modules\Support\Actions\Notices\UnreadNotices;
use App\Modules\Support\Http\Requests\ReadNoticesRequest;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Inertia\Response;

/** The notice centre, one page for patients, doctors and staff (plan-WP-15 decision 16; types/notices-pages.d.ts). */
final class NoticeController
{
    public const string UNREAD_HEADER = 'X-Unread-Count';

    /** The first word of the address => the page file, so that each website loads its own frame and words. */
    private const array PAGES = ['app' => 'shared/notices/patient', 'console' => 'shared/notices/console', 'admin' => 'shared/notices/admin'];

    public function index(Request $request, #[CurrentUser] User $reader, ListNotices $list, NoticeAddresses $addresses, UnreadNotices $unread, Clock $clock): Response
    {
        // Before the list is read: a notice that comes in between stays unread when "all" is pressed.
        $asOf = $clock->now();
        /** @var 'app'|'console'|'admin' $surface */
        $surface = $request->segment(1);
        $prefs = UiPreferences::for($request);
        $query = ListQuery::from($request);
        $page = $list->handle($reader, $prefs->lowData() ? $query->defaultLimit($prefs->lowDataPageSize()) : $query);
        $opens = array_values(array_filter($page->data, fn (array $row): bool => $row['opens']));
        $hrefs = $addresses->of($surface, array_column($opens, 'notice'));

        return AuthPages::render(self::PAGES[$surface], [
            'list' => $page->through(fn (array $row): array => [
                'id' => $row['notice']->id,
                // Exact, because the page puts older and newer rows together by it.
                'at' => $row['notice']->created_at->toIso8601ZuluString('microsecond'),
                'title' => $row['notice']->title,
                'body' => $row['body'],
                'href' => $hrefs[$row['notice']->id] ?? null,
                'isRead' => $row['notice']->read_at !== null,
            ])->toArray(),
            'unread' => $unread->count($reader),
            'asOf' => $asOf->toIso8601ZuluString('microsecond'),
            'readUrl' => route("{$surface}.notices.read", [], false),
        ]);
    }

    public function read(ReadNoticesRequest $request, #[CurrentUser] User $reader, MarkNoticesRead $mark, UnreadNotices $unread): PlainResponse
    {
        $ids = $request->ids();
        $ids === null ? $mark->all($reader, $request->upTo()) : $mark->these($reader, $ids);

        return response()->noContent()->header(self::UNREAD_HEADER, (string) $unread->count($reader));
    }
}
