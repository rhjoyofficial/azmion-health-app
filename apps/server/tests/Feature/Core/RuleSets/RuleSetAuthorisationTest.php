<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Core\Settings\StepUpRequired;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * Who may change rule data (plan-WP-09 decisions 13 and 14). Authorisation lives inside RuleSetService: createDraft,
 * submit, sendBack and every entry write (add, change, remove, reorder, import) need admin.clinical_rules.manage
 * (ML; ADM only while it also holds ML, the N* rule); publish needs it plus a fresh step-up. The readers (OPS, CE,
 * ADM alone) and everyone else are refused. asSystem() (console only, sample:seed) skips the permission and the
 * step-up and nothing else. Data-driven over the five kinds. The routes carry the same keys, so the pages answer 403
 * before the service is reached.
 */

beforeEach(function (): void {
    $this->clock = RuleDataFixtures::boot();
    RuleDataFixtures::medicine('paracetamol');
    $this->rules = app(RuleSetService::class);

    // An in-review set of $kind with one valid entry, written as the system (no permission involved).
    $this->inReview = function (RuleSetKind $kind): RuleSet {
        $id = RuleSetFixtures::draft($kind);
        RuleSetFixtures::entry($kind, $id);
        DB::table('rule_sets')->where('id', $id)->update(['status' => 'in_review']);

        return RuleSet::query()->findOrFail($id);
    };
});

it('lets the medical lead draft, write entries, submit, send back and publish with a fresh step-up', function (RuleSetKind $kind): void {
    $ml = RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);

    $draft = $this->rules->createDraft($kind, 'First list', 'Written for the test');
    $entryId = $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry($kind));
    RuleDataFixtures::restOfTheList($kind, $draft->id);
    $this->rules->submit($draft);
    $this->rules->sendBack($draft, 'Check the second line');
    $this->rules->submit($draft, 'Second line checked');
    $published = $this->rules->publish($draft);

    expect($published->status)->toBe(RuleSetStatus::Active)
        ->and($published->created_by)->toBe($ml->id)
        ->and($published->published_by)->toBe($ml->id)
        ->and($published->sample_mode)->toBeTrue()
        ->and($published->change_note)->toBe('Second line checked')
        ->and($this->rules->pin($kind))->toBe($draft->id)
        ->and($entryId)->toBeString()
        ->and(RuleDataFixtures::audits($draft->id))->toContain('rule_set.created', 'rule_set.entry_added', 'rule_set.submitted', 'rule_set.sent_back', 'rule_set.published');
})->with(RuleSetKind::cases());

it('lets an admin manage rule data only while the same person also holds the medical lead role (N*)', function (): void {
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ADM']), stepUp: true);
    expect(fn () => $this->rules->createDraft(RuleSetKind::DangerSigns, 'x', 'y'))->toThrow(AuthorizationException::class, 'admin.clinical_rules.manage');

    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ADM', 'ML']), stepUp: true);
    $draft = $this->rules->createDraft(RuleSetKind::DangerSigns, 'List', 'note');
    $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::DangerSigns));
    $this->rules->submit($draft);

    expect($this->rules->publish($draft)->status)->toBe(RuleSetStatus::Active);
});

