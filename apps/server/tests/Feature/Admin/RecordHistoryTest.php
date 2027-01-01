<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Http\PublicUrl;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Models\User;
use App\Modules\Foundation\Models\StaffProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\RuleSetFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The record history pages (plan-WP-09 decision 48, step 4): one GET route per record type, each behind the record's
 * own read right (the key its detail page asks), each answering the `admin/history` page with the subject named, the
 * trail of THAT record only (AuditTrailReader, cursor mode, newest first) and a Back link to the record. There is no
 * generic "trail of any subject" route. The links were dead before step 4: the rule-set page pointed at
 * .../{set}/history (C-15) and the CMS edit page at /admin/cms/entries/{id}/history (E). The audit actions a trail can
 * show have words in both languages (F-4): admin_common.action.<action>.
 */

/** Every audit action written on a record these pages show, by the subject table (the history list names each one). */
const RECORD_HISTORY_ACTIONS = [
    'roles' => ['role.permissions_changed', 'role.duplicated', 'role.deleted'],
    'users' => [
        'staff.invited', 'staff.roles_changed', 'staff.phone_changed', 'staff.invite_reopened',
        'account.locked', 'account.frozen_by_link', 'account.unlocked', 'account.last_admin_frozen',
        'account.first_admin_made', 'account.admin_brought_back',
        'auth.signed_in', 'pin.changed', 'pin.reset', 'pin.set', 'device_session.signed_out_others',
        'user.two_factor_required_changed', 'support.task_queued',
        // WP-08: a patient account, and what a look-up writes on the staff account that made it.
        'account.registered', 'account.signed_out_all', 'identity.nid_limit_hit',
        'patient_lookup.searched', 'patient_lookup.history_read', 'patient_lookup.alert_sent', 'consent_log.searched',
    ],
    'data_rights_requests' => [
        'data_request.created', 'data_request.assigned', 'data_request.updated', 'data_request.cancelled',
        'export.retried', 'export.failed', 'export.downloaded', 'export.ended',
        'deletion.accepted', 'deletion.accept_undone', 'deletion.kept', 'deletion.confirmed_by_person',
        'deletion.last_notice_sent', 'deletion.last_notice_void', 'deletion.stopped', 'deletion.resumed', 'deletion.restored', 'deletion.erased',
    ],
    'staff_profiles' => ['staff.profile_changed', 'staff.bmdc_changed'],
    'rule_sets' => [
        'rule_set.created', 'rule_set.entry_added', 'rule_set.entry_changed', 'rule_set.entry_removed',
        'rule_set.entries_reordered', 'rule_set.entries_imported', 'rule_set.submitted', 'rule_set.sent_back',
        'rule_set.published', 'rule_set.retired',
    ],
    'areas' => ['area.coverage_changed', 'area.updated', 'area.deleted', 'areas.imported'],
    'cms_entries' => [
        'cms.entry_created', 'cms.version_saved', 'cms.version_restored', 'cms.published', 'cms.scheduled',
        'cms.unpublished', 'cms.legal_draft_set', 'cms.legal_draft_cleared', 'cms.order_set', 'cms.schedule_folded',
        'cms.topics_set',
    ],
    // WP-23: a health video.
    'health_videos' => [
        'video.created', 'video.text_changed', 'video.film_arrived', 'video.film_ready', 'video.film_failed',
        'video.film_removed', 'video.film_tried_again', 'video.film_given_up', 'video.cover_changed', 'video.captions_changed',
        'video.website_allowed', 'video.website_refused', 'video.submitted', 'video.taken_back', 'video.approved',
        'video.sent_back', 'video.published', 'video.withdrawn', 'video.unpublished', 'video.deleted',
        'video.person_shown', 'video.files_removed', 'video.website_on', 'video.website_off', 'video.reports_answered',
        'video.source_removed', 'video.taken_off_left', 'video.captions_removed', 'video.cover_reset',
    ],
    // Topics of videos have no history page either; the same reason as the next line.
    'health_video_topics' => ['video_topic.created', 'video_topic.changed'],
    // Blog topics have no history page; their actions are named for the day one shows them (plan-WP-10 decision 22a).
    'cms_topics' => ['cms.topic_created', 'cms.topic_changed', 'cms.topic_deleted'],
];

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** Writes one audit row on $subject now, then moves the clock on a minute (so the trail order is known). */
function recordHistoryAudit(mixed $test, string $action, Model $subject, string $reason): void
{
    app(AuditLogger::class)->audit($action, $subject, [], ['step' => $reason], $reason);
    $test->clock->advance('1 minute');
}

