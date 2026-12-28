<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Support\Actions\Texts\ListTexts;
use App\Modules\Support\Actions\Texts\PublishText;
use App\Modules\Support\Actions\Texts\ReadText;
use App\Modules\Support\Actions\Texts\RestoreText;
use App\Modules\Support\Actions\Texts\SaveText;
use App\Modules\Support\Http\Requests\PublishTextRequest;
use App\Modules\Support\Http\Requests\SaveTextRequest;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-37, the words of our messages (plan-WP-15 decision 19): a content editor writes a draft, an admin publishes it. `{text}` is the
 * id of any version of a text; its page shows the key and channel in both languages. Every write sends the `version` of the page and
 * leads back to it (303); an old one is refused with 409 (StaleWrite).
 */
final class MessageTextController
{
    public function index(Request $request, ListTexts $texts): Response
    {
        return Inertia::render('admin/message-texts/index', ['rows' => $texts->handle($request), 'areaKeys' => $texts->areas()]);
    }

    public function show(Request $request, ReadText $read, string $text): Response
    {
        return Inertia::render('admin/message-texts/show', $read->handle(strtolower($text), self::staff($request)->can(SupportPermissions::TEXTS_PUBLISH)));
    }

    public function save(SaveTextRequest $request, SaveText $save, string $text): RedirectResponse
    {
        $save->handle(self::staff($request), strtolower($text), $request->title(), $request->body(), ETag::sent($request));

        return self::done('saved', $text);
    }

    public function publish(PublishTextRequest $request, PublishText $publish, string $text): RedirectResponse
    {
        $publish->handle(self::staff($request), strtolower($text), ETag::sent($request), $request->acceptedParts());

        return self::done('published', $text);
    }

    public function restore(PublishTextRequest $request, RestoreText $restore, string $text): RedirectResponse
    {
        $restore->handle(self::staff($request), strtolower($text), ETag::sent($request), $request->acceptedParts());

        return self::done('restored', $text);
    }

    private static function done(string $what, string $text): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("message_texts.toast.{$what}")]);

        return new RedirectResponse(PublicUrl::to('/admin/message-texts/'.strtolower($text)), 303);
    }

    private static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