it('refuses every change to a login without admin.clinical_rules.manage, the readers included', function (RuleSetKind $kind, array $roles): void {
    $draftId = RuleSetFixtures::draft($kind);
    $entryId = RuleSetFixtures::entry($kind, $draftId);
    $draft = RuleSet::query()->findOrFail($draftId);
    $inReview = ($this->inReview)($kind);
    RuleDataFixtures::signIn(RuleDataFixtures::staff($roles), stepUp: true);
    $refused = fn (Closure $call) => expect($call)->toThrow(AuthorizationException::class, 'admin.clinical_rules.manage');

    $refused(fn () => $this->rules->createDraft($kind, 'x', 'y'));
    $refused(fn () => $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry($kind)));
    $refused(fn () => $this->rules->writeEntry($draft, $entryId, RuleDataFixtures::validEntry($kind)));
    $refused(fn () => $this->rules->deleteEntry($draft, $entryId));
    $refused(fn () => $this->rules->reorderEntries($draft, [$entryId]));
    $refused(fn () => $this->rules->import($draft, "a,b\n1,2\n"));
    $refused(fn () => $this->rules->submit($draft));
    $refused(fn () => $this->rules->sendBack($inReview, 'why'));
    $refused(fn () => $this->rules->publish($inReview));

    expect(DB::table('rule_sets')->where('kind', $kind->value)->count())->toBe(2)
        ->and(DB::table(RuleSetFixtures::entryTable($kind))->where('rule_set_id', $draftId)->count())->toBe(1)
        ->and(RuleSet::query()->findOrFail($inReview->id)->status)->toBe(RuleSetStatus::InReview);
})->with(RuleSetKind::cases())->with([
    'operations (reads only)' => [['OPS']],
    'content editor (reads only)' => [['CE']],
    'admin without ML (N*)' => [['ADM']],
    'finance' => [['FIN']],
]);

it('refuses a publish without a fresh step-up, and one whose step-up is older than sessions.step_up_minutes', function (RuleSetKind $kind): void {
    $inReview = ($this->inReview)($kind);
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']));

    expect(fn () => $this->rules->publish($inReview))->toThrow(StepUpRequired::class, 'step_up_required');

    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->clock->advance('2 hours');

    expect(fn () => $this->rules->publish($inReview))->toThrow(StepUpRequired::class)
        ->and(RuleSet::query()->findOrFail($inReview->id)->status)->toBe(RuleSetStatus::InReview);
})->with(RuleSetKind::cases());

it('asks for the permission before the step-up, so a login that may not publish is never asked to confirm', function (): void {
    $inReview = ($this->inReview)(RuleSetKind::Helplines);
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['OPS']));

    expect(fn () => $this->rules->publish($inReview))->toThrow(AuthorizationException::class);
});

it('skips the permission and the step-up on the console system path (sample:seed), and records the user on the guard', function (RuleSetKind $kind): void {
    $sampleAdmin = User::factory()->kind('staff')->create();
    $this->actingAs($sampleAdmin);
    $system = $this->rules->asSystem();

    $draft = $system->createDraft($kind, 'Sample list', 'Sample data');
    $system->writeEntry($draft, null, RuleDataFixtures::validEntry($kind));
    RuleDataFixtures::restOfTheList($kind, $draft->id);
    $published = $system->publish($system->submit($draft));

    expect($published->status)->toBe(RuleSetStatus::Active)
        ->and($published->created_by)->toBe($sampleAdmin->id)
        ->and($published->published_by)->toBe($sampleAdmin->id);
})->with(RuleSetKind::cases());