/** @return array<string, mixed> the props of the history page at $url, after checking the component */
function recordHistoryPage(mixed $test, string $url): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/history');
    $test->flushHeaders();

    return $response->json('props');
}

/** @return list<string> the reasons of a trail, in the order shown */
function recordHistoryReasons(array $props): array
{
    return array_column($props['history']['data'], 'reason');
}

/** @return array<string, list<string>> route uri => its `can:` keys, for the five history routes */
function recordHistoryRouteKeys(): array
{
    $keys = [];
    foreach (Route::getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true) && str_ends_with($route->uri(), '/history') && str_starts_with($route->uri(), 'admin/')) {
            $keys[$route->uri()] = array_values(array_map(
                fn (string $m): string => substr($m, 4),
                array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'can:')),
            ));
        }
    }
    ksort($keys);

    return $keys;
}

/** @return list<string> every literal action of an ->audit( call in app/ whose subject a history page shows */
function recordHistoryAuditedActions(): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all('/->audit\(\s*([^,]+?),/s', (string) file_get_contents($file->getPathname()), $calls);
        foreach ($calls[1] as $argument) {
            preg_match_all("/'((?:role|staff|rule_set|area|areas|cms|account|data_request|deletion|export|video|video_topic)\.[a-z_]+)'/", $argument, $literals);
            foreach ($literals[1] as $action) {
                // A CMS picture is written on its file row (decision 42a), not on the entry: not a history subject.
                if (! str_starts_with($action, 'cms.image_')) {
                    $found[$action] = true;
                }
            }
        }
    }
    $actions = array_keys($found);
    sort($actions);

    return $actions;
}

it('has one history route per record type, each behind the read right of its record (decision 48)', function (): void {
    expect(recordHistoryRouteKeys())->toBe([
        'admin/accounts/lookups/{lookup}/history' => ['accounts.patient_lookup'],
        'admin/areas/{area}/history' => ['admin.areas.manage'],
        'admin/brand/history' => ['admin.brand.set'],
        'admin/cms/entries/{entry}/history' => ['admin.web_pages.edit'],
        'admin/data-requests/{req}/history' => ['accounts.data_rights.process'],
        'admin/roles/{adminRole}/history' => ['foundation.roles.manage'],
        'admin/rule-data/critical-values/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/danger-signs/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/helper-topics/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/helplines/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/hospitals/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/medicine-explanations/{set}/history' => ['admin.clinical_rules.read'],
        'admin/rule-data/medicine-rules/{set}/history' => ['admin.clinical_rules.read'],
        // Settings keep their own history page behind the setting policy (decision 11), not a permission key.
        'admin/settings/{setting}/history' => ['history,setting'],
        'admin/staff/{staffUser}/history' => ['foundation.roles.manage'],
        'admin/videos/{video}/history' => ['education.reports.read'],
    ]);
});

it('shows the trail of one role, newest first, with its name and a way back', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $ops = AccessFixtures::role('OPS');
    $fin = AccessFixtures::role('FIN');
    recordHistoryAudit($this, 'role.permissions_changed', $ops, 'first change');
    recordHistoryAudit($this, 'role.permissions_changed', $fin, 'another role');
    recordHistoryAudit($this, 'role.duplicated', $ops, 'second change');

    $props = recordHistoryPage($this, "/admin/roles/{$ops->id}/history");
    $name = $props['prefs']['locale'] === 'bn' ? $ops->name_bn : $ops->name_en;

    expect($props['subject'])->toBe(['type' => 'role', 'label' => $name])
        ->and(recordHistoryReasons($props))->toBe(['second change', 'first change'])
        ->and(array_column($props['history']['data'], 'action'))->toBe(['role.duplicated', 'role.permissions_changed'])
        ->and($props['actions'])->toBe(['back' => PublicUrl::to("/admin/roles/{$ops->id}")]);
});

it('shows the trail of one staff account: the account rows and the profile rows, newest first', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $other = AccessFixtures::staff(['FIN'], 'Other Person');
    recordHistoryAudit($this, 'staff.invited', $staff, 'invited');
    recordHistoryAudit($this, 'staff.profile_changed', StaffProfile::query()->findOrFail($staff->id), 'profile');
    recordHistoryAudit($this, 'staff.invited', $other, 'another account');
    recordHistoryAudit($this, 'account.locked', $staff, 'locked');

    $props = recordHistoryPage($this, "/admin/staff/{$staff->id}/history");

    expect($props['subject'])->toBe(['type' => 'staff', 'label' => 'Rahima Akter'])
        ->and(recordHistoryReasons($props))->toBe(['locked', 'profile', 'invited'])
        ->and($props['actions'])->toBe(['back' => PublicUrl::to("/admin/staff/{$staff->id}")]);
});

