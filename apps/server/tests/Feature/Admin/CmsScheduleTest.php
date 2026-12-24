<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Admin\Jobs\PromoteScheduledCms;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Publish now or at a time (plan-WP-09 decision 41). The live version is decided at read time: the scheduled version
 * once `scheduled_for <= now`, else the published version while `status = 'published'`, else none; so a post goes
 * live at its minute with no job. PromoteScheduledCms (every minute, idempotent) only folds a due schedule into the
 * published pointer, with ONE conditional statement per entry that leaves a schedule changed since its read alone. A
 * newer human action always wins (review R21): publish now and unpublish clear the schedule in the same UPDATE that
 * sets the pointers. Every "now" is the Clock's (TestClock moves it). The post list is newest live first by
 * coalesce(a due scheduled_for, published_at). `archived` is never live. Each step has its audit row.
 * The clock starts at 2027-01-15 06:00 UTC (12:00 in Dhaka).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->user = SettingsFixtures::adminLogin(['CE']);
});

/** The version number ReadLiveCms serves for a post or a page, or null. */
function cmsScheduleLive(string $slug, string $kind = 'post', string $locale = 'en'): ?string
{
    $live = $kind === 'post' ? app(ReadLiveCms::class)->post($slug, $locale) : app(ReadLiveCms::class)->page($slug, $locale);

    return $live === null ? null : $live['title'];
}

it('publishes a version now: the pointers, the time of the clock, an audit row, live at once', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $version = CmsFixtures::newest($entry);

    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $version->id])->assertStatus(303);

    $row = CmsFixtures::row($entry);
    expect($row->status)->toBe('published')
        ->and($row->published_version_id)->toBe($version->id)
        ->and(substr((string) $row->published_at, 0, 19))->toBe('2027-01-15 06:00:00')
        ->and($row->scheduled_version_id)->toBeNull()
        ->and(cmsScheduleLive('winter-cough'))->toBe($version->title)
        ->and(DB::table('audit_logs')->where('action', 'cms.published')->where('subject_id', $entry->id)->count())->toBe(1);
});

it('serves a scheduled version from its minute with no job, and the job then folds it in', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $v1 = CmsFixtures::newest($entry);
    CmsFixtures::publish($entry, $v1);
    $v2 = CmsFixtures::version($entry, ['title' => 'Second']);

    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $v2->id, 'scheduledFor' => '2027-01-15 13:00'])->assertStatus(303);

    $row = CmsFixtures::row($entry);
    expect($row->scheduled_version_id)->toBe($v2->id)
        ->and(substr((string) $row->scheduled_for, 0, 19))->toBe('2027-01-15 07:00:00')
        ->and($row->published_version_id)->toBe($v1->id)
        ->and(DB::table('audit_logs')->where('action', 'cms.scheduled')->where('subject_id', $entry->id)->count())->toBe(1);

    $this->clock->set('2027-01-15 06:59:59');
    expect(cmsScheduleLive('winter-cough'))->toBe($v1->title);

    $this->clock->set('2027-01-15 07:00:00');
    expect(cmsScheduleLive('winter-cough'))->toBe('Second');

    dispatch_sync(new PromoteScheduledCms);

    $row = CmsFixtures::row($entry);
    expect($row->published_version_id)->toBe($v2->id)
        ->and(substr((string) $row->published_at, 0, 19))->toBe('2027-01-15 07:00:00')
        ->and($row->status)->toBe('published')
        ->and($row->scheduled_version_id)->toBeNull()
        ->and($row->scheduled_for)->toBeNull()
        ->and(cmsScheduleLive('winter-cough'))->toBe('Second')
        ->and(DB::table('audit_logs')->where('action', 'cms.schedule_folded')->where('subject_id', $entry->id)->count())->toBe(1);
});

it('puts a never-published post live at its minute', function (): void {
    $entry = CmsFixtures::entry('post', 'first-post');
    $version = CmsFixtures::newest($entry);

    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $version->id, 'scheduledFor' => '2027-01-16 09:30'])->assertStatus(303);

    expect(cmsScheduleLive('first-post'))->toBeNull()
        ->and(CmsFixtures::row($entry)->status)->toBe('draft');
    $this->clock->set('2027-01-16 03:30:00');
    expect(cmsScheduleLive('first-post'))->toBe($version->title);
});

