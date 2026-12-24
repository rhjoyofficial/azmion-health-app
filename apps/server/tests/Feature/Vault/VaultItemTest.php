<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Models\TimelineEntry;
use App\Modules\Vault\Models\VaultItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ActingFor;
use Tests\Support\ContentFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPagesContract;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decisions 12, 14, 17, 18, 21, 22 and 57: the list with its filters and its private search word, one paper as each
 * reader sees it, and Edit.
 */

/** The kinds of readers, and whether each is the own side. */
const VIT_READERS = [
    'own' => ['own', true], 'family manager' => ['family manager', true],
    'caregiver' => ['caregiver with vault_all', false], 'adult with a share' => ['adult with a family share', false],
];

beforeEach(function (): void {
    $this->withoutVite(); // the page files come with the page group: here the props are what counts
    $this->clock = VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->vault = "/app/people/{$this->person->id}/vault";
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A visit of a vault page with a search word in the header. */
function vitSearch(string $url, string $word, bool $encoded = false): TestResponse
{
    app()->forgetScopedInstances();

    return test()->withHeaders(['X-Dorodi-Search' => $encoded ? $word : rawurlencode($word)])->get($url);
}

/** @return array<string, mixed> the props of the page, `errors` included */
function vitProps(TestResponse $page): array
{
    return json_decode((string) json_encode($page->assertOk()->viewData('page')), true)['props'];
}

/** What a body has that its schema in openapi.yaml does not, or the other way round. @param array<string, mixed> $body @return list<string> */
function vitSchemaProblems(string $schema, array $body): array
{
    static $file = null;
    $file ??= Yaml::parseFile(base_path('openapi/openapi.yaml'));
    $shape = $file['components']['schemas'][$schema];

    return [
        ...array_map(fn (string $key): string => "{$key} is missing", array_values(array_diff($shape['required'], array_keys($body)))),
        ...array_map(fn (string $key): string => "{$key} is not in the schema", array_values(array_diff(array_keys($body), array_keys($shape['properties'])))),
    ];
}

/** Edit, sent by the item page. @param array<string, mixed> $data */
function vitEdit(VaultItem $item, array $data): TestResponse
{
    $url = "/app/people/{$item->person_id}/vault/items/{$item->id}";

    return PeopleFixtures::form('patch', $url, $data + ['title' => $item->title, 'kind' => $item->kind, 'occurred_on' => $item->occurred_on->format('Y-m-d')], $url);
}

function vitVersion(VaultItem $item): string
{
    [, $props] = PeopleFixtures::page("/app/people/{$item->person_id}/vault/items/{$item->id}");

    return (string) $props['own']['change']['version'];
}

/** @return list<string> "basis subject_type subject_id" of each access-log row */
function vitReads(): array
{
    return DB::table('access_logs')->orderBy('occurred_at')->orderBy('id')->get()->map(fn (object $row): string => "{$row->basis} {$row->subject_type} {$row->subject_id}")->all();
}

describe('the list', function (): void {
    it('shows each reader exactly what the contract allows', function (string $kind, bool $ownSide): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        VaultPapers::paper($person, 3, ['title' => 'Blood test', 'occurred_on' => '2027-01-02']);
        PeopleFixtures::web($viewer);

        [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/vault");

        expect($component)->toBe('patient/vault/index')
            ->and(VaultPagesContract::mismatchesFor($component, $props, $ownSide))->toBe([])
            ->and($props['personName'])->toBe($person->display_name)
            ->and(array_map(fn (array $row): array => [$row['title'], $row['occurredOn'], $row['pageCount']], $props['items']['data']))->toBe([['Blood test', '2027-01-02', 3]])
            ->and($props['addUrl'] === null)->toBe($kind === 'adult with a family share')
            ->and(vitReads())->toBe($kind === 'own' ? [] : [($kind === 'adult with a family share' ? 'share' : 'acting_for')." persons {$person->id}"]);
    })->with(VIT_READERS);

    it('opens the own vault at /app/vault', function (): void {
        VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);

        [$component, $props] = PeopleFixtures::page('/app/vault');

        expect($component)->toBe('patient/vault/index')->and(array_column($props['items']['data'], 'title'))->toBe(['Blood test']);
    });

    it('is not there for anybody else', function (string $kind): void {
        [$visitor, $person] = VaultFixtures::visitor($kind);
        PeopleFixtures::web($visitor);

        PeopleFixtures::visit("/app/people/{$person->id}/vault")->assertNotFound();
        expect(vitReads())->toBe([]);
    })->with(['stranger', 'adult without a share', 'caregiver with other scopes']);

    it('pages by the day of the paper, the newest first, 20 at a time and never more than 50', function (): void {
        foreach (range(1, 60) as $i) {
            $this->clock->advance('1 second');
            VaultFixtures::item($this->person, ['title' => "Paper {$i}", 'occurred_on' => $i <= 30 ? '2027-01-02' : '2027-01-01']);
        }
        PeopleFixtures::web($this->user);
        $titles = [];
        $url = $this->vault;
        for ($round = 0; $url !== null && $round < 5; $round++) {
            [$component, $props] = PeopleFixtures::page($url);
            expect(count($props['items']['data']))->toBeLessThanOrEqual(20);
            $cursor = $props['items']['meta']['next_cursor'];
            expect($cursor === null ? [] : VaultPagesContract::cursorMismatches($component, $cursor))->toBe([]);
            $titles = [...$titles, ...array_column($props['items']['data'], 'title')];
            $url = $props['items']['links']['next'];
        }
        $expected = array_map(fn (int $i): string => "Paper {$i}", [...range(30, 1), ...range(60, 31)]);

        expect($titles)->toBe($expected)
            ->and(count(PeopleFixtures::page("{$this->vault}?limit=500")[1]['items']['data']))->toBe(50);
    });

    it('filters by kind and by day', function (string $query, array $titles): void {
        VaultFixtures::item($this->person, ['title' => 'old report', 'kind' => 'report', 'occurred_on' => '2026-12-01']);
        VaultFixtures::item($this->person, ['title' => 'new report', 'kind' => 'report', 'occurred_on' => '2027-01-05']);
        VaultFixtures::item($this->person, ['title' => 'picture', 'kind' => 'image', 'occurred_on' => '2027-01-10']);
        PeopleFixtures::web($this->user);

        expect(array_column(PeopleFixtures::page("{$this->vault}?{$query}")[1]['items']['data'], 'title'))->toBe($titles);
    })->with([
        ['filter[kind]=report', ['new report', 'old report']],
        ['filter[from]=2027-01-05', ['picture', 'new report']],
        ['filter[to]=2027-01-05', ['new report', 'old report']],
        ['filter[kind]=report&filter[from]=2027-01-01&filter[to]=2027-01-31', ['new report']],
    ]);

    it('refuses a filter, a day or an order it does not know', function (string $query, string $field): void {
        PeopleFixtures::api('GET', "/api/v1/me/vault-items?{$query}", [], PeopleFixtures::app($this->user))
            ->assertStatus(422)->assertJsonPath('code', 'invalid_list_query')->assertJsonStructure(['errors' => [$field]]);
    })->with([
        ['filter[kind]=letter', 'filter.kind'],
        ['filter[from]=2027-02-30', 'filter.from'],
        ['filter[to]=soon', 'filter.to'],
        ['filter[title]=blood', 'filter.title'],
        ['sort=title', 'sort'],
    ]);

    it('costs the same number of queries for 2 papers and for 20', function (): void {
        PeopleFixtures::web($this->user);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            PeopleFixtures::visit($this->vault)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        VaultPapers::paper($this->person, 2);
        VaultPapers::paper($this->person, 2);
        $count();
        $few = $count();
        foreach (range(1, 18) as $i) {
            VaultPapers::paper($this->person, 2);
        }

        expect($count())->toBe($few);
    });

    it('leaves out a hidden paper without a word, but not for the own side', function (string $kind, bool $ownSide): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        VaultFixtures::hide(VaultFixtures::item($person, ['title' => 'HIV test']));
        VaultFixtures::item($person, ['title' => 'Blood test']);
        PeopleFixtures::web($viewer);

        $page = PeopleFixtures::visit("/app/people/{$person->id}/vault")->assertOk();

        expect(str_contains((string) $page->getContent(), 'HIV'))->toBe($ownSide);
    })->with(VIT_READERS);

    it('tells the own side about shares with doctors, and nobody else', function (): void {
        $item = VaultFixtures::item($this->person);
        PeopleFixtures::web($this->user);
        expect(PeopleFixtures::page($this->vault)[1]['own']['shareLine'])->toBeNull();

        VaultFixtures::shareWithDoctor($item, VaultFixtures::doctor()[1]);
        expect(PeopleFixtures::page($this->vault)[1]['own']['shareLine'])->toBe(['doctorsNow' => 1, 'lastSharedAt' => '2027-01-15T06:00:00Z']);

        $this->clock->advance('8 days');
        PeopleFixtures::web($this->user);
        expect(PeopleFixtures::page($this->vault)[1]['own']['shareLine'])->toBeNull();
    });
});