it('pages a long trail by cursor: the first page says there is more', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    foreach (['one', 'two', 'three'] as $reason) {
        recordHistoryAudit($this, 'staff.invite_reopened', $staff, $reason);
    }

    $first = recordHistoryPage($this, "/admin/staff/{$staff->id}/history?limit=2");
    $next = $first['history']['meta']['next_cursor'];
    $second = recordHistoryPage($this, "/admin/staff/{$staff->id}/history?limit=2&cursor={$next}");

    expect(recordHistoryReasons($first))->toBe(['three', 'two'])
        ->and($first['history']['meta']['has_more'])->toBeTrue()
        ->and(recordHistoryReasons($second))->toBe(['one'])
        ->and($second['history']['meta']['has_more'])->toBeFalse();
});

it('shows the trail of one rule data version under its own kind', function (string $word, RuleSetKind $kind): void {
    SettingsFixtures::adminLogin(['OPS']);
    $set = RuleSet::query()->findOrFail(RuleSetFixtures::draft($kind));
    $another = RuleSet::query()->findOrFail(RuleSetFixtures::draft($kind));
    recordHistoryAudit($this, 'rule_set.created', $set, 'made');
    recordHistoryAudit($this, 'rule_set.created', $another, 'another version');
    recordHistoryAudit($this, 'rule_set.entry_added', $set, 'entry');

    $props = recordHistoryPage($this, "/admin/rule-data/{$word}/{$set->id}/history");

    expect($props['subject'])->toBe(['type' => 'rule_set', 'label' => $set->title])
        ->and(recordHistoryReasons($props))->toBe(['entry', 'made'])
        ->and($props['actions'])->toBe(['back' => PublicUrl::to("/admin/rule-data/{$word}/{$set->id}")]);
})->with([
    ['medicine-rules', RuleSetKind::MedicineRules],
    ['danger-signs', RuleSetKind::DangerSigns],
    ['critical-values', RuleSetKind::CriticalValues],
    ['helplines', RuleSetKind::Helplines],
    ['hospitals', RuleSetKind::Hospitals],
    ['helper-topics', RuleSetKind::HelperTopics],
    ['medicine-explanations', RuleSetKind::MedicineExplanations],
]);

it('answers 404 for a rule data version asked under another kind (C-15: the link the version page draws now opens)', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    $set = RuleSetFixtures::draft(RuleSetKind::Helplines);

    $this->get("/admin/rule-data/hospitals/{$set}/history")->assertNotFound();
    $this->get("/admin/rule-data/helplines/{$set}/history")->assertOk();
});

it('shows the trail of one coverage area, with its name', function (): void {
    SettingsFixtures::adminLogin(['OPS']);
    ['upazilas' => [$area, $other]] = ContentFixtures::tree();
    recordHistoryAudit($this, 'area.coverage_changed', $area, 'covered');
    recordHistoryAudit($this, 'area.updated', $other, 'another area');
    recordHistoryAudit($this, 'area.updated', $area, 'renamed');

    $props = recordHistoryPage($this, "/admin/areas/{$area->id}/history");
    $name = $props['prefs']['locale'] === 'bn' ? $area->name_bn : $area->name_en;

    expect($props['subject'])->toBe(['type' => 'area', 'label' => $name])
        ->and(recordHistoryReasons($props))->toBe(['renamed', 'covered'])
        ->and($props['actions'])->toBe(['back' => PublicUrl::to('/admin/areas')]);
});

it('shows the trail of one website entry, named by its newest title (E: the link the edit page draws now opens)', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('page', 'about-us');
    CmsFixtures::version($entry, ['title' => 'About Dorodi']);
    $other = CmsFixtures::entry('page', 'contact');
    recordHistoryAudit($this, 'cms.entry_created', $entry, 'created');
    recordHistoryAudit($this, 'cms.entry_created', $other, 'another entry');
    recordHistoryAudit($this, 'cms.version_saved', $entry, 'saved');

    $props = recordHistoryPage($this, "/admin/cms/entries/{$entry->id}/history");

    expect($props['subject'])->toBe(['type' => 'cms_entry', 'label' => 'About Dorodi'])
        ->and(recordHistoryReasons($props))->toBe(['saved', 'created'])
        ->and($props['actions'])->toBe(['back' => PublicUrl::to("/admin/cms/entries/{$entry->id}")]);
});

