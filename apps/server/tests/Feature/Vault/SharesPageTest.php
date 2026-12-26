<?php

declare(strict_types=1);

use App\Modules\Vault\Models\VaultItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

/* "My shares" (plan-WP-18 decision 41): what doctors can open now, and what ended in the last 30 days, for the own side only. */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [, $this->doctorId] = VaultFixtures::doctor();
    ShareFixtures::named($this->doctorId, 'Farhana Haque', ['title' => 'Prof. Dr.', 'bmdc_number' => 'SAMPLE-1001']);
});

function sptPaper(string $title): VaultItem
{
    return VaultFixtures::item(test()->person, ['title' => $title]);
}

it('shows one row for a doctor and an end, with every paper, who shared it and the ways to stop and extend', function (): void {
    [$blood, $xray, $third] = [sptPaper('Blood test'), sptPaper('X-ray'), sptPaper('Discharge paper')];
    ShareFixtures::share($this->user, $this->person, [$blood->id, $xray->id], $this->doctorId, ['hours' => 72])->assertStatus(303);
    ShareFixtures::share($this->user, $this->person, [$third->id], $this->doctorId)->assertStatus(303);

    [$component, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person));

    $papers = collect($props['live'][1]['papers'])->keyBy('title');
    $grant = collect(ShareFixtures::live($this->person))->firstWhere('itemId', $blood->id)->id;
    expect($component)->toBe('patient/vault/shares')
        ->and(VaultPagesContract::mismatchesFor($component, $props, ownSide: true))->toBe([])
        ->and(array_column($props['live'], 'endsAt'))->toBe(['2027-01-16T06:00:00+00:00', '2027-01-18T06:00:00+00:00'])
        ->and($props['live'][1]['doctorName'])->toBe('Prof. Dr. Farhana Haque')
        ->and($props['live'][1]['doctorNumber'])->toBe('SAMPLE-1001')
        ->and($props['live'][1]['stopAllUrl'])->toBe(ShareFixtures::url($this->person, "/doctors/{$this->doctorId}"))
        ->and($papers->keys()->sort()->values()->all())->toBe(['Blood test', 'X-ray'])
        ->and($papers['Blood test'])->toBe([
            'title' => 'Blood test', 'sharedByName' => 'Rahima Begum', 'startedAt' => '2027-01-15T06:00:00+00:00',
            'stopUrl' => ShareFixtures::url($this->person, "/{$grant}"), 'extendUrl' => ShareFixtures::url($this->person, "/{$grant}/extend"),
        ])
        ->and($props['ended'])->toBe([])
        ->and($props['personName'])->toBe('Rahima Begum')
        ->and($props['shareWindow'])->toBe(['presetHours' => [24, 72, 168, 720], 'maxHours' => 720])
        ->and($props['newUrl'])->toBe(ShareFixtures::url($this->person, '/new'))
        ->and($props['backUrl'])->toBe("/app/people/{$this->person->id}/vault");
});

/* The words after a share follow what stands in the database, not what the form had chosen (decision 39: a later end is left). */
it('tells after a share what is new and which papers keep a later end', function (array $before, string $end, array $told): void {
    $papers = [sptPaper('Blood test'), sptPaper('X-ray'), sptPaper('Discharge paper')];
    // Given in another window, while the form was open.
    foreach ($before as $index => $until) {
        VaultFixtures::shareWithDoctor($papers[$index], $this->doctorId, CarbonImmutable::parse($until));
    }

    $sent = ShareFixtures::share($this->user, $this->person, array_map(fn (VaultItem $item): string => $item->id, $papers), $this->doctorId, ['ends_at' => $end]);
    $sent->assertStatus(303)->assertSessionHasNoErrors();

    PeopleFixtures::web($this->user);
    test()->withSession(['vault.just_shared' => $sent->getSession()->get('vault.just_shared')]);
    [$component, $props] = PeopleFixtures::page(ShareFixtures::url($this->person));
    expect($props['justShared'])->toBe($told)
        ->and(VaultPagesContract::mismatchesFor($component, $props, ownSide: true))->toBe([]);
})->with([
    'none later' => [[], '2027-01-16T06:00:00Z', ['given' => 3, 'kept' => []]],
    'one shorter' => [['2027-01-15T12:00:00Z'], '2027-01-16T06:00:00Z', ['given' => 3, 'kept' => []]],
    'some later, under two ends' => [['2027-01-20T06:00:10Z', '2027-01-18T06:00:00Z'], '2027-01-16T06:00:00Z', ['given' => 1, 'kept' => [['count' => 1, 'endsAt' => '2027-01-18T06:00:00+00:00'], ['count' => 1, 'endsAt' => '2027-01-20T06:00:10+00:00']]]],
    'all later, two of them in one minute' => [['2027-01-20T06:00:10Z', '2027-01-20T06:00:50Z', '2027-01-20T06:01:00Z'], '2027-01-16T06:00:00Z', ['given' => 0, 'kept' => [['count' => 2, 'endsAt' => '2027-01-20T06:00:50+00:00'], ['count' => 1, 'endsAt' => '2027-01-20T06:01:00+00:00']]]],
    'later by seconds only' => [['2027-01-16T06:00:59Z', '2027-01-16T06:00:00Z'], '2027-01-16T06:00:00Z', ['given' => 3, 'kept' => []]],
]);

