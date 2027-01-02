<?php

declare(strict_types=1);

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fixtures\Core\KitListItem;

/*
 * 60 rows on only 4 distinct created_at values (two with microseconds) and random v4 ids,
 * so every page boundary falls inside a run of equal times and id order disagrees with insert order.
 */
beforeEach(function (): void {
    KitListItem::createTable();
    config()->set('core.pagination.default_size', 20);
    config()->set('core.pagination.max_size', 100);

    $times = ['2027-01-15 06:00:00+00', '2027-01-15 06:00:00.000001+00', '2027-01-15 06:00:00.5+00', '2027-01-16 00:00:00+00'];
    $rows = [];
    foreach (range(0, 59) as $i) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'status' => $i % 3 === 0 ? 'closed' : 'open',
            'rank' => $i % 5,
            'title' => "item {$i}",
            'created_at' => $times[$i % 4],
            'updated_at' => $times[$i % 4],
        ];
    }
    DB::table('kit_list_items')->insert($rows);

    $list = fn (Request $request) => ListQuery::from($request)
        ->filters([
            'status' => 'status',
            'title' => fn (Builder $q, string $v) => $q->where('title', $v)->orWhere('title', "{$v} copy"),
        ])
        ->sorts('created_at', 'rank');
    $shape = fn (KitListItem $item) => ['id' => $item->id, 'status' => $item->status];

    Route::get('/api/v1/_kit/items', fn (Request $r) => $list($r)->cursor(KitListItem::query())->through($shape));
    Route::get('/api/v1/_kit/admin-items', fn (Request $r) => $list($r)->pages(KitListItem::query())->through($shape));
    Route::get('/api/v1/_kit/open-items', fn (Request $r) => $list($r)->cursor(KitListItem::query()->where('status', 'open'))->through($shape));
});

/** @return list<string> ids in the order PostgreSQL itself gives for the same sort */
function kitExpectedOrder(string $orderBy, ?string $status = null): array
{
    return DB::table('kit_list_items')
        ->when($status, fn ($q) => $q->where('status', $status))
        ->orderByRaw($orderBy)
        ->pluck('id')
        ->all();
}

/** Walks every page through the real HTTP route; returns ids in the order they arrived. */
function kitWalk(string $query): array
{
    $ids = [];
    $url = "/api/v1/_kit/items?{$query}";
    for ($pages = 0; $url !== null; $pages++) {
        expect($pages)->toBeLessThan(100);
        $json = test()->getJson($url)->assertOk()->json();
        $ids = [...$ids, ...array_column($json['data'], 'id')];
        expect($json['meta']['has_more'])->toBe($json['links']['next'] !== null);
        $url = $json['links']['next'];
    }

    return $ids;
}

it('walks every row exactly once, newest first, with ties split by id', function (int $limit): void {
    $ids = kitWalk("limit={$limit}");

    expect($ids)->toHaveCount(60)
        ->and(array_unique($ids))->toHaveCount(60)
        ->and($ids)->toBe(kitExpectedOrder('created_at desc, id desc'));
})->with([1, 7, 20, 59, 60, 100]);

it('walks every row exactly once in ascending order and on a column full of ties', function (string $sort, string $orderBy): void {
    $ids = kitWalk("limit=7&sort={$sort}");

    expect($ids)->toBe(kitExpectedOrder($orderBy))
        ->and(array_unique($ids))->toHaveCount(60);
})->with([
    ['created_at', 'created_at asc, id asc'],
    ['rank', 'rank asc, id asc'],
    ['-rank', 'rank desc, id desc'],
]);

it('walks no list that somebody has sorted before: its cursor would not hold that order', function (): void {
    expect(fn () => ListQuery::from(Request::create('/'))->cursor(KitListItem::query()->orderBy('rank')))->toThrow(LogicException::class);
});

it('keeps filters on every page of the walk', function (): void {
    expect(kitWalk('limit=6&filter[status]=open'))->toBe(kitExpectedOrder('created_at desc, id desc', 'open'));
});

