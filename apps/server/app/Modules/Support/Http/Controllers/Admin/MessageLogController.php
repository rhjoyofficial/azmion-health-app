<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Notify\MessageState;
use App\Models\User;
use App\Modules\Support\Actions\Log\ListMessages;
use App\Modules\Support\Actions\Log\NumberSearches;
use App\Modules\Support\Http\Requests\MessageLogSearchRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Which message went, to which masked number, and what became of it; never its words (plan-WP-15 decision 18). A whole number is
 * searched for by POST, so that it stands in no address and no log; the answer leads (303) to the list with the id of the search.
 */
final class MessageLogController
{
    private const string PAGE = '/admin/message-log';

    public function index(Request $request, ListMessages $messages, NumberSearches $searches): Response
    {
        $id = $request->query('search');
        $found = is_string($id) && Str::isUuid($id) ? $searches->find(self::staff($request), $request->session(), strtolower($id)) : null;

        return Inertia::render('admin/message-log/index', [
            // A search that is over shows nothing: the whole list would look like the answer for that number.
            'rows' => $id !== null && $found === null ? null : $messages->handle($request, $found['hash'] ?? null),
            'searchedFor' => $found['masked'] ?? null,
            'isSearchOver' => $id !== null && $found === null,
            'statuses' => array_column(MessageState::cases(), 'value'),
            'templates' => $messages->templates(),
            'reasons' => ListMessages::REASONS,
            'searchUrl' => PublicUrl::to(self::PAGE.'/search'),
            'allUrl' => PublicUrl::to(self::PAGE),
        ]);
    }

    public function search(MessageLogSearchRequest $request, NumberSearches $searches): RedirectResponse
    {
        $id = $searches->open(self::staff($request), $request->session(), $request->phone());

        return new RedirectResponse(PublicUrl::to(self::PAGE).'?search='.$id, 303);
    }

    private static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
