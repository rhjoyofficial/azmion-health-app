<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Legal drafts (plan-WP-09 decision 43, FR-WEB-03). Every new legal entry is a legal draft. Only ADM may clear the flag
 * (POST .../legal-draft { set: false, reason }: `settings.edit`, an ADM-only key, and a fresh step-up: it tells the
 * public a text is final); CE may set it. The flag is a column of the ENTRY, so one clear would cover every later
 * version (review R7): publishing a new version of a legal entry sets the flag again in the same UPDATE, unless the
 * publisher is ADM with a fresh step-up and asks "Publish as final" (`asFinal`). A schedule saved by anyone else marks
 * the entry a draft at once (Open question 5, the safe side). The public reader says `draft: true` while it is set.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->entry = CmsFixtures::entry('legal', 'terms');
    CmsFixtures::publish($this->entry, CmsFixtures::newest($this->entry));
});

/** The `draft` flag the public API answers for the English terms. */
function cmsLegalDraftPublic(mixed $test): mixed
{
    return $test->getJson('/api/v1/cms/pages/terms?locale=en')->assertOk()->json('draft');
}

function cmsLegalDraftFlag(CmsEntry $entry): bool
{
    return (bool) DB::table('cms_entries')->where('id', $entry->id)->value('is_legal_draft');
}

/** The clear with the row version the page shows: the one of now, unless $version is the one of an older page. */
function cmsLegalDraftClear(mixed $test, CmsEntry $entry, string $reason = 'Checked by the lawyer', ?string $version = null): mixed
{
    return $test->postJson("/admin/cms/entries/{$entry->id}/legal-draft", ['set' => false, 'reason' => $reason, 'version' => $version ?? ETag::of('cms_entries', $entry->id)]);
}

it('starts every legal entry as a legal draft, and the public API says so', function (): void {
    expect(cmsLegalDraftFlag($this->entry))->toBeTrue()
        ->and(cmsLegalDraftPublic($this))->toBeTrue();
});

it('lets ADM clear the flag with a reason and a fresh step-up, with an audit row', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);

    $audit = DB::table('audit_logs')->where('action', 'cms.legal_draft_cleared')->where('subject_id', $this->entry->id)->first();
    expect(cmsLegalDraftFlag($this->entry))->toBeFalse()
        ->and(cmsLegalDraftPublic($this))->toBeFalse()
        ->and($audit?->reason)->toBe('Checked by the lawyer');
});

it('sets the flag again when CE publishes a new version after an ADM clear', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    $v2 = CmsFixtures::version($this->entry, ['title' => 'New terms']);

    SettingsFixtures::adminLogin(['CE']);
    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue()
        ->and(cmsLegalDraftPublic($this))->toBeTrue();
});

it('refuses the clear to ML (no CMS key) and to CE (no settings.edit) with 403', function (array $roles): void {
    SettingsFixtures::adminLogin($roles, stepUp: true);

    cmsLegalDraftClear($this, $this->entry)->assertForbidden();

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue();
})->with(['ML' => [['ML']], 'CE' => [['CE']]]);

it('asks ADM for a fresh step-up before the clear', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    cmsLegalDraftClear($this, $this->entry)->assertJsonPath('code', 'step_up_required');

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue();
});

it('needs a reason to clear or set the flag', function (bool $set): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->postJson("/admin/cms/entries/{$this->entry->id}/legal-draft", ['set' => $set, 'reason' => ''])
        ->assertStatus(422)->assertJsonValidationErrors(['reason']);
    $this->postJson("/admin/cms/entries/{$this->entry->id}/legal-draft", ['set' => $set, 'reason' => str_repeat('a', 501)])
        ->assertStatus(422)->assertJsonValidationErrors(['reason']);
})->with([true, false]);

it('lets CE set the flag again, with an audit row', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    SettingsFixtures::adminLogin(['CE']);

    $this->post("/admin/cms/entries/{$this->entry->id}/legal-draft", ['set' => true, 'reason' => 'A clause is wrong'])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'cms.legal_draft_set')->where('subject_id', $this->entry->id)->value('reason'))->toBe('A clause is wrong');
});

it('refuses the flag on an entry that is not a legal text', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $page = CmsFixtures::entry('page', 'about');

    $response = $this->postJson("/admin/cms/entries/{$page->id}/legal-draft", ['set' => true, 'reason' => 'x']);

    $response->assertStatus(422)->assertJsonValidationErrors(['set']);
    expect($response->json('errors.set.0'))->toBe(Words::get('admin_cms.error.not_legal'))
        ->and((bool) DB::table('cms_entries')->where('id', $page->id)->value('is_legal_draft'))->toBeFalse();
});

