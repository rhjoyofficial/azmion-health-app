<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Settings\Models\SettingChange;
use App\Core\Settings\Models\SettingDefinition;
use App\Models\User;
use App\Modules\Admin\Policies\SettingDefinitionPolicy;
use App\Modules\Admin\Support\SettingPages;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The history of one setting (plan-WP-09 decision 11): every set, clear and cancel, newest first, paginated, with
 * cancelled changes marked and "Use this value again" for someone who may write the key. Values are not masked:
 * whoever may open the history may see them (decision 7).
 */
final class SettingHistoryController
{
    public function __construct(
        private readonly SettingDefinitionPolicy $policy,
        private readonly SettingPages $pages,
    ) {}

    public function __invoke(Request $request, SettingDefinition $setting): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }
        $held = $this->policy->heldKeys($user);

        $page = ListQuery::from($request)
            ->sorts('changed_at')
            ->defaultSort('-changed_at')
            ->pages(SettingChange::query()->where('key', $setting->key));
        /** @var list<SettingChange> $changes */
        $changes = $page->data;
        $rows = $this->pages->historyRows($held, $setting, $changes);

        return Inertia::render('admin/settings/history', [
            'definition' => $this->pages->historyDefinition($setting),
            'history' => ['data' => $rows, 'meta' => $page->meta, 'links' => $page->links],
            'actions' => ['back' => SettingDefinitionPolicy::seesValue($held, $setting) ? SettingPages::showUrl($setting) : SettingPages::listUrl()],
        ]);
    }
}
