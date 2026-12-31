<?php

declare(strict_types=1);

use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ApprovedDoctor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;

/*
 * "Shared with me" of a doctor (plan-WP-18 decision 42), on the console and in the doctor app: exactly the shared papers, inside
 * the window. The list is a query, so it repeats every condition the check of one paper has; each of the eight reasons takes the
 * paper out of the list, the patient's page and the paper itself.
 */

beforeEach(function (): void {
    $this->clock = ShareFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->doctor, $this->doctorId] = VaultFixtures::doctor();
    $this->item = ShareFixtures::pictured($this->person, $this->user, 'Blood test');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The ids of the patients in the list of this doctor, from the addresses of the page. @return list<string> */
function swmPeople(): array
{
    return array_map(fn (array $row): string => basename($row['url']), ShareFixtures::consoleProps(test()->doctor, '/console/shared-records')['people']['data']);
}

it('lists the patients with the number of papers and the last end, the soonest end first', function (): void {
    $second = VaultFixtures::item($this->person);
    VaultFixtures::item($this->person);
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDays(2));
    VaultFixtures::shareWithDoctor($second, $this->doctorId, CarbonImmutable::now()->addDays(5));
    [$other, $sooner] = PeopleFixtures::patient('Kamal Hossain');
    VaultFixtures::shareWithDoctor(VaultFixtures::item($sooner, ['uploaded_by' => $other->id]), $this->doctorId, CarbonImmutable::now()->addDays(3));

    $props = ShareFixtures::consoleProps($this->doctor, '/console/shared-records');

    expect(VaultPagesContract::mismatchesFor('console/shared-records/index', $props, ownSide: false))->toBe([])
        ->and($props['mayRead'])->toBeTrue()
        ->and($props['people']['data'])->toBe([
            ['name' => 'Kamal Hossain', 'itemCount' => 1, 'endsAt' => '2027-01-18T06:00:00+00:00', 'url' => "/console/shared-records/{$sooner->id}"],
            ['name' => 'Rahima Begum', 'itemCount' => 2, 'endsAt' => '2027-01-20T06:00:00+00:00', 'url' => "/console/shared-records/{$this->person->id}"],
        ])
        ->and(ShareFixtures::doctorApp($this->doctor, '')->assertOk()->json('data'))->toBe([
            ['id' => $sooner->id, 'name' => 'Kamal Hossain', 'item_count' => 1, 'ends_at' => '2027-01-18T06:00:00+00:00'],
            ['id' => $this->person->id, 'name' => 'Rahima Begum', 'item_count' => 2, 'ends_at' => '2027-01-20T06:00:00+00:00'],
        ]);
});

it('opens one patient: the shared papers alone, and nothing that says there are others', function (): void {
    VaultFixtures::item($this->person, ['title' => 'Not shared']);
    $older = VaultFixtures::item($this->person, ['title' => 'X-ray', 'occurred_on' => '2020-02-03', 'kind' => 'image']);
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    VaultFixtures::shareWithDoctor($older, $this->doctorId);
    $url = "/console/shared-records/{$this->person->id}";

    $props = ShareFixtures::consoleProps($this->doctor, $url);
    $app = ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items")->assertOk();

    expect(VaultPagesContract::mismatchesFor('console/shared-records/person', $props, ownSide: false))->toBe([])
        ->and($props['personName'])->toBe('Rahima Begum')
        ->and($props['backUrl'])->toBe('/console/shared-records')
        ->and(array_column($props['items']['data'], 'title'))->toBe(['Blood test', 'X-ray'])
        ->and($props['items']['data'][1])->toBe(['kind' => 'image', 'title' => 'X-ray', 'occurredOn' => '2020-02-03', 'pageCount' => 0, 'url' => "{$url}/items/{$older->id}"])
        ->and($props['items']['data'][0]['pageCount'])->toBe(1)
        ->and($app->json('data.1'))->toBe(['id' => $older->id, 'kind' => 'image', 'title' => 'X-ray', 'occurred_on' => '2020-02-03', 'page_count' => 0])
        ->and((string) $app->getContent())->not->toContain('Not shared')
        ->and($app->headers->get('Cache-Control'))->toContain('no-store');
});

it('opens one paper: its pictures and nothing else', function (): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    $url = "/console/shared-records/{$this->person->id}";

    $props = ShareFixtures::consoleProps($this->doctor, "{$url}/items/{$this->item->id}");
    $app = ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items/{$this->item->id}")->assertOk();

    expect(VaultPagesContract::mismatchesFor('console/shared-records/item', $props, ownSide: false))->toBe([])
        ->and([$props['personName'], $props['title'], $props['kind'], $props['backUrl']])->toBe(['Rahima Begum', 'Blood test', $this->item->kind, $url])
        ->and($props['linkMinutes'])->toBeGreaterThan(0)
        ->and(ShareFixtures::console($this->doctor, $props['pages'][0]['url'])->assertOk()->streamedContent())->toBe('the picture')
        ->and(array_keys($app->json()))->toBe(['id', 'kind', 'title', 'occurred_on', 'pages'])
        ->and(ShareFixtures::doctorApp($this->doctor, $app->json('pages.0.url'))->assertOk()->streamedContent())->toBe('the picture')
        ->and($app->headers->get('Cache-Control'))->toContain('no-store');
});