it('tells nothing about a share when the page is just opened', function (): void {
    [, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person));

    expect($props)->not->toHaveKey('justShared');
});

it('answers the app with the real end of every paper, also when a later one was left', function (): void {
    [$blood, $xray] = [sptPaper('Blood test'), sptPaper('X-ray')];
    VaultFixtures::shareWithDoctor($blood, $this->doctorId, CarbonImmutable::parse('2027-01-20T06:00:00Z'));

    $answer = ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [$blood->id, $xray->id], 'doctor_id' => $this->doctorId, 'ends_at' => '2027-01-16T06:00:00Z'])->assertStatus(201);

    expect(collect($answer->json('data'))->pluck('ends_at', 'item_title')->sortKeys()->all())
        ->toBe(['Blood test' => '2027-01-20T06:00:00+00:00', 'X-ray' => '2027-01-16T06:00:00+00:00']);
});

it('gives the time of the server, from which both pages count the end of a share', function (string $path): void {
    [, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person, $path));

    expect($props['now'])->toBe('2027-01-15T06:00:00+00:00');
})->with(['my shares' => [''], 'the share form' => ['/new']]);

it('makes one card of the ends of one doctor that look the same, with the last of them, and two on both sides of a full minute', function (string $first, string $second, array $cards): void {
    [$blood, $xray] = [sptPaper('Blood test'), sptPaper('X-ray')];
    VaultFixtures::shareWithDoctor($blood, $this->doctorId, CarbonImmutable::parse($first));
    VaultFixtures::shareWithDoctor($xray, $this->doctorId, CarbonImmutable::parse($second));

    [$component, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person));

    expect(VaultPagesContract::mismatchesFor($component, $props, ownSide: true))->toBe([])
        ->and(array_map(fn (array $row): array => [$row['endsAt'], array_column($row['papers'], 'title')], $props['live']))->toBe($cards)
        // Every paper keeps its own stop and extend.
        ->and(array_unique(array_merge(...array_map(fn (array $row): array => array_column($row['papers'], 'stopUrl'), $props['live']))))->toHaveCount(2);
})->with([
    'seconds apart in one minute' => ['2027-01-18T06:00:05Z', '2027-01-18T06:00:59Z', [['2027-01-18T06:00:59+00:00', ['Blood test', 'X-ray']]]],
    'on both sides of a full minute' => ['2027-01-18T06:00:59Z', '2027-01-18T06:01:00Z', [['2027-01-18T06:00:59+00:00', ['Blood test']], ['2027-01-18T06:01:00+00:00', ['X-ray']]]],
]);

it('keeps what ended for 30 days: one row for what was shared and ended together, without the title of a deleted paper', function (): void {
    [$blood, $gone] = [sptPaper('Blood test'), sptPaper('HIV test')];
    ShareFixtures::share($this->user, $this->person, [$blood->id, $gone->id], $this->doctorId)->assertStatus(303);
    $this->clock->advance('30 seconds');
    ShareFixtures::send($this->user, 'delete', ShareFixtures::url($this->person, "/doctors/{$this->doctorId}"))->assertStatus(303);
    $gone->forceFill(['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()])->save();

    [$component, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person));

    expect(VaultPagesContract::mismatchesFor($component, $props, ownSide: true))->toBe([])
        ->and($props['live'])->toBe([])
        ->and($props['ended'])->toHaveCount(1)
        ->and($props['ended'][0]['titles'])->toEqualCanonicalizing(['Blood test', null])
        ->and($props['ended'][0]['sharedByName'])->toBe('Rahima Begum')
        ->and([$props['ended'][0]['startedAt'], $props['ended'][0]['endedAt']])->toBe(['2027-01-15T06:00:00+00:00', '2027-01-15T06:00:30+00:00'])
        ->and(json_encode($props))->not->toContain('HIV');

    $this->clock->advance('30 days');
    expect(ShareFixtures::page($this->user, ShareFixtures::url($this->person))[1]['ended'])->toBe([]);
});

it('still shows a share with a doctor who is gone from the directory, so it can be stopped', function (): void {
    ShareFixtures::share($this->user, $this->person, [sptPaper('Blood test')->id], $this->doctorId)->assertStatus(303);
    DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);

    [, $props] = ShareFixtures::page($this->user, ShareFixtures::url($this->person));
    expect($props['live'][0]['papers'])->toHaveCount(1);

    ShareFixtures::send($this->user, 'delete', $props['live'][0]['papers'][0]['stopUrl'])->assertStatus(303);
    expect(ShareFixtures::live($this->person))->toBe([]);
});