it('answers in the envelope {data, meta, links}', function (): void {
    $response = $this->getJson('/api/v1/_kit/items?limit=5')->assertOk();

    $response->assertJsonStructure(['data' => [['id', 'status']], 'meta' => ['limit', 'has_more', 'next_cursor'], 'links' => ['next']])
        ->assertJsonPath('meta.limit', 5)
        ->assertJsonPath('meta.has_more', true)
        ->assertJsonCount(5, 'data');
    expect($response->json('links.next'))->toContain('cursor='.$response->json('meta.next_cursor'))
        ->and(array_keys($response->json()))->toBe(['data', 'meta', 'links']);
});

it('uses the default size and stops at the ceiling instead of failing', function (): void {
    $this->getJson('/api/v1/_kit/items')->assertJsonPath('meta.limit', 20)->assertJsonCount(20, 'data');

    config()->set('core.pagination.max_size', 25);
    $this->getJson('/api/v1/_kit/items?limit=500')->assertJsonPath('meta.limit', 25)->assertJsonCount(25, 'data');
});

it('ends with has_more false and no next link', function (): void {
    $this->getJson('/api/v1/_kit/items?limit=100')
        ->assertJsonCount(60, 'data')
        ->assertJsonPath('meta.has_more', false)
        ->assertJsonPath('meta.next_cursor', null)
        ->assertJsonPath('links.next', null);
});

it('refuses what the list does not offer with a 422 problem', function (string $query, string $field): void {
    $response = $this->getJson("/api/v1/_kit/items?{$query}");

    $response->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 422)
        ->assertJsonPath('code', 'invalid_list_query')
        ->assertJsonPath('instance', '/api/v1/_kit/items')
        ->assertJsonStructure(['type', 'title', 'status', 'detail', 'instance', 'code', 'errors' => [$field]]);
})->with([
    'unknown filter' => ['filter[colour]=red', 'filter.colour'],
    'filter with a list value' => ['filter[status][]=open', 'filter.status'],
    'empty filter' => ['filter[status]=', 'filter.status'],
    'filter not as filter[...]' => ['filter=open', 'filter'],
    'unknown sort' => ['sort=title', 'sort'],
    'sort by a hidden column' => ['sort=-id', 'sort'],
    'double minus' => ['sort=--rank', 'sort'],
    'limit zero' => ['limit=0', 'limit'],
    'limit not a number' => ['limit=ten', 'limit'],
    'negative limit' => ['limit=-5', 'limit'],
    'cursor garbage' => ['cursor=not-a-cursor', 'cursor'],
]);

it('collects every unknown filter in one answer', function (): void {
    $errors = $this->getJson('/api/v1/_kit/items?filter[colour]=red&filter[size]=xl&filter[status]=open')
        ->assertStatus(422)
        ->json('errors');

    expect(array_keys($errors))->toBe(['filter.colour', 'filter.size']);
});

it('refuses a cursor made for another sort', function (): void {
    $cursor = $this->getJson('/api/v1/_kit/items?limit=3')->json('meta.next_cursor');

    $this->getJson("/api/v1/_kit/items?limit=3&sort=rank&cursor={$cursor}")
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['cursor']]);
});

it('refuses a well-formed cursor whose value or id does not fit the column, and the request after it still works', function (string $sort, array $forged): void {
    // The cursor is unsigned: anyone can keep its shape and change what it carries.
    $real = $this->getJson("/api/v1/_kit/items?limit=3&sort={$sort}")->json('meta.next_cursor');
    $data = json_decode((string) base64_decode(strtr($real, '-_', '+/'), true), true);
    $cursor = rtrim(strtr(base64_encode((string) json_encode([...$data, ...$forged])), '+/', '-_'), '=');

    $this->getJson("/api/v1/_kit/items?limit=3&sort={$sort}&cursor={$cursor}")
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['cursor']]);

    // PostgreSQL ends a transaction on a failed statement: the caller's transaction must not be the one that failed.
    $this->getJson("/api/v1/_kit/items?limit=3&sort={$sort}&cursor={$real}")->assertOk()->assertJsonCount(3, 'data');
})->with([
    'text where a time is stored' => ['created_at', ['v' => 'abc']],
    'a whole number where a time is stored' => ['created_at', ['v' => 7]],
    'a day that does not exist' => ['created_at', ['v' => '2027-02-30 06:00:00+00']],
    'an id that is no uuid' => ['created_at', ['id' => 'x']],
    'text where a whole number is stored' => ['rank', ['v' => 'abc']],
    'a number too large for the column' => ['rank', ['v' => '99999999999999999999']],
]);