it('refuses a time that is not in the future or not a Dhaka wall-clock time', function (string $time): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');

    $this->postJson("/admin/cms/entries/{$entry->id}/publish", ['versionId' => CmsFixtures::newest($entry)->id, 'scheduledFor' => $time])
        ->assertStatus(422)->assertJsonValidationErrors(['scheduledFor']);

    expect(CmsFixtures::row($entry)->scheduled_version_id)->toBeNull();
})->with([
    'now' => '2027-01-15 12:00',
    'a minute ago' => '2027-01-15 11:59',
    'yesterday' => '2027-01-14 13:00',
    'a day that does not exist' => '2027-02-30 10:00',
    'not a time' => 'tomorrow',
]);

it('refuses a version of another entry, or no version', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $other = CmsFixtures::entry('post', 'summer-heat');

    $this->postJson("/admin/cms/entries/{$entry->id}/publish", ['versionId' => CmsFixtures::newest($other)->id])->assertStatus(422)->assertJsonValidationErrors(['versionId']);
    $this->postJson("/admin/cms/entries/{$entry->id}/publish", [])->assertStatus(422)->assertJsonValidationErrors(['versionId']);

    expect(CmsFixtures::row($entry)->status)->toBe('draft');
});

it('lets a publish now during a due schedule win: the job run after it changes nothing (review R21)', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $v1 = CmsFixtures::newest($entry);
    CmsFixtures::publish($entry, $v1);
    $v2 = CmsFixtures::version($entry, ['title' => 'Two']);
    CmsFixtures::schedule($entry, $v2, '2027-01-15 05:00:00+00');
    expect(cmsScheduleLive('winter-cough'))->toBe('Two');
    $v3 = CmsFixtures::version($entry, ['title' => 'Three']);

    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $v3->id])->assertStatus(303);
    $afterPublish = CmsFixtures::row($entry);
    dispatch_sync(new PromoteScheduledCms);

    expect($afterPublish->published_version_id)->toBe($v3->id)
        ->and($afterPublish->scheduled_version_id)->toBeNull()
        ->and($afterPublish->scheduled_for)->toBeNull()
        ->and(CmsFixtures::row($entry))->toEqual($afterPublish)
        ->and(cmsScheduleLive('winter-cough'))->toBe('Three')
        ->and(DB::table('audit_logs')->where('action', 'cms.schedule_folded')->count())->toBe(0);
});

it('changes nothing on a second run of the job', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    CmsFixtures::schedule($entry, CmsFixtures::newest($entry), '2027-01-15 05:00:00+00');

    dispatch_sync(new PromoteScheduledCms);
    $afterFirst = CmsFixtures::row($entry);
    dispatch_sync(new PromoteScheduledCms);

    expect(CmsFixtures::row($entry))->toEqual($afterFirst)
        ->and($afterFirst->status)->toBe('published')
        ->and(DB::table('audit_logs')->where('action', 'cms.schedule_folded')->count())->toBe(1);
});

it('leaves a schedule alone that was replaced between the job\'s read and its fold', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $v1 = CmsFixtures::newest($entry);
    $v2 = CmsFixtures::version($entry, ['title' => 'Two']);
    CmsFixtures::schedule($entry, $v1, '2027-01-15 05:00:00+00');
    // The job read the due schedule (v1); before its fold an editor schedules v2 instead.
    $seen = $v1->id;
    CmsFixtures::schedule($entry, $v2, '2027-01-15 05:30:00+00');

    $changed = app(PromoteScheduledCms::class)->fold($entry->id, $seen, $this->clock->now());

    $row = CmsFixtures::row($entry);
    expect($changed)->toBe(0)
        ->and($row->scheduled_version_id)->toBe($v2->id)
        ->and($row->published_version_id)->toBeNull()
        ->and($row->status)->toBe('draft')
        ->and(app(PromoteScheduledCms::class)->fold($entry->id, $v2->id, $this->clock->now()))->toBe(1)
        ->and(CmsFixtures::row($entry)->published_version_id)->toBe($v2->id);
});