it('publishes as final for ADM with a fresh step-up: the public API says draft false', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $v2 = CmsFixtures::version($this->entry, ['title' => 'Final terms']);

    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id, 'asFinal' => true])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeFalse()
        ->and(cmsLegalDraftPublic($this))->toBeFalse()
        ->and($this->getJson('/api/v1/cms/pages/terms?locale=en')->json('title'))->toBe('Final terms');
});

it('sets the flag when ADM publishes without asking for final, even with a fresh step-up', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);

    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => CmsFixtures::version($this->entry)->id])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue();
});

it('sets the flag when ADM without a fresh step-up publishes a new version', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    $user = User::query()->findOrFail(auth()->id());
    DB::table('device_sessions')->where('user_id', $user->id)->update(['step_up_at' => null]);

    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => CmsFixtures::version($this->entry)->id])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue();
});

it('asks ADM for a fresh step-up before Publish as final, and refuses it to CE', function (): void {
    $v2 = CmsFixtures::version($this->entry);

    SettingsFixtures::adminLogin(['ADM']);
    $this->postJson("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id, 'asFinal' => true])->assertJsonPath('code', 'step_up_required');

    SettingsFixtures::adminLogin(['CE'], stepUp: true);
    $this->postJson("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id, 'asFinal' => true])->assertForbidden();

    expect(CmsFixtures::row($this->entry)->published_version_id)->not->toBe($v2->id);
});

it('marks the entry a draft at once when CE saves a schedule, and keeps it final when ADM schedules as final', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => CmsFixtures::version($this->entry)->id, 'scheduledFor' => '2027-01-20 10:00', 'asFinal' => true])->assertStatus(303);
    expect(cmsLegalDraftFlag($this->entry))->toBeFalse();

    SettingsFixtures::adminLogin(['CE']);
    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => CmsFixtures::version($this->entry)->id, 'scheduledFor' => '2027-01-21 10:00'])->assertStatus(303);

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue()
        ->and(cmsLegalDraftPublic($this))->toBeTrue();
});

// ----- no text becomes final that the admin did not see -----

it('refuses the clear while another version waits for its time, and says what to do', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    $v2 = CmsFixtures::version($this->entry, ['title' => 'New terms']);
    SettingsFixtures::adminLogin(['CE']);
    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id, 'scheduledFor' => '2027-01-20 10:00'])->assertStatus(303);

    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry)->assertStatus(409)
        ->assertJsonPath('code', 'schedule_waiting')
        ->assertJsonPath('errors.set.0', Words::get('admin_cms.error.schedule_waiting'));

    // The minute of the new terms comes: they are live, and still a draft.
    $this->clock->set('2027-01-20 04:00:00');
    expect($this->getJson('/api/v1/cms/pages/terms?locale=en')->assertOk()->json())->toMatchArray(['title' => 'New terms', 'draft' => true])
        ->and(DB::table('audit_logs')->where('action', 'cms.legal_draft_cleared')->count())->toBe(1);
});

it('lets ADM publish the waiting version as final: the way the refusal names', function (): void {
    $v2 = CmsFixtures::version($this->entry, ['title' => 'New terms']);
    CmsFixtures::schedule($this->entry, $v2, '2027-01-20 04:00:00+00');
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => $v2->id, 'asFinal' => true])->assertStatus(303);

    expect($this->getJson('/api/v1/cms/pages/terms?locale=en')->assertOk()->json())->toMatchArray(['title' => 'New terms', 'draft' => false]);
});

it('refuses the clear from a page that was opened before another version went live', function (): void {
    $opened = ETag::of('cms_entries', $this->entry->id);
    SettingsFixtures::adminLogin(['CE']);
    $this->post("/admin/cms/entries/{$this->entry->id}/publish", ['versionId' => CmsFixtures::version($this->entry)->id])->assertStatus(303);

    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    cmsLegalDraftClear($this, $this->entry, version: $opened)->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect(cmsLegalDraftFlag($this->entry))->toBeTrue()
        ->and(DB::table('audit_logs')->where('action', 'cms.legal_draft_cleared')->count())->toBe(0);

    // The page is loaded again: the admin sees what is live now, and may call it final.
    cmsLegalDraftClear($this, $this->entry)->assertStatus(303);
    expect(cmsLegalDraftFlag($this->entry))->toBeFalse();
});

it('refuses a clear that names no version of the page', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->postJson("/admin/cms/entries/{$this->entry->id}/legal-draft", ['set' => false, 'reason' => 'Checked by the lawyer'])
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(cmsLegalDraftFlag($this->entry))->toBeTrue();
});
