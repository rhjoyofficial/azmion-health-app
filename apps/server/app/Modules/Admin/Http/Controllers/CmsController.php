<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\CreateCmsEntry;
use App\Modules\Admin\Actions\PublishCmsVersion;
use App\Modules\Admin\Actions\SaveCmsDraft;
use App\Modules\Admin\Actions\SetCmsEntryOrder;
use App\Modules\Admin\Actions\SetLegalDraft;
use App\Modules\Admin\Actions\UnpublishCmsEntry;
use App\Modules\Admin\Http\Requests\Cms\CreateCmsEntryRequest;
use App\Modules\Admin\Http\Requests\Cms\LegalDraftRequest;
use App\Modules\Admin\Http\Requests\Cms\OrderCmsRequest;
use App\Modules\Admin\Http\Requests\Cms\PublishCmsRequest;
use App\Modules\Admin\Http\Requests\Cms\SaveCmsDraftRequest;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Support\CmsPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-39 pages and AD-40 posts (plan-WP-09 decisions 39 to 43, 42a): the lists, the editor, and its writes. Who:
 * `admin.web_pages.edit` (CE, ADM) on every route (the `can:` of the route, before any entry is read; then the entry
 * is read through CmsEntry::visibleTo). Clearing a legal draft and "Publish as final" also need `settings.edit` and a
 * fresh step-up (checked by their Actions). Every write answers 303 back to its page with a toast; "New" opens the
 * editor of the entry in the staff language.
 */
final class CmsController
{
    public function __construct(private readonly CmsPages $pages) {}

    public function index(Request $request): Response
    {
        $type = $request->route('cmsType') === 'posts' ? 'posts' : 'pages';

        return Inertia::render('admin/cms/index', $this->pages->index($request, $type));
    }

    public function store(CreateCmsEntryRequest $request, CreateCmsEntry $create): RedirectResponse
    {
        $entries = $create->handle(
            (string) $request->validated('kind'),
            (string) $request->validated('slug'),
            (string) $request->validated('titleBn'),
            (string) $request->validated('titleEn'),
            $this->user($request)->id,
        );
        $open = app()->getLocale() === 'bn' ? $entries['bn'] : $entries['en'];
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_cms.toast.created')]);

        return new RedirectResponse(CmsPages::editUrl($open->id), 303);
    }

    public function show(Request $request, string $entry): Response
    {
        return Inertia::render('admin/cms/edit', $this->pages->edit($this->entry($request, $entry), $this->user($request)));
    }

    public function saveVersion(SaveCmsDraftRequest $request, SaveCmsDraft $save, string $entry): RedirectResponse
    {
        $save->handle($this->entry($request, $entry)->id, $request->basedOnVersion(), $request->draft(), $this->user($request)->id);

        return $this->done('admin_cms.toast.saved');
    }

    public function restore(Request $request, SaveCmsDraft $save, string $entry, string $version): RedirectResponse
    {
        $save->restore($this->entry($request, $entry)->id, strtolower($version), $this->user($request)->id);

        return $this->done('admin_cms.toast.restored');
    }

    public function publish(PublishCmsRequest $request, PublishCmsVersion $publish, string $entry): RedirectResponse
    {
        $at = $request->scheduledFor();
        $publish->handle($this->entry($request, $entry)->id, $request->versionId(), $at, $request->asFinal());

        return $this->done($at === null ? 'admin_cms.toast.published' : 'admin_cms.toast.scheduled');
    }

    public function unpublish(Request $request, UnpublishCmsEntry $unpublish, string $entry): RedirectResponse
    {
        $unpublish->handle($this->entry($request, $entry)->id);

        return $this->done('admin_cms.toast.unpublished');
    }

    public function legalDraft(LegalDraftRequest $request, SetLegalDraft $flag, string $entry): RedirectResponse
    {
        $flag->handle($this->entry($request, $entry)->id, $request->set(), $request->reason(), $request->version());

        return $this->done($request->set() ? 'admin_cms.toast.legal_set' : 'admin_cms.toast.legal_cleared');
    }

    public function order(OrderCmsRequest $request, SetCmsEntryOrder $order, string $entry): RedirectResponse
    {
        $order->handle($this->entry($request, $entry)->id, $request->sort(), $request->version());

        return $this->done('admin_cms.toast.order_saved');
    }

    /** The entry of the route, through the scope that says who reaches it; 404 when there is none. */
    private function entry(Request $request, string $id): CmsEntry
    {
        return CmsEntry::query()->visibleTo($request->user())->findOrFail(strtolower($id));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function done(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($toast)]);

        return back(303);
    }
}
