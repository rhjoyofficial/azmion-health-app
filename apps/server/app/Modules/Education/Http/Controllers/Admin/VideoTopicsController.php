<?php

declare(strict_types=1);

namespace App\Modules\Education\Http\Controllers\Admin;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Education\Actions\Topics\ChangeTopic;
use App\Modules\Education\Actions\Topics\CreateTopic;
use App\Modules\Education\Http\Requests\Admin\TopicRequest;
use App\Modules\Education\Support\TopicsPage;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** The topics of the videos (plan-WP-23 "Routes", topics). The two keys of the route are the whole right (VideoKeys::TOPICS). */
final class VideoTopicsController
{
    public function index(): Response
    {
        return Inertia::render('admin/videos/topics', TopicsPage::props());
    }

    public function store(TopicRequest $request, CreateTopic $create): RedirectResponse
    {
        $create->handle(['key' => (string) $request->text('key'), ...$request->values()]);

        return self::page();
    }

    public function update(TopicRequest $request, string $topic, ChangeTopic $change): RedirectResponse
    {
        $change->handle($topic, [...$request->values(), 'is_active' => $request->boolean('is_active')], ETag::sent($request));

        return self::page();
    }

    private static function page(): RedirectResponse
    {
        return redirect()->to(PublicUrl::to(TopicsPage::PATH), 303);
    }
}