it('opens for the own side only', function (string $kind, bool $may): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    VaultFixtures::shareWithDoctor(VaultFixtures::item($person, ['title' => 'Blood test']), $this->doctorId);
    PeopleFixtures::web($viewer);
    foreach (['', '/new'] as $page) {
        $web = PeopleFixtures::visit(ShareFixtures::url($person, $page));
        $may ? $web->assertOk() : expect([302, 403, 404])->toContain($web->getStatusCode());
    }
    $app = ShareFixtures::app($viewer, 'GET', "/profiles/{$person->id}/shares");
    $may ? $app->assertOk()->assertJsonPath('data.0.item_title', 'Blood test') : expect([403, 404])->toContain($app->getStatusCode());
})->with([
    ['own', true], ['family manager', true], ['caregiver with vault_all', false], ['caregiver with other scopes', false],
    ['adult with a family share', false], ['stranger', false],
]);

it('writes into the access log when a family manager reads the shares, and nothing for the own person', function (): void {
    [$manager, $child] = VaultFixtures::visitor('family manager');
    ShareFixtures::page($this->user, ShareFixtures::url($this->person));
    expect(DB::table('access_logs')->count())->toBe(0);

    ShareFixtures::page($manager, ShareFixtures::url($child));

    $row = DB::table('access_logs')->sole();
    expect([$row->user_id, $row->person_id, $row->subject_type, $row->subject_id, $row->basis])->toBe([$manager->id, $child->id, 'persons', $child->id, 'acting_for']);
});

it('gives the app the same rows, live and ended, never kept in a cache', function (): void {
    ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [sptPaper('Blood test')->id], 'doctor_id' => $this->doctorId, 'hours' => 24])->assertCreated();
    $this->clock->advance('1 minute');
    $first = ShareFixtures::live($this->person)[0]->id;
    ShareFixtures::app($this->user, 'DELETE', "/profiles/{$this->person->id}/shares/{$first}")->assertNoContent();
    $made = ShareFixtures::app($this->user, 'POST', '/me/shares', ['item_ids' => [sptPaper('X-ray')->id], 'doctor_id' => $this->doctorId, 'hours' => 72])->assertCreated();

    $answer = ShareFixtures::app($this->user, 'GET', '/me/shares')->assertOk();

    expect($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($made->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->json('data.0'))->toBe($made->json('data.0'))
        ->and($answer->json('data.0'))->toBe([
            'id' => ShareFixtures::live($this->person)[0]->id, 'doctor_name' => 'Prof. Dr. Farhana Haque', 'doctor_number' => 'SAMPLE-1001', 'item_title' => 'X-ray',
            'shared_by' => 'Rahima Begum', 'started_at' => '2027-01-15T06:01:00+00:00', 'ends_at' => '2027-01-18T06:01:00+00:00',
        ])
        ->and($answer->json('data.1'))->toBe([
            'id' => $first, 'doctor_name' => 'Prof. Dr. Farhana Haque', 'doctor_number' => 'SAMPLE-1001', 'item_title' => 'Blood test',
            'shared_by' => 'Rahima Begum', 'started_at' => '2027-01-15T06:00:00+00:00', 'ends_at' => '2027-01-16T06:00:00+00:00', 'ended_at' => '2027-01-15T06:01:00+00:00',
        ])
        ->and($answer->json('data'))->toHaveCount(2);
});

it('costs the same number of questions for 2 papers and for 20', function (): void {
    $count = function (int $papers): int {
        $ids = collect(range(1, $papers))->map(fn (): string => sptPaper('Paper')->id)->all();
        ShareFixtures::share($this->user, $this->person, $ids, $this->doctorId)->assertStatus(303);
        PeopleFixtures::web($this->user);
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit(ShareFixtures::url($this->person))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $count(1); // the first page of a test also fills the caches

    expect($count(18))->toBe($count(1));
});