it('keeps an orWhere inside a filter from escaping the base query', function (): void {
    DB::table('kit_list_items')->insert([
        'id' => (string) Str::uuid(), 'status' => 'closed', 'rank' => 1, 'title' => 'item 1 copy',
        'created_at' => '2027-01-01 00:00:00+00', 'updated_at' => '2027-01-01 00:00:00+00',
    ]);

    $statuses = array_column($this->getJson('/api/v1/_kit/open-items?filter[title]=item 1')->json('data'), 'status');

    expect($statuses)->toBe(['open']);
});

it('pages admin tables with numbers, a total and stable order', function (): void {
    $first = $this->getJson('/api/v1/_kit/admin-items?limit=25')->assertOk();

    $first->assertJsonPath('meta', ['page' => 1, 'limit' => 25, 'total' => 60, 'last_page' => 3])
        ->assertJsonPath('links.prev', null)
        ->assertJsonCount(25, 'data');
    expect($first->json('links.next'))->toContain('page=2')
        ->and($first->json('links.last'))->toContain('page=3');

    $ids = [];
    foreach ([1, 2, 3] as $page) {
        $ids = [...$ids, ...array_column($this->getJson("/api/v1/_kit/admin-items?limit=25&page={$page}")->json('data'), 'id')];
    }
    expect($ids)->toBe(kitExpectedOrder('created_at desc, id desc'));

    $this->getJson('/api/v1/_kit/admin-items?limit=25&page=3')->assertJsonCount(10, 'data')->assertJsonPath('links.next', null);
    $this->getJson('/api/v1/_kit/admin-items?page=0')->assertStatus(422)->assertJsonStructure(['errors' => ['page']]);
});

it('counts the filtered rows in page mode', function (): void {
    $this->getJson('/api/v1/_kit/admin-items?filter[status]=closed&limit=50')
        ->assertJsonPath('meta.total', 20)
        ->assertJsonPath('meta.last_page', 1);
});

it('lets an endpoint refuse a filter value in the same 422 shape', function (): void {
    Route::get('/api/v1/_kit/strict-items', fn (Request $r) => ListQuery::from($r)
        ->filters(['status' => function (Builder $q, string $v): void {
            in_array($v, ['open', 'closed'], true) || throw InvalidListQuery::filter('status', 'Use open or closed.');
            $q->where('status', $v);
        }])
        ->cursor(KitListItem::query()));

    $errors = $this->getJson('/api/v1/_kit/strict-items?filter[status]=lost')->assertStatus(422)->json('errors');

    expect($errors)->toBe(['filter.status' => ['Use open or closed.']]);
});

// Verifier round 1, LOW 7: every setter returns a copy, so a shared base query is never changed.
it('returns a copy from defaultLimit, like every other setter', function (): void {
    $base = ListQuery::from(Request::create('/x'))->sorts('created_at');
    $small = $base->defaultLimit(5);

    expect($small->pages(KitListItem::query())->toArray()['meta']['limit'])->toBe(5)
        ->and($base->pages(KitListItem::query())->toArray()['meta']['limit'])->toBe(20);
});

// Verifier round 1, LOW 8: a browser that opens a list URL with a bad sort or filter gets the
// page back without the bad part and the list error, never raw problem+json. JSON keeps the 422.
function kitWebList(): void
{
    Route::middleware('web')->get('/_kit/web-items', fn (Request $r) => ListQuery::from($r)
        ->filters(['status' => 'status'])
        ->sorts('created_at', 'rank')
        ->pages(KitListItem::query())
        ->toArray());
    Route::getRoutes()->refreshNameLookups();
}

it('sends a plain browser visit back to the list without the bad sort, keeping the rest', function (): void {
    kitWebList();

    $this->get('/_kit/web-items?sort=foo&filter[status]=open&lang=bn')
        ->assertRedirect('/_kit/web-items?filter[status]=open&lang=bn')
        ->assertSessionHasErrors(['list' => __('common.errors.list_invalid')]);
});

