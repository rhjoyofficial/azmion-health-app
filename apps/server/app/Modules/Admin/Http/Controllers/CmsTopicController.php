<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Ui\Words;
use App\Modules\Admin\Actions\DeleteCmsTopic;
use App\Modules\Admin\Actions\SaveCmsTopic;
use App\Modules\Admin\Actions\SetCmsEntryTopics;
use App\Modules\Admin\Http\Requests\Cms\DeleteCmsTopicRequest;
use App\Modules\Admin\Http\Requests\Cms\SaveCmsTopicRequest;
use App\Modules\Admin\Http\Requests\Cms\SetCmsEntryTopicsRequest;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsTopic;
use App\Modules\Admin\Support\CmsPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Blog topics (plan-WP-10 decision 22a): the list, a topic's three writes, and the topics of one post. Who:
 * `admin.web_pages.edit` (CE, ADM) on every route (the `can:` of the route, before any row is read; then the row is read
 * through visibleTo). Every write answers 303 back to its page with a toast.
 */
final class CmsTopicController
{
    public function index(Request $request, CmsPages $pages): Response
    {
        return Inertia::render('admin/cms/topics', $pages->topics($request->user()));
    }

    public function store(SaveCmsTopicRequest $request, SaveCmsTopic $save): RedirectResponse
    {
        $save->create($request->newTopic());

        return $this->done('admin_cms.toast.topic_created');
    }

    public function update(SaveCmsTopicRequest $request, SaveCmsTopic $save, string $topic): RedirectResponse
    {
        $save->change($this->topic($request, $topic)->id, $request->changes(), $request->version());

        return $this->done('admin_cms.toast.topic_saved');
    }

    public function destroy(DeleteCmsTopicRequest $request, DeleteCmsTopic $delete, string $topic): RedirectResponse
    {
        $delete->handle($this->topic($request, $topic)->id, $request->version());

        return $this->done('admin_cms.toast.topic_deleted');
    }

    /** PUT /admin/cms/entries/{entry}/topics: 404 for an entry that is no post. */
    public function setForEntry(SetCmsEntryTopicsRequest $request, SetCmsEntryTopics $set, string $entry): RedirectResponse
    {
        $post = CmsEntry::query()->visibleTo($request->user())->where('kind', 'post')->findOrFail(strtolower($entry));
        $set->handle($post->id, $request->topicIds(), $request->version());

        return $this->done('admin_cms.toast.topics_saved');
    }

    /** The topic of the route, through the scope that says who reaches it; 404 when there is none. */
    private function topic(Request $request, string $id): CmsTopic
    {
        return CmsTopic::query()->visibleTo($request->user())->findOrFail(strtolower($id));
    }

    private function done(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return back(303);
    }
}
