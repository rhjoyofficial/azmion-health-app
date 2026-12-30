<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Actions\Chat\AnswerThread;
use App\Modules\Support\Actions\Chat\CloseThread;
use App\Modules\Support\Actions\Chat\ListThreads;
use App\Modules\Support\Actions\Chat\ShowThread;
use App\Modules\Support\Actions\Chat\TakeThread;
use App\Modules\Support\Http\Requests\AnswerThreadRequest;
use App\Modules\Support\Http\Requests\SeenRequest;
use App\Modules\Support\Models\SupportThread;
use App\Modules\Support\Support\OwnSide;
use App\Modules\Support\Support\StaffAlarm;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The conversations for the office (AD-17, plan-WP-15 decisions 21 and 22). The right is asked by the route: operations and admins see all of them. */
final class SupportInboxController
{
    public function index(Request $request, #[CurrentUser] User $staff, ListThreads $threads, StaffAlarm $alarm): Response
    {
        $found = $threads->handle($staff, $request);

        return AuthPages::render('admin/support/index', [
            'list' => $found['list']->toArray(),
            'urgent' => $found['urgent'],
            // In red: at night nobody would hear of a danger word (decision 34).
            'wakesNobody' => $alarm->phones() === [],
            'phonesUrl' => $staff->can('settings.edit') ? '/admin/support/alarm-phones' : null,
        ]);
    }

    public function show(Request $request, string $thread, #[CurrentUser] User $staff, ShowThread $show): Response|RedirectResponse
    {
        $before = $request->query('before');
        try {
            $page = $show->handle($staff, strtolower($thread), is_string($before) ? $before : null);
        } catch (SupportProblem $no) {
            // A notice or an old tab leads here: no page of their own side, but the list, and why.
            Inertia::flash('toast', ['type' => 'error', 'message' => $no->words()]);

            return redirect()->to(PublicUrl::to('/admin/support'), 303);
        }
        $url = "/admin/support/threads/{$page['id']}";

        return AuthPages::render('admin/support/thread', [
            'thread' => $page,
            'urls' => ['take' => "{$url}/take", 'write' => "{$url}/messages", 'close' => "{$url}/close", 'seen' => "{$url}/seen", 'number' => "{$url}/number"],
            'listUrl' => '/admin/support',
        ]);
    }

    public function take(string $thread, #[CurrentUser] User $staff, TakeThread $take): RedirectResponse
    {
        $take->handle($staff, strtolower($thread));

        return self::back($thread, 'taken');
    }

    public function write(AnswerThreadRequest $request, string $thread, #[CurrentUser] User $staff, AnswerThread $answer): RedirectResponse
    {
        $answer->handle($staff, strtolower($thread), $request->body(), $request->shown());

        return self::back($thread, 'answered');
    }

    public function close(string $thread, #[CurrentUser] User $staff, CloseThread $close): RedirectResponse
    {
        $close->handle($staff, strtolower($thread));

        return self::back($thread, 'closed');
    }

    public function seen(SeenRequest $request, string $thread, #[CurrentUser] User $staff, SeeAlarm $see, OwnSide $sides): RedirectResponse
    {
        $case = SupportThread::query()->findOrFail(strtolower($thread));
        $see->handle($staff, $case, $request->shown());
        $back = self::back($thread, 'seen');

        // Seen: from here on it is closed to their own side again.
        return $sides->isOwn($staff, $case->user_id) ? redirect()->to(PublicUrl::to('/admin/support'), 303) : $back;
    }

    public function number(string $thread, #[CurrentUser] User $staff, ShowThread $show): JsonResponse
    {
        return new JsonResponse(['phone' => $show->number($staff, strtolower($thread))]);
    }

    private static function back(string $thread, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("support_office.toast.{$toast}")]);

        return redirect()->back(303, [], PublicUrl::to('/admin/support/threads/'.strtolower($thread)));
    }
}