it('takes the paper out of every read for each of the eight reasons', function (Closure $reason): void {
    $grant = VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDay());
    expect(swmPeople())->toBe([$this->person->id]);
    $page = "/console/shared-records/{$this->person->id}";
    // In the last minute of the share: an older picture link has run out by itself, and says so with 403.
    $this->clock->advance('1439 minutes');
    $picture = ShareFixtures::consoleProps($this->doctor, "{$page}/items/{$this->item->id}")['pages'][0]['url'];

    $reason->call($this, $grant);

    expect(swmPeople())->toBe([]);
    $app = ShareFixtures::doctorApp($this->doctor, '');
    // A doctor who is not approved has no list in the app at all; the page says so instead (the next test).
    ApprovedDoctor::idOf($this->doctor) === null ? $app->assertNotFound() : expect($app->assertOk()->json('data'))->toBe([]);
    foreach ([$page, "{$page}/items/{$this->item->id}", $picture] as $address) {
        ShareFixtures::console($this->doctor, $address)->assertNotFound();
    }
    ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items")->assertNotFound();
    ShareFixtures::doctorApp($this->doctor, "/{$this->person->id}/items/{$this->item->id}")->assertNotFound();
})->with([
    'the window is over' => [fn () => $this->clock->advance('1 minute')],
    'the share is stopped' => [fn (string $grant) => app(DoctorShares::class)->endOne($this->person->id, $grant)],
    'the person is erased' => [fn () => DB::table('persons')->where('id', $this->person->id)->update(['erased_at' => $this->clock->now()])],
    'the person is removed' => [fn () => DB::table('persons')->where('id', $this->person->id)->update(['deleted_at' => $this->clock->now()])],
    'the paper is deleted' => [fn () => $this->item->forceFill(['status' => 'deleted', 'deleted_at' => $this->clock->now()])->save()],
    'the paper is hidden from everyone' => [fn () => VaultFixtures::hide($this->item)],
    'the paper is hidden from this doctor' => [fn () => VaultFixtures::hide($this->item, $this->doctor)],
    'the account is switched off' => [fn () => DeletionFixtures::off($this->person)],
    'the doctor is suspended' => [fn () => DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false])],
]);

it('tells a doctor who is not approved now that there is no reading, and nothing about who shares or how much', function (string $status): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDay());
    expect(swmPeople())->toBe([$this->person->id]);
    DB::table('doctors')->where('id', $this->doctorId)->update(['status' => $status, 'is_bookable' => false]);

    $props = ShareFixtures::consoleProps($this->doctor, '/console/shared-records');
    // An open page asks for its rows alone, and must hear the reason with them.
    $partial = test()->withHeaders([...SettingsFixtures::inertia(), 'X-Inertia-Partial-Component' => 'console/shared-records/index', 'X-Inertia-Partial-Data' => 'people'])
        ->get('/console/shared-records')->assertOk()->json('props');
    test()->flushHeaders();
    $nothing = ['data' => [], 'meta' => ['limit' => 20, 'has_more' => false, 'next_cursor' => null], 'links' => ['next' => null]];

    expect(VaultPagesContract::mismatchesFor('console/shared-records/index', $props, ownSide: false))->toBe([])
        ->and($props)->toEqual(['people' => $nothing, 'mayRead' => false, 'withdrawn' => []])
        ->and(array_intersect_key($partial, $props))->toEqual(['people' => $nothing, 'mayRead' => false])
        ->and((string) ShareFixtures::console($this->doctor, '/console/shared-records')->getContent())->not->toContain('Rahima')->not->toContain($this->person->id)
        ->and(DB::table('access_logs')->count())->toBe(0);
    ShareFixtures::doctorApp($this->doctor, '')->assertNotFound();
})->with(['suspended', 'left']);

it('counts no paper it does not show: a hidden one beside a shared one says nothing', function (): void {
    $hidden = VaultFixtures::item($this->person, ['title' => 'Hidden']);
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId, CarbonImmutable::now()->addDays(2));
    VaultFixtures::shareWithDoctor($hidden, $this->doctorId, CarbonImmutable::now()->addDays(9));
    VaultFixtures::hide($hidden);

    $row = ShareFixtures::consoleProps($this->doctor, '/console/shared-records')['people']['data'][0];
    $items = ShareFixtures::consoleProps($this->doctor, "/console/shared-records/{$this->person->id}")['items'];

    expect([$row['itemCount'], $row['endsAt']])->toBe([1, '2027-01-17T06:00:00+00:00'])
        ->and(array_column($items['data'], 'title'))->toBe(['Blood test']);
});