describe('the routes', function (): void {
    it('opens the list of each kind to every reader and to nobody else', function (RuleSetKind $kind, array $roles, int $status): void {
        RuleDataFixtures::adminLogin($roles);

        $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::listUrl($kind))->assertStatus($status);
    })->with(RuleSetKind::cases())->with([
        'medical lead' => [['ML'], 200],
        'operations' => [['OPS'], 200],
        'content editor' => [['CE'], 200],
        'admin' => [['ADM'], 200],
        'finance' => [['FIN'], 403],
        'approver' => [['APR'], 403],
    ]);

    it('sends the list props of the contract (types/admin-pages.d.ts RuleDataIndexPageProps)', function (): void {
        $setId = RuleSetFixtures::activeSet(RuleSetKind::Helplines);
        RuleDataFixtures::adminLogin(['ML']);

        $page = $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::listUrl(RuleSetKind::Helplines))->assertOk()->json();

        expect($page['component'])->toBe('admin/rule-data/index')
            ->and(array_keys($page['props']))->toContain('kind', 'versions', 'canManage', 'actions')
            ->and($page['props']['kind'])->toBe('helplines')
            ->and($page['props']['canManage'])->toBeTrue()
            ->and($page['props']['actions'])->toBe(['createDraft' => url('/admin/rule-data/helplines')])
            ->and(array_keys($page['props']['versions']))->toBe(['data', 'meta', 'links'])
            ->and(array_keys($page['props']['versions']['data'][0]))->toEqualCanonicalizing(['id', 'versionNo', 'status', 'title', 'author', 'publisher', 'publishedAt', 'sampleMode', 'showUrl'])
            ->and($page['props']['versions']['data'][0]['id'])->toBe($setId)
            ->and($page['props']['versions']['data'][0]['status'])->toBe('active')
            ->and($page['props']['versions']['data'][0]['sampleMode'])->toBeTrue();
    });

    it('gives a reader the list without the write action, and a set page with no write action at all', function (): void {
        $setId = RuleSetFixtures::draft(RuleSetKind::DangerSigns);
        RuleSetFixtures::entry(RuleSetKind::DangerSigns, $setId);
        RuleDataFixtures::adminLogin(['OPS']);

        $list = $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::listUrl(RuleSetKind::DangerSigns))->assertOk()->json('props');
        $show = $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::setUrl(RuleSetKind::DangerSigns, $setId))->assertOk()->json('props');

        expect($list['canManage'])->toBeFalse()
            ->and($list['actions']['createDraft'])->toBeNull()
            ->and($show['canManage'])->toBeFalse()
            ->and(array_filter(array_intersect_key($show['actions'], array_flip(['addEntry', 'reorder', 'import', 'submit', 'sendBack', 'publish']))))->toBe([])
            ->and($show['entries']['data'][0]['updateUrl'])->toBeNull()
            ->and($show['entries']['data'][0]['deleteUrl'])->toBeNull();
    });

    it('sends the set page props of the contract (RuleSetPageProps) with the write actions of a draft', function (): void {
        $setId = RuleSetFixtures::draft(RuleSetKind::DangerSigns);
        $entryId = RuleSetFixtures::entry(RuleSetKind::DangerSigns, $setId);
        RuleDataFixtures::adminLogin(['ML']);

        $page = $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::setUrl(RuleSetKind::DangerSigns, $setId))->assertOk()->json();
        $props = $page['props'];
        $base = url(RuleDataFixtures::setUrl(RuleSetKind::DangerSigns, $setId));

        expect($page['component'])->toBe('admin/rule-data/show')
            ->and(array_keys($props))->toContain('kind', 'set', 'columns', 'entries', 'filters', 'canManage', 'write', 'actions')
            ->and(array_keys($props['set']))->toEqualCanonicalizing(['id', 'versionNo', 'status', 'title', 'author', 'publisher', 'publishedAt', 'sampleMode', 'showUrl', 'changeNote', 'sendBackReason'])
            ->and(array_keys($props['columns'][0]))->toEqualCanonicalizing(['key', 'label', 'type', 'allowed'])
            ->and(array_keys($props['columns'][0]['label']))->toEqualCanonicalizing(['bn', 'en'])
            ->and(array_column($props['columns'], 'key'))->toBe(['code', 'label_bn', 'label_en', 'applies_to', 'action', 'ai_trigger_phrases_bn', 'ai_trigger_phrases_en'])
            ->and(array_keys($props['entries']['data'][0]))->toEqualCanonicalizing(['id', 'values', 'updateUrl', 'deleteUrl'])
            ->and($props['entries']['data'][0]['id'])->toBe($entryId)
            ->and($props['entries']['data'][0]['updateUrl'])->toBe($base.'/entries/'.$entryId)
            ->and($props['filters'])->toBe(['q' => null])
            ->and($props['write'])->toBe(['stepUp' => true])
            ->and(array_keys($props['actions']))->toEqualCanonicalizing(['addEntry', 'reorder', 'import', 'submit', 'sendBack', 'publish', 'diff', 'history', 'back'])
            ->and($props['actions']['addEntry'])->toBe($base.'/entries')
            ->and($props['actions']['reorder'])->toBe($base.'/entries/reorder')
            ->and($props['actions']['import'])->toBe($base.'/import')
            ->and($props['actions']['submit'])->toBe($base.'/submit')
            ->and($props['actions']['sendBack'])->toBeNull()
            ->and($props['actions']['publish'])->toBeNull()
            ->and($props['actions']['diff'])->toBe($base.'/diff')
            ->and($props['actions']['back'])->toBe(url('/admin/rule-data/danger-signs'));
    });

    it('refuses a change route to a reader before the service is reached', function (): void {
        $setId = RuleSetFixtures::draft(RuleSetKind::Helplines);
        RuleDataFixtures::adminLogin(['OPS'], stepUp: true);
        $headers = RuleDataFixtures::inertia();

        $this->withHeaders($headers)->post(RuleDataFixtures::listUrl(RuleSetKind::Helplines), ['title' => 'x', 'changeNote' => 'y'])->assertForbidden();
        $this->withHeaders($headers)->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $setId, 'entries'), ['values' => RuleDataFixtures::validEntry(RuleSetKind::Helplines)])->assertForbidden();
        $this->withHeaders($headers)->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $setId, 'submit'))->assertForbidden();
        $this->withHeaders($headers)->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $setId, 'publish'))->assertForbidden();

        expect(DB::table('rule_sets')->count())->toBe(1)
            ->and(DB::table('helplines')->count())->toBe(0);
    });

    it('lets the medical lead start a draft, add an entry and submit through the routes', function (): void {
        RuleDataFixtures::adminLogin(['ML']);
        $headers = RuleDataFixtures::inertia(url(RuleDataFixtures::listUrl(RuleSetKind::Helplines)));

        $this->withHeaders($headers)->post(RuleDataFixtures::listUrl(RuleSetKind::Helplines), ['title' => 'Helplines 2027', 'changeNote' => 'Barguna numbers checked', 'copyActive' => false])
            ->assertRedirect();
        $set = RuleSet::query()->where('kind', 'helplines')->sole();

        $this->withHeaders($headers)->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $set->id, 'entries'), ['values' => RuleDataFixtures::validEntry(RuleSetKind::Helplines)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->withHeaders($headers)->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $set->id, 'submit'), ['changeNote' => 'Ready'])
            ->assertRedirect()->assertSessionHasNoErrors();

        expect($set->refresh()->status)->toBe(RuleSetStatus::InReview)
            ->and($set->title)->toBe('Helplines 2027')
            ->and(DB::table('helplines')->where('rule_set_id', $set->id)->value('number'))->toBe('999');
    });

    it('asks the step-up on the publish route before anything runs, and publishes with it', function (): void {
        $set = ($this->inReview)(RuleSetKind::Hospitals);
        $url = RuleDataFixtures::setUrl(RuleSetKind::Hospitals, $set->id, 'publish');

        RuleDataFixtures::adminLogin(['ML']);
        $this->withHeaders(RuleDataFixtures::inertia(url(RuleDataFixtures::setUrl(RuleSetKind::Hospitals, $set->id))))->post($url)
            ->assertStatus(303)
            ->assertSessionHas('auth_problem', fn (array $problem): bool => $problem['code'] === 'step_up_required');
        expect($set->refresh()->status)->toBe(RuleSetStatus::InReview);

        RuleDataFixtures::adminLogin(['ML'], stepUp: true);
        $this->withHeaders(RuleDataFixtures::inertia(url(RuleDataFixtures::setUrl(RuleSetKind::Hospitals, $set->id))))->post($url)
            ->assertRedirect()->assertSessionHasNoErrors();
        expect($set->refresh()->status)->toBe(RuleSetStatus::Active);
    });

    it('answers 404 for a set under the URL of another kind, and for a word that is not a kind', function (): void {
        $setId = RuleSetFixtures::draft(RuleSetKind::Helplines);
        RuleDataFixtures::adminLogin(['ML']);

        $this->withHeaders(RuleDataFixtures::inertia())->get(RuleDataFixtures::setUrl(RuleSetKind::Hospitals, $setId))->assertNotFound();
        $this->withHeaders(RuleDataFixtures::inertia())->get('/admin/rule-data/medicine_rules')->assertNotFound();
        $this->withHeaders(RuleDataFixtures::inertia())->get('/admin/rule-data/vitamins/'.$setId)->assertNotFound();
    });
});