it('does not fold a schedule that is not due yet', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $version = CmsFixtures::newest($entry);
    CmsFixtures::schedule($entry, $version, '2027-01-15 06:00:01+00');

    dispatch_sync(new PromoteScheduledCms);

    expect(CmsFixtures::row($entry)->scheduled_version_id)->toBe($version->id)
        ->and(app(PromoteScheduledCms::class)->fold($entry->id, $version->id, $this->clock->now()))->toBe(0);
});

it('marks an entry a draft and clears its schedule on unpublish, with an audit row', function (): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $v1 = CmsFixtures::newest($entry);
    CmsFixtures::publish($entry, $v1);
    CmsFixtures::schedule($entry, CmsFixtures::version($entry), '2027-01-16 05:00:00+00');

    $this->post("/admin/cms/entries/{$entry->id}/unpublish")->assertStatus(303);

    $row = CmsFixtures::row($entry);
    expect($row->status)->toBe('draft')
        ->and($row->scheduled_version_id)->toBeNull()
        ->and($row->scheduled_for)->toBeNull()
        ->and(cmsScheduleLive('winter-cough'))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'cms.unpublished')->where('subject_id', $entry->id)->count())->toBe(1);

    $this->clock->set('2027-01-17 00:00:00');
    expect(cmsScheduleLive('winter-cough'))->toBeNull();
});

it('never serves an archived entry', function (): void {
    $entry = CmsFixtures::entry('page', 'about');
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));
    DB::table('cms_entries')->where('id', $entry->id)->update(['status' => 'archived']);

    expect(cmsScheduleLive('about', 'page'))->toBeNull();
});

it('lists posts newest live first, a due schedule already where it will sit after the fold', function (): void {
    $old = CmsFixtures::entry('post', 'old-post');
    CmsFixtures::publish($old, CmsFixtures::newest($old), '2027-01-10 06:00:00+00');
    $due = CmsFixtures::entry('post', 'due-post');
    CmsFixtures::schedule($due, CmsFixtures::newest($due), '2027-01-15 05:59:00+00');
    $recent = CmsFixtures::entry('post', 'recent-post');
    CmsFixtures::publish($recent, CmsFixtures::newest($recent), '2027-01-15 04:00:00+00');
    $future = CmsFixtures::entry('post', 'future-post');
    CmsFixtures::schedule($future, CmsFixtures::newest($future), '2027-01-15 06:01:00+00');
    $draft = CmsFixtures::entry('post', 'draft-post');
    CmsFixtures::entry('post', 'other-language', 'bn');

    $before = collect(app(ReadLiveCms::class)->posts('en', null, 20)['data'])->pluck('slug')->all();
    dispatch_sync(new PromoteScheduledCms);
    $after = collect(app(ReadLiveCms::class)->posts('en', null, 20)['data'])->pluck('slug')->all();

    expect($before)->toBe(['due-post', 'recent-post', 'old-post'])
        ->and($after)->toBe($before)
        ->and($draft->status)->toBe('draft');
});

it('runs the promote job every minute', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->description, PromoteScheduledCms::class));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

it('refuses to publish a version from an older page once a newer one is saved, and changes nothing', function (array $when): void {
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $old = CmsFixtures::newest($entry);
    $new = CmsFixtures::version($entry, ['title' => 'Newer']);
    CmsFixtures::publish($entry, $new);
    $before = CmsFixtures::row($entry);

    $this->postJson("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $old->id, ...$when])
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(CmsFixtures::row($entry))->toEqual($before)
        ->and(cmsScheduleLive('winter-cough'))->toBe('Newer')
        ->and(DB::table('audit_logs')->where('subject_id', $entry->id)->whereIn('action', ['cms.published', 'cms.scheduled'])->count())->toBe(0);
})->with(['now' => [[]], 'at a time' => [['scheduledFor' => '2027-01-15 13:00']]]);