describe('the search word', function (): void {
    it('finds a title in any case, in two scripts, and takes the signs of LIKE as they are', function (string $word, array $titles): void {
        foreach (['Blood TEST', 'রক্ত পরীক্ষা', '100% sugar_free', 'X-ray'] as $i => $title) {
            VaultFixtures::item($this->person, ['title' => $title, 'occurred_on' => '2027-01-0'.($i + 1)]);
        }
        PeopleFixtures::web($this->user);

        expect(array_column(vitProps(vitSearch($this->vault, $word))['items']['data'], 'title'))->toBe($titles);
    })->with([
        ['blood test', ['Blood TEST']], ['  LOOD ', ['Blood TEST']], ['রক্ত', ['রক্ত পরীক্ষা']],
        ['0%', ['100% sugar_free']], ['%%', []], ['r_f', ['100% sugar_free']], ['__', []], ['\\\\', []],
    ]);

    it('is nowhere in an answer, also not in the address of the next page', function (): void {
        foreach (range(1, 25) as $i) {
            VaultFixtures::item($this->person, ['title' => "Zebra {$i}", 'occurred_on' => '2027-01-02']);
        }
        VaultFixtures::item($this->person, ['title' => 'Blood', 'occurred_on' => '2027-01-03']);
        PeopleFixtures::web($this->user);
        $first = vitSearch("{$this->vault}?filter[kind]=report", 'zEbRa');
        $next = vitProps($first)['items']['links']['next'];
        $second = vitSearch($next, 'zEbRa');

        expect($next)->toContain('filter')->toContain('cursor')
            ->and($first->getContent().$second->getContent().json_encode(session()->all()))->not->toContain('zEbRa')
            ->and(array_unique(array_map(fn (string $title): string => substr($title, 0, 5), array_column([...vitProps($first)['items']['data'], ...vitProps($second)['items']['data']], 'title'))))->toBe(['Zebra'])
            ->and(count(vitProps($second)['items']['data']))->toBe(5);

        $headers = PeopleFixtures::app($this->user) + ['X-Dorodi-Search' => 'zEbRa'];
        $app = PeopleFixtures::api('GET', '/api/v1/me/vault-items', [], $headers)->assertOk();
        expect($app->json('data'))->toHaveCount(20)
            ->and($app->getContent().PeopleFixtures::api('GET', $app->json('links.next'), [], $headers)->assertOk()->getContent())->not->toContain('zEbRa');
    });

    it('comes back in errors.search when it cannot be used, on the same page and without the word', function (string $word): void {
        VaultFixtures::item($this->person, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);

        $page = vitSearch($this->vault, $word, encoded: true);
        $props = vitProps($page);

        expect($props['errors'])->toBe(['search' => '2 থেকে 60টি অক্ষর লিখুন।'])
            ->and($props['items']['data'])->toBe([])
            ->and($props['items']['links'])->toBe(['next' => null]);

        $app = PeopleFixtures::api('GET', '/api/v1/me/vault-items', [], PeopleFixtures::app($this->user) + ['X-Dorodi-Search' => $word, 'Accept-Language' => 'en']);
        $app->assertStatus(422)->assertJsonPath('code', 'search_length')->assertJsonPath('errors.search.0', 'Type 2 to 60 characters.');
    })->with([
        'one sign' => ['a'], 'one sign with blanks' => ['%20a%20'], 'one Bangla sign' => [rawurlencode('ক')],
        '61 signs' => [str_repeat('a', 61)], 'broken bytes' => ['ab%FFcd'], 'a zero byte' => ['ab%00cd'],
    ]);

    it('sends the error also when the page asks for the list alone', function (): void {
        PeopleFixtures::web($this->user);
        $version = json_decode((string) json_encode(PeopleFixtures::visit($this->vault)->viewData('page')), true)['version'];
        app()->forgetScopedInstances();

        $answer = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'patient/vault/index',
            'X-Inertia-Partial-Data' => 'items', 'X-Dorodi-Search' => 'a'])->get($this->vault)->assertOk();

        expect($answer->json('props.errors.search'))->toBe('2 থেকে 60টি অক্ষর লিখুন।')
            ->and(array_key_exists('personName', $answer->json('props')))->toBeFalse();
    });

    it('is no search at all when it is empty', function (): void {
        VaultFixtures::item($this->person, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);

        expect(vitProps(vitSearch($this->vault, '%20', encoded: true))['items']['data'])->toHaveCount(1);
    });
});