it('drops only the unknown filter of a plain browser visit', function (): void {
    kitWebList();

    $this->get('/_kit/web-items?filter[nope]=x&filter[status]=open&sort=rank')
        ->assertRedirect('/_kit/web-items?filter[status]=open&sort=rank')
        ->assertSessionHasErrors('list');
});

it('keeps the 422 problem for a JSON client of the same list', function (): void {
    kitWebList();

    $this->getJson('/_kit/web-items?sort=foo')
        ->assertStatus(422)
        ->assertJsonPath('errors.sort.0', 'Sort by one of: created_at, rank.');
});

// Verifier round 2, MEDIUM A: a filter name is a key, never a dot path. A dotted name, a nested
// array or an array value is removed like any other bad part, and the redirect never points
// back at the same URL (a browser would loop).
it('drops a dotted filter name of a plain browser visit', function (string $query, string $target): void {
    kitWebList();

    $this->get('/_kit/web-items?'.$query)
        ->assertRedirect($target)
        ->assertSessionHasErrors('list');
})->with([
    'dotted name alone' => ['filter[a.b]=1', '/_kit/web-items'],
    'dotted name beside a good filter' => ['filter[a.b]=1&filter[status]=open', '/_kit/web-items?filter[status]=open'],
    'nested arrays under an unknown name' => ['filter[a][b][c]=1&sort=rank', '/_kit/web-items?sort=rank'],
    'an array as the value of a known filter' => ['filter[status][]=open&filter[status][]=closed', '/_kit/web-items'],
    'a nested array as the value' => ['filter[status][x][y]=1', '/_kit/web-items'],
    'filter sent as a plain string' => ['filter=open&sort=rank', '/_kit/web-items?sort=rank'],
]);

it('never redirects a plain browser visit to the URL it came from, and the redirects end on the list', function (string $query): void {
    kitWebList();
    $url = url('/_kit/web-items?'.$query);

    // Each bad part costs at most one hop (the list reports the first bad part it meets), so a
    // request with n query keys settles within n hops. Every hop must move to a new URL.
    $seen = [urldecode($url)];
    for ($hop = 0; $hop < 5; $hop++) {
        $response = $this->get($url);
        if (! $response->isRedirect()) {
            break;
        }
        $url = (string) $response->headers->get('Location');
        expect(urldecode($url))->not->toBeIn($seen);
        $seen[] = urldecode($url);
    }

    expect($hop)->toBeGreaterThan(0)->toBeLessThan(5);
    $this->get($url)->assertOk();
})->with([
    'filter[a.b]=1',
    'filter[a.b.c]=1&filter[status]=open',
    'filter[.]=1',
    'filter[]=x',
    'filter[status]=',
    'filter[a][b]=1',
    'filter[status][]=open',
    'filter=x',
    'sort=foo',
    'sort[]=rank',
    'limit=0',
    'page=abc',
    'sort=foo&filter[a.b]=1&limit=-1',
]);

function kitInertiaHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];
}

it('never sends an Inertia visit back to the same bad URL it came from', function (): void {
    kitWebList();
    $url = url('/_kit/web-items?filter[a.b]=1&sort=rank');

    $response = $this->withHeaders(kitInertiaHeaders() + ['Referer' => $url])->get($url);

    $response->assertRedirect(url('/_kit/web-items?sort=rank'))
        ->assertSessionHasErrors('list');
});

// An endpoint that names a bad part its URL does not hold (its own code is wrong, not the link):
// no redirect can help, so the page shows the list error (422) instead of looping.
it('renders the list error page when no redirect can drop the bad part', function (array $headers): void {
    $this->withoutVite();
    Route::middleware('web')->get('/_kit/odd-items', fn () => throw InvalidListQuery::filter('elsewhere', 'Not in the link.'));
    Route::getRoutes()->refreshNameLookups();
    $url = url('/_kit/odd-items?sort=rank');

    $response = $this->withHeaders($headers + ['Referer' => $url])->get($url);

    expect($response->isRedirect())->toBeFalse();
    $response->assertStatus(422);

    if ($headers === []) {
        $response->assertInertia(fn (Assert $page) => $page->component('error')->where('status', 422)->has('brand')->etc());
    } else {
        // An Inertia visit gets the page object as JSON.
        $response->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'error')
            ->assertJsonPath('props.status', 422)
            ->assertJsonPath('props.brand.name_en', 'Dorodi');
    }
})->with([
    'plain browser visit' => [[]],
    'Inertia visit' => fn (): array => kitInertiaHeaders(),
]);