it('gives nothing to another doctor, to somebody who is no doctor, or under a wrong address', function (): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    [$second] = VaultFixtures::doctor();
    [, $elsewhere] = PeopleFixtures::patient('Kamal Hossain');
    $page = "/console/shared-records/{$this->person->id}";

    expect(ShareFixtures::consoleProps($second, '/console/shared-records')['people']['data'])->toBe([]);
    ShareFixtures::console($second, $page)->assertNotFound();
    ShareFixtures::console($second, "{$page}/items/{$this->item->id}")->assertNotFound();
    ShareFixtures::console($this->doctor, '/console/shared-records/'.Str::uuid7())->assertNotFound();
    ShareFixtures::console($this->doctor, "/console/shared-records/{$elsewhere->id}/items/{$this->item->id}")->assertNotFound();
    foreach (['', "/{$this->person->id}/items", "/{$this->person->id}/items/{$this->item->id}"] as $path) {
        expect([401, 403, 404])->toContain(ShareFixtures::app($this->user, 'GET', "/doctor/shared-with-me{$path}")->getStatusCode());
    }
});

it('writes each open into the access log with the share as its reason, and the list of patients not', function (string $surface): void {
    VaultFixtures::shareWithDoctor($this->item, $this->doctorId);
    [$base, $open] = $surface === 'console'
        ? ['/console/shared-records', fn (string $url) => ShareFixtures::console($this->doctor, $url)]
        : ['', fn (string $url) => ShareFixtures::doctorApp($this->doctor, $url)];

    $open($base)->assertOk();
    expect(DB::table('access_logs')->count())->toBe(0);
    $open($base."/{$this->person->id}".($surface === 'console' ? '' : '/items'))->assertOk();
    $open($base."/{$this->person->id}/items/{$this->item->id}")->assertOk();

    $rows = DB::table('access_logs')->orderBy('id')->get(['user_id', 'role', 'person_id', 'subject_type', 'subject_id', 'basis'])->map(fn (object $row): array => (array) $row)->all();
    $common = ['user_id' => $this->doctor->id, 'role' => 'DOC', 'person_id' => $this->person->id];
    expect($rows)->toEqualCanonicalizing([
        [...$common, 'subject_type' => 'persons', 'subject_id' => $this->person->id, 'basis' => 'share'],
        [...$common, 'subject_type' => 'vault_items', 'subject_id' => $this->item->id, 'basis' => 'share'],
    ]);
})->with(['console', 'doctor app']);

it('pages the patients and the papers of one patient, without a gap and without a second look at any', function (): void {
    $people = [];
    for ($i = 0; $i < 22; $i++) {
        [$user, $person] = PeopleFixtures::patient("Patient {$i}");
        // Ten patients share one end: the id decides among them.
        VaultFixtures::shareWithDoctor(VaultFixtures::item($person, ['uploaded_by' => $user->id]), $this->doctorId, CarbonImmutable::now()->addHours($i < 10 ? 5 : 6 + $i));
        $people[] = $person->id;
    }
    $papers = collect(range(1, 22))->map(function (): string {
        $item = VaultFixtures::item(PeopleFixtures::patient('Unused')[1], ['person_id' => test()->person->id, 'uploaded_by' => test()->user->id, 'occurred_on' => '2026-12-01']);
        VaultFixtures::shareWithDoctor($item, test()->doctorId);

        return $item->id;
    })->all();
    $walk = function (string $url, string $prop): array {
        $first = ShareFixtures::consoleProps($this->doctor, $url)[$prop];
        $second = ShareFixtures::consoleProps($this->doctor, $first['links']['next'])[$prop];
        expect($first['data'])->toHaveCount(20)->and($second['meta']['has_more'])->toBeFalse();

        return array_map(fn (array $row): string => basename($row['url']), [...$first['data'], ...$second['data']]);
    };

    $seenPeople = $walk('/console/shared-records', 'people');
    expect($seenPeople)->toHaveCount(23)
        ->and($seenPeople)->toEqualCanonicalizing([...$people, $this->person->id])
        ->and($walk("/console/shared-records/{$this->person->id}", 'items'))->toBe(array_reverse($papers));
});

it('costs the same number of questions for 2 patients and papers and for 20', function (): void {
    $count = function (int $more, string $url): int {
        for ($i = 0; $i < $more; $i++) {
            [$user, $person] = PeopleFixtures::patient();
            VaultFixtures::shareWithDoctor(VaultFixtures::item($person, ['uploaded_by' => $user->id]), $this->doctorId);
            VaultFixtures::shareWithDoctor(VaultItem::factory()->create(['person_id' => $this->person->id, 'uploaded_by' => $this->user->id]), $this->doctorId);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        ShareFixtures::console($this->doctor, $url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    foreach (['/console/shared-records', "/console/shared-records/{$this->person->id}"] as $url) {
        $count(1, $url);
        expect($count(17, $url))->toBe($count(1, $url));
    }
});