describe('one paper', function (): void {
    it('shows each reader exactly what the contract allows', function (string $kind, bool $ownSide): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        $item = VaultPapers::paper($person, 2, ['title' => 'Blood test', 'kind' => 'report', 'occurred_on' => '2027-01-02']);
        PeopleFixtures::web($viewer);

        [$component, $props] = PeopleFixtures::page("/app/people/{$person->id}/vault/items/{$item->id}");

        expect($component)->toBe('patient/vault/item')
            ->and(VaultPagesContract::mismatchesFor($component, $props, $ownSide))->toBe([])
            ->and([$props['personName'], $props['title'], $props['occurredOn'], array_column($props['pages'], 'page')])->toBe([$person->display_name, 'Blood test', '2027-01-02', [1, 2]])
            ->and($props['mayDownload'])->toBe($kind !== 'adult with a family share')
            ->and(vitReads())->toBe($kind === 'own' ? [] : [($kind === 'adult with a family share' ? 'share' : 'acting_for')." vault_items {$item->id}"]);
    })->with(VIT_READERS);

    it('is a 404 when it is hidden from the reader, deleted, of another person or not an upload', function (): void {
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        [, $other] = PeopleFixtures::patient('Kamal Hossain');
        VaultFixtures::hide($hidden = VaultFixtures::item($this->person));
        $gone = [
            $hidden->id,
            VaultFixtures::item($this->person, ['status' => 'deleted', 'deleted_at' => $this->clock->now()])->id,
            VaultFixtures::item($other)->id,
            VaultFixtures::item($this->person, ['source' => 'system'])->id,
        ];
        PeopleFixtures::web($caregiver);
        foreach ($gone as $id) {
            PeopleFixtures::visit("{$this->vault}/items/{$id}")->assertNotFound();
        }
        $headers = PeopleFixtures::app($caregiver);
        foreach ($gone as $id) {
            PeopleFixtures::api('GET', "/api/v1/profiles/{$this->person->id}/vault-items/{$id}", [], $headers)->assertNotFound();
            PeopleFixtures::api('GET', "/api/v1/profiles/{$this->person->id}/vault-items/{$id}/pages", [], $headers)->assertNotFound();
        }

        expect(vitReads())->toBe([]);
    });

    it('logs a reload for fresh links as an opening', function (): void {
        [$viewer, $person] = VaultFixtures::visitor('caregiver with vault_all');
        $item = VaultPapers::paper($person);
        PeopleFixtures::web($viewer);
        $url = "/app/people/{$person->id}/vault/items/{$item->id}";
        $version = json_decode((string) json_encode(PeopleFixtures::visit($url)->viewData('page')), true)['version'];
        app()->forgetScopedInstances();

        $reload = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'patient/vault/item', 'X-Inertia-Partial-Data' => 'pages'])->get($url);

        expect($reload->assertOk()->json('props.pages'))->toHaveCount(1)
            ->and(vitReads())->toHaveCount(2);
    });

    it('says who added it, by a name and never by a phone number', function (): void {
        $caregiver = ActingFor::asCaregiver($this->person, ['vault_all']);
        DB::table('persons')->where('user_id', $caregiver->id)->update(['display_name' => 'Salma Akter']);
        $theirs = VaultPapers::paper($this->person, 1, ['uploaded_by' => $caregiver->id]);
        PeopleFixtures::web($this->user);
        $name = fn (): ?string => PeopleFixtures::page("{$this->vault}/items/{$theirs->id}")[1]['own']['uploadedByName'];
        expect($name())->toBe('Salma Akter');

        DB::table('persons')->where('user_id', $caregiver->id)->update(['deleted_at' => $this->clock->now()]);
        expect($name())->toBeNull();
    });

    it('gives the original PDF to the own side, says when it was not kept, and nothing when nobody knows', function (): void {
        $kept = VaultPapers::paper($this->person, 1, ['original_file_id' => VaultPapers::file($this->person->id, 'the pdf', 'application/pdf')->id]);
        $lost = VaultPapers::paper($this->person);
        VaultPapers::upload($this->user, $this->person, [], ['from_pdf' => true, 'status' => 'confirmed', 'vault_item_id' => $lost->id]);
        $photo = VaultPapers::paper($this->person);
        VaultPapers::upload($this->user, $this->person, [], ['status' => 'confirmed', 'vault_item_id' => $photo->id]);
        $old = VaultPapers::paper($this->person);
        PeopleFixtures::web($this->user);
        $original = fn (VaultItem $item): ?array => PeopleFixtures::page("{$this->vault}/items/{$item->id}")[1]['own']['original'];

        expect($original($kept)['url'] ?? '')->toContain('signature=')
            ->and($original($lost))->toBe(['url' => null])
            ->and($original($photo))->toBeNull()
            ->and($original($old))->toBeNull();
    });

    it('says when another paper has the same first page, on every opening, to the own side only', function (): void {
        $sameBytes = fn (string $title): VaultItem => VaultPapers::paper($this->person, 1, ['title' => $title]);
        [$first, $second, $deleted] = [$sameBytes('March report'), $sameBytes('March report again'), $sameBytes('Deleted copy')];
        foreach ([$first, $second, $deleted] as $item) {
            DB::table('files')->where('id', $item->file_id)->update(['sha256' => DB::raw("decode(repeat('cd', 32), 'hex')")]);
        }
        DB::table('vault_items')->where('id', $deleted->id)->update(['status' => 'deleted', 'deleted_at' => $this->clock->now()]);
        $alone = VaultPapers::paper($this->person);
        PeopleFixtures::web($this->user);
        $hint = fn (VaultItem $item): ?array => PeopleFixtures::page("{$this->vault}/items/{$item->id}")[1]['own']['duplicateOf'];

        expect($hint($second))->toBe(['title' => 'March report', 'url' => "{$this->vault}/items/{$first->id}"])
            ->and($hint($first)['title'] ?? null)->toBe('March report again')
            ->and($hint($alone))->toBeNull();
    });

    it('offers Hide, or Show again and no share while it is hidden from everyone', function (): void {
        $item = VaultPapers::paper($this->person);
        PeopleFixtures::web($this->user);
        $own = fn (): array => PeopleFixtures::page("{$this->vault}/items/{$item->id}")[1]['own'];
        expect($own()['hide'])->toBe(['itemId' => $item->id, 'hideUrl' => "/app/people/{$this->person->id}/hidden-items", 'showAgainUrl' => null])
            ->and($own()['shareUrl'])->toBe("{$this->vault}/shares/new?item={$item->id}");

        // Hidden from one adult only: that stays on the sharing page.
        VaultFixtures::hide($item, PeopleFixtures::patient('Jamal Uddin')[0]);
        expect($own()['hide']['showAgainUrl'])->toBeNull()->and($own()['shareUrl'])->not->toBeNull();

        VaultFixtures::hide($item);
        $rule = DB::table('privacy_rules')->where('item_id', $item->id)->whereNull('hidden_from_user_id')->value('id');
        expect($own()['hide'])->toBe(['itemId' => $item->id, 'hideUrl' => null, 'showAgainUrl' => "/app/people/{$this->person->id}/hidden-items/{$rule}"])
            ->and($own()['shareUrl'])->toBeNull();
    });

    it('offers no Edit and no Delete for a paper a doctor or the system made', function (): void {
        $item = VaultFixtures::item($this->person, ['source' => 'system']);
        PeopleFixtures::web($this->user);

        expect(PeopleFixtures::page("{$this->vault}/items/{$item->id}")[1]['own']['change'])->toBeNull();
    });
});