it('refuses a login without the read right of the record, before reading it', function (string $role, string $kind): void {
    $staff = AccessFixtures::staff(['OPS'], 'Rahima Akter');
    $urls = [
        'role' => '/admin/roles/'.AccessFixtures::role('OPS')->id.'/history',
        'staff' => "/admin/staff/{$staff->id}/history",
        'rule_set' => '/admin/rule-data/helplines/'.RuleSetFixtures::draft(RuleSetKind::Helplines).'/history',
        'cms_entry' => '/admin/cms/entries/'.CmsFixtures::entry()->id.'/history',
    ];
    SettingsFixtures::adminLogin([$role]);

    $this->getJson($urls[$kind])->assertForbidden();
})->with([
    'OPS on a role' => ['OPS', 'role'],
    'OPS on a staff account (the list is theirs, the record is ADM only)' => ['OPS', 'staff'],
    'FIN on a rule data version' => ['FIN', 'rule_set'],
    'OPS on a website entry' => ['OPS', 'cms_entry'],
    'CE on a staff account' => ['CE', 'staff'],
]);

it('refuses CE on an area history', function (): void {
    ['upazilas' => [$area]] = ContentFixtures::tree();
    SettingsFixtures::adminLogin(['CE']);

    $this->getJson("/admin/areas/{$area->id}/history")->assertForbidden();
});

it('answers 404 for a patient or a doctor id under /admin/staff, and for an id that is not a uuid', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $patient = User::factory()->kind('patient')->withPhone()->create();
    $doctor = User::factory()->kind('doctor')->withPhone()->create();

    $this->getJson("/admin/staff/{$patient->id}/history")->assertNotFound();
    $this->getJson("/admin/staff/{$doctor->id}/history")->assertNotFound();
    $this->getJson('/admin/roles/not-a-uuid/history')->assertNotFound();
    $this->getJson('/admin/cms/entries/'.strtolower((string) Str::uuid7()).'/history')->assertNotFound();
});

it('takes no filter or sort: a trail is always newest first', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    $role = AccessFixtures::role('OPS');

    $this->getJson("/admin/roles/{$role->id}/history?sort=occurred_at")->assertStatus(422);
});

it('names every audit action a history page can show, in both languages (F-4)', function (): void {
    $english = json_decode((string) file_get_contents(base_path('lang/json/admin_common/en.json')), true, flags: JSON_THROW_ON_ERROR);
    $bangla = json_decode((string) file_get_contents(base_path('lang/json/admin_common/bn.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach (array_merge(...array_values(RECORD_HISTORY_ACTIONS)) as $action) {
        $key = "admin_common.action.{$action}";
        expect($english[$key] ?? '')->toBeString()->not->toBe('', "{$key} (en)")
            ->and($bangla[$key] ?? '')->toBeString()->not->toBe('', "{$key} (bn)")
            ->and($bangla[$key] ?? '')->not->toBe($english[$key] ?? '', "{$key}: the Bangla words are Bangla");
    }
});

it('lists every action the code writes on these records, so a new one cannot miss its words', function (): void {
    $listed = array_merge(...array_values(RECORD_HISTORY_ACTIONS));

    expect(array_values(array_diff(recordHistoryAuditedActions(), $listed)))->toBe([])
        ->and(recordHistoryAuditedActions())->toContain('role.permissions_changed', 'staff.invited', 'area.updated', 'cms.unpublished', 'account.registered', 'deletion.accepted');
});

it('has words in both languages for every field the audit of a health video names', function (): void {
    $fields = ['status', 'fail_code', 'public_allowed', 'publisher_type', 'language', 'has_speech', 'topic_id', 'title', 'description', 'duration_seconds',
        'cover_file_id', 'caption_file_id', 'files_removed_at', 'person_shown_at', 'known_film', 'known_film_video_id',
        'is_public', 'reports', 'count', 'source_removed_at'];
    // What stands in the calls themselves; a list of changed columns comes from the form (VideoTextRequest).
    preg_match_all("/'([a-z_]+)' =>/", implode('', array_map(
        function (SplFileInfo $file): string {
            preg_match_all('/->audit\((?:(?!\);).)*\);/s', (string) file_get_contents($file->getPathname()), $calls);

            return implode('', array_filter($calls[0], fn (string $call): bool => str_contains($call, '$video')));
        },
        array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules/Education'), FilesystemIterator::SKIP_DOTS)), false),
            fn (SplFileInfo $file): bool => $file->getExtension() === 'php'),
    )), $written);
    expect(array_diff($written[1], $fields))->toBe([]);

    foreach (['bn', 'en'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path("json/admin_common/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fields as $field) {
            expect($words["admin_common.history.field.{$field}"] ?? '')->not->toBe('', "{$locale} {$field}");
        }
    }
});