// Verifier round 3, LOW 1: the Referer is the client's word. An Inertia visit only goes back to a
// previous URL on this site; any other gives the cleaned current URL.
it('never sends an Inertia visit to a previous URL on another site', function (string $referer): void {
    kitWebList();

    $this->withHeaders(kitInertiaHeaders() + ['Referer' => $referer])
        ->get('/_kit/web-items?sort=foo&lang=bn')
        ->assertRedirect(url('/_kit/web-items?lang=bn'))
        ->assertSessionHasErrors('list');
})->with([
    'another host' => 'http://evil.example/x',
    'same host name, another port' => 'http://localhost:9999/_kit/web-items',
    'protocol-relative' => '//evil.example/x',
    'not a URL' => 'javascript:alert(1)',
    'backslash host trick' => '/\\evil.example/x',
]);

it('reads a bare-path previous URL on this site', function (): void {
    kitWebList();

    $this->withHeaders(kitInertiaHeaders() + ['Referer' => '/_kit/web-items?sort=rank'])
        ->get('/_kit/web-items?sort=foo')
        ->assertRedirect(url('/_kit/web-items?sort=rank'))
        ->assertSessionHasErrors('list');
});

it('still sends an Inertia visit back to a same-site previous URL', function (): void {
    kitWebList();

    $this->withHeaders(kitInertiaHeaders() + ['Referer' => url('/_kit/web-items?sort=rank')])
        ->get('/_kit/web-items?sort=foo')
        ->assertRedirect(url('/_kit/web-items?sort=rank'))
        ->assertSessionHasErrors('list');
});

// Verifier round 3, LOW 2: the parts of the query nobody complained about come back byte for
// byte (PHP turns a dot in a top-level name into "_" when it parses; the redirect must not).
it('keeps every untouched query part exactly as sent', function (string $query, string $kept): void {
    kitWebList();

    $response = $this->get('/_kit/web-items?'.$query);

    expect($response->headers->get('Location'))->toBe(url('/_kit/web-items').($kept === '' ? '' : '?'.$kept));
})->with([
    'dotted top-level name' => ['utm.source=fb&sort=foo', 'utm.source=fb'],
    'encoded space and plus' => ['q=a%20b+c&filter[nope]=1&x=%2F', 'q=a%20b+c&x=%2F'],
    'order and repeats kept' => ['b=2&sort=foo&a=1&a=2', 'b=2&a=1&a=2'],
    'encoded brackets of the bad filter' => ['filter%5Bnope%5D=1&filter[status]=open&utm.id=7', 'filter[status]=open&utm.id=7'],
    'a bad array sort' => ['sort[]=rank&keep=yes', 'keep=yes'],
    'only bad parts' => ['sort=foo', ''],
]);

// Verifier round 4, LOW 3: parse_url reads "http://evil.example\@host/x" as this host, while a
// browser would go to evil.example. A Referer with a backslash, a control character or userinfo
// is refused, and the origin must equal this one exactly.
it('refuses a Referer that only looks like this site', function (string $referer): void {
    kitWebList();

    $this->withHeaders(kitInertiaHeaders() + ['Referer' => $referer])
        ->get('/_kit/web-items?sort=foo&lang=bn')
        ->assertRedirect(url('/_kit/web-items?lang=bn'))
        ->assertSessionHasErrors('list');
})->with([
    'backslash before userinfo' => fn (): string => 'http://evil.example\\@'.parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT).'/_kit/web-items?sort=rank',
    'userinfo' => fn (): string => 'http://someone@'.parse_url(url('/'), PHP_URL_HOST).':'.parse_url(url('/'), PHP_URL_PORT).'/_kit/web-items?sort=rank',
    'this host as userinfo' => fn (): string => url('/').'@evil.example/_kit/web-items',
    'control character' => fn (): string => url('/_kit/web-items')."\x01?sort=rank",
    'backslash in the path' => fn (): string => url('/_kit\\web-items?sort=rank'),
    'other scheme' => fn (): string => str_replace('http://', 'https://', url('/_kit/web-items?sort=rank')),
]);