describe('the app', function (): void {
    it('gives each reader the reviewed schema, and the version to the own side only', function (string $kind, bool $ownSide): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        $item = VaultPapers::paper($person, 2, ['title' => 'Blood test']);
        $headers = PeopleFixtures::app($viewer);
        $base = "/api/v1/profiles/{$person->id}/vault-items";

        $list = PeopleFixtures::api('GET', $base, [], $headers)->assertOk();
        $one = PeopleFixtures::api('GET', "{$base}/{$item->id}", [], $headers)->assertOk();
        $pages = PeopleFixtures::api('GET', "{$base}/{$item->id}/pages", [], $headers)->assertOk();

        expect($list->json('data'))->toBe([['id' => $item->id, 'kind' => 'report', 'title' => 'Blood test', 'occurred_on' => $item->occurred_on->format('Y-m-d'), 'page_count' => 2]])
            ->and(vitSchemaProblems($ownSide ? 'VaultItemOwn' : 'VaultItem', $one->json()))->toBe([])
            ->and($one->json('pages'))->toHaveCount(2)
            ->and($one->json('may_download'))->toBe($kind !== 'adult with a family share')
            ->and(vitSchemaProblems('VaultItemPage', $one->json('pages.0')))->toBe([])
            ->and(array_column($pages->json('data'), 'page'))->toBe([1, 2])
            ->and($one->headers->has('ETag'))->toBe($ownSide)
            ->and($list->headers->has('ETag'))->toBeFalse();
        foreach ([$list, $one, $pages] as $answer) {
            expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
        }
        expect(vitReads())->toHaveCount($kind === 'own' ? 0 : 3);
    })->with(VIT_READERS);

    it('adds a paper and answers with it: the version for the own side only', function (string $kind, bool $ownSide): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        $upload = VaultPapers::upload($viewer, $person);

        $added = PeopleFixtures::api('POST', "/api/v1/profiles/{$person->id}/vault-items", ['upload_id' => $upload->id, 'kind' => 'image', 'title' => 'X-ray', 'occurred_on' => '2027-01-10'],
            PeopleFixtures::app($viewer) + ['Idempotency-Key' => fake()->uuid()])->assertCreated();

        expect(vitSchemaProblems($ownSide ? 'VaultItemOwn' : 'VaultItem', $added->json()))->toBe([])
            ->and($added->json('title'))->toBe('X-ray')
            ->and($added->json('pages'))->toHaveCount(1)
            ->and($added->headers->has('ETag'))->toBe($ownSide)
            ->and((string) $added->headers->get('Cache-Control'))->toContain('no-store');
    })->with([VIT_READERS['own'], VIT_READERS['family manager'], VIT_READERS['caregiver']]);
});

