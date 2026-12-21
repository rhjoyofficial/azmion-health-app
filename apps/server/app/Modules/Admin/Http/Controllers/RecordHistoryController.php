<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Audit\AuditTrailReader;
use App\Core\Http\ListQuery;
use App\Core\Ui\RecordHistoryPage;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use App\Modules\Admin\Support\RuleDataPages;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The history pages of a rule data version, a coverage area and a website entry (plan-WP-09 decision 48). Who may
 * call: each route carries the key its record's own page asks (`admin.clinical_rules.read`, `admin.areas.manage`,
 * `admin.web_pages.edit`), checked before the record is read: the ids are plain route parameters, so no model
 * binding answers first (an area's binding would say 404 to a login without the key, decision 23). A version is found
 * under its own kind only (the route's `ruleKind` default; 404 otherwise, C-15); an area and an entry through the
 * same visibleTo() scope as their own pages.
 */
final class RecordHistoryController
{
    public function __construct(private readonly AuditTrailReader $trail) {}

    public function ruleSet(Request $request, string $set): Response
    {
        $version = RuleDataPages::set(RuleDataPages::kind($request->route()?->defaults['ruleKind'] ?? null), $set);
        $back = '/admin/rule-data/'.RuleDataPages::WORDS[$version->kind->value].'/'.$version->id;

        return RecordHistoryPage::render('rule_set', $version->title, $this->trail->forModel($version, ListQuery::from($request)), $back);
    }

    public function area(Request $request, string $area): Response
    {
        $found = Area::query()->visibleTo($request->user())->findOrFail(strtolower($area));
        $name = app()->getLocale() === 'bn' ? $found->name_bn : $found->name_en;

        return RecordHistoryPage::render('area', (string) $name, $this->trail->forModel($found, ListQuery::from($request)), '/admin/areas');
    }

    public function cmsEntry(Request $request, string $entry): Response
    {
        $found = CmsEntry::query()->visibleTo($request->user())->findOrFail(strtolower($entry));
        $title = CmsEntryVersion::query()->where('entry_id', $found->id)->orderByDesc('version')->value('title');

        return RecordHistoryPage::render(
            'cms_entry',
            is_string($title) ? $title : $found->slug,
            $this->trail->forModel($found, ListQuery::from($request)),
            '/admin/cms/entries/'.$found->id,
        );
    }
}
