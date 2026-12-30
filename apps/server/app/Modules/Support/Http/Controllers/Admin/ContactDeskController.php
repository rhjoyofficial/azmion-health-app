<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Actions\Contact\ContactDesk;
use App\Modules\Support\Actions\Contact\ListContactMessages;
use App\Modules\Support\Actions\Contact\MakeComplaintOf;
use App\Modules\Support\Actions\Contact\MoveContactMessage;
use App\Modules\Support\Actions\Contact\ShowContactMessage;
use App\Modules\Support\Actions\Contact\WriteContactMessage;
use App\Modules\Support\Http\Requests\ContactStepRequest;
use App\Modules\Support\Http\Requests\FileComplaintRequest;
use App\Modules\Support\Http\Requests\SeenRequest;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\ContactReaders;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The messages of the contact page for our people (plan-WP-15 decision 32). Who reads which one is asked by the Actions (ContactReaders). */
final class ContactDeskController
{
    private const string BASE = '/admin/support/contact';

    private const int SHORTEST_SEARCH = 2;

    public function index(Request $request, #[CurrentUser] User $staff, ListContactMessages $messages): Response
    {
        $found = $messages->handle($staff, $request);

        return AuthPages::render('admin/support/contact', [
            'list' => $found['list']->toArray(), 'urgent' => $found['urgent'], 'videos' => $found['videos'], 'topics' => WriteContactMessage::TOPICS,
        ]);
    }

    public function show(Request $request, string $message, #[CurrentUser] User $staff, ShowContactMessage $show): Response
    {
        $id = strtolower($message);
        $case = $show->handle($staff, $id);
        $url = self::BASE."/{$id}";
        $asked = $request->query('doctor');
        $isAsking = $case['may']['complaint'] && is_string($asked) && mb_strlen(trim($asked)) >= self::SHORTEST_SEARCH;

        return AuthPages::render('admin/support/contact-message', [
            'message' => $case,
            'topics' => FileComplaintRequest::TOPICS,
            'colleagues' => $case['may']['complaint'] ? $show->colleagues($staff) : [],
            // Null: nobody has asked for a doctor yet.
            'doctors' => $isAsking ? $show->doctors($asked) : null,
            'urls' => array_map(fn (string $step): string => "{$url}/{$step}", [
                'take' => 'take', 'seen' => 'seen', 'handOver' => 'hand-over', 'complaint' => 'complaint', 'done' => 'done', 'spam' => 'spam', 'number' => 'number',
            ]),
            'listUrl' => self::BASE,
        ]);
    }

    public function take(string $message, #[CurrentUser] User $staff, MoveContactMessage $move): RedirectResponse
    {
        $move->take($staff, strtolower($message));

        return self::back($staff, $message, 'taken');
    }

    public function seen(SeenRequest $request, string $message, #[CurrentUser] User $staff, SeeAlarm $see, ContactDesk $desk): RedirectResponse
    {
        $see->handle($staff, $desk->find($staff, strtolower($message)), $request->shown());

        return self::back($staff, $message, 'seen');
    }

    public function handOver(string $message, #[CurrentUser] User $staff, MoveContactMessage $move): RedirectResponse
    {
        $move->handOver($staff, strtolower($message));

        return self::back($staff, $message, 'handed_over');
    }

    public function done(ContactStepRequest $request, string $message, #[CurrentUser] User $staff, MoveContactMessage $move): RedirectResponse
    {
        $move->done($staff, strtolower($message), $request->note());

        return self::back($staff, $message, 'done');
    }

    public function spam(ContactStepRequest $request, string $message, #[CurrentUser] User $staff, MoveContactMessage $move): RedirectResponse
    {
        $move->spam($staff, strtolower($message), $request->note());

        return self::back($staff, $message, 'spam');
    }

    /** To the new complaint, for whoever may read it; the medical lead may just have given it to the admins. */
    public function complaint(ContactStepRequest $request, string $message, #[CurrentUser] User $staff, MakeComplaintOf $make, ComplaintReaders $readers): RedirectResponse
    {
        $complaint = $make->handle($staff, strtolower($message), $request->topic(), $request->boolean('clinical'), $request->id('doctor'), $request->id('about'));
        self::toast('complaint');

        return redirect()->to(PublicUrl::to($readers->readable($staff)->whereKey($complaint->id)->exists() ? "/admin/complaints/{$complaint->id}" : self::BASE), 303);
    }

    public function number(string $message, #[CurrentUser] User $staff, ShowContactMessage $show): JsonResponse
    {
        return new JsonResponse(['phone' => $show->number($staff, strtolower($message))]);
    }

    private static function back(User $staff, string $message, string $toast): RedirectResponse
    {
        self::toast($toast);
        $id = strtolower($message);

        return redirect()->to(PublicUrl::to(self::BASE.(resolve(ContactReaders::class)->readable($staff)->whereKey($id)->exists() ? "/{$id}" : '')), 303);
    }

    private static function toast(string $toast): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("contact_desk.toast.{$toast}")]);
    }
}