describe('Edit', function (): void {
    it('changes title, kind and day, and the line on the timeline with them', function (): void {
        $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);
        $version = vitVersion($item);

        vitEdit($item, ['title' => ' X-ray of the hand ', 'kind' => 'image', 'occurred_on' => '2026-12-31', 'version' => $version])->assertStatus(303)->assertSessionHasNoErrors();

        $item->refresh();
        $entry = TimelineEntry::query()->sole();
        $audit = DB::table('audit_logs')->where('action', 'vault.item.updated')->sole();
        expect([$item->title, $item->kind, $item->occurred_on->format('Y-m-d')])->toBe(['X-ray of the hand', 'image', '2026-12-31'])
            ->and([$entry->title, $entry->kind, $entry->occurred_at->format('Y-m-d H:i')])->toBe(['X-ray of the hand', 'report', '2026-12-30 18:00'])
            ->and(vitVersion($item))->not->toBe($version)
            ->and($audit->subject_id)->toBe($item->id)
            ->and($audit->before.$audit->after)->not->toContain('Blood')->not->toContain('X-ray');
    });

    it('refuses a page that is no longer the newest: 409 with the page again, and 412 in the app', function (): void {
        $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);
        $old = vitVersion($item);
        vitEdit($item, ['title' => 'First', 'version' => $old])->assertStatus(303);

        vitEdit($item, ['title' => 'Second', 'version' => $old])->assertStatus(409)->assertHeader('X-Inertia-Redirect', url("{$this->vault}/items/{$item->id}"));
        vitEdit($item, ['title' => 'Second'])->assertStatus(409);
        $url = "/api/v1/profiles/{$this->person->id}/vault-items/{$item->id}";
        $headers = PeopleFixtures::app($this->user);
        PeopleFixtures::api('PATCH', $url, ['title' => 'Second'], $headers + ['If-Match' => $old])->assertStatus(412)->assertJsonPath('code', 'stale_write');

        expect($item->refresh()->title)->toBe('First');
    });

    it('takes one field alone in the app and answers with the paper and its new version', function (): void {
        $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test', 'kind' => 'report', 'occurred_on' => '2027-01-02']);
        $url = "/api/v1/profiles/{$this->person->id}/vault-items/{$item->id}";
        $headers = PeopleFixtures::app($this->user);
        $version = (string) PeopleFixtures::api('GET', $url, [], $headers)->headers->get('ETag');

        $saved = PeopleFixtures::api('PATCH', $url, ['title' => 'Sugar test'], $headers + ['If-Match' => $version])->assertOk();

        expect(vitSchemaProblems('VaultItemOwn', $saved->json()))->toBe([])
            ->and([$saved->json('title'), $saved->json('kind'), $saved->json('occurred_on')])->toBe(['Sugar test', 'report', '2027-01-02'])
            ->and($saved->headers->get('ETag'))->toBe(PeopleFixtures::api('GET', $url, [], $headers)->headers->get('ETag'))->not->toBe($version);
    });

    it('never moves a paper to another person', function (): void {
        [, $other] = PeopleFixtures::patient('Kamal Hossain');
        $item = VaultPapers::paper($this->person);
        PeopleFixtures::web($this->user);

        vitEdit($item, ['version' => vitVersion($item), 'person_id' => $other->id, 'source' => 'system']);

        expect($item->refresh()->only(['person_id', 'source']))->toBe(['person_id' => $this->person->id, 'source' => 'upload']);
    });

    it('is not there for a reader who may not change', function (string $kind): void {
        [$viewer, $person] = VaultFixtures::visitor($kind);
        $item = VaultPapers::paper($person, 1, ['title' => 'Blood test']);
        PeopleFixtures::web($viewer);

        vitEdit($item, ['title' => 'Mine', 'version' => 'x'])->assertNotFound();

        expect($item->refresh()->title)->toBe('Blood test');
    })->with(['caregiver with vault_all', 'adult with a family share', 'stranger']);

    it('leaves a paper of a doctor or the system as it is', function (string $source): void {
        $item = VaultFixtures::item($this->person, ['source' => $source, 'title' => 'Discharge paper']);

        PeopleFixtures::api('PATCH', "/api/v1/profiles/{$this->person->id}/vault-items/{$item->id}", ['title' => 'Mine'], PeopleFixtures::app($this->user) + ['If-Match' => '"x"'])
            ->assertStatus(409)->assertJsonPath('code', 'clinical_document');

        expect($item->refresh()->title)->toBe('Discharge paper');
    })->with(['consult', 'partner_lab', 'ocr', 'system']);

    it('checks the fields like a new paper', function (array $wrong, string $field): void {
        $item = VaultPapers::paper($this->person, 1, ['title' => 'Blood test']);
        PeopleFixtures::web($this->user);

        vitEdit($item, $wrong + ['version' => vitVersion($item)])->assertSessionHasErrors($field);

        expect($item->refresh()->title)->toBe('Blood test');
    })->with([
        [['title' => ' '], 'title'], [['kind' => 'lab_result'], 'kind'], [['occurred_on' => '2027-01-16'], 'occurred_on'],
    ]);
});

it('shows the add page with the limits of the settings, to those who may upload', function (string $kind, bool $allowed): void {
    [$viewer, $person] = VaultFixtures::visitor($kind);
    PeopleFixtures::web($viewer);
    $url = "/app/people/{$person->id}/vault/add";
    if (! $allowed) {
        PeopleFixtures::visit($url)->assertNotFound();

        return;
    }

    [$component, $props] = PeopleFixtures::page($url);

    expect($component)->toBe('patient/vault/add')
        ->and(VaultPagesContract::typeMismatches('VaultAddPageProps', $props))->toBe([])
        ->and($props['rules']['accept'])->toEqualCanonicalizing(['application/pdf', 'image/jpeg', 'image/png'])
        ->and($props['personName'])->toBe(Person::query()->findOrFail($person->id)->display_name);
})->with([['own', true], ['family manager', true], ['caregiver with vault_all', true], ['adult with a family share', false], ['stranger', false]]);
