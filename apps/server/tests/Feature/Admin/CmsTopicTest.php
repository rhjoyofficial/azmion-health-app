<?php

declare(strict_types=1);

use App\Core\Audit\AuditField;
use App\Core\Http\ETag;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsTopic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/* Blog topics (plan-WP-10 decision 22a). First the plain model: what the audit log keeps of it and who reaches it. */

it('declares every field a topic change is audited with, in clear: a topic is a public word', function (): void {
    expect((new CmsTopic)->auditFields())->toBe([
        'slug' => AuditField::Clear,
        'name_bn' => AuditField::Clear,
        'name_en' => AuditField::Clear,
        'sort' => AuditField::Clear,
        'is_active' => AuditField::Clear,
    ]);
});

it('makes a topic the database accepts, active and first in the order unless a test says otherwise', function (): void {
    $topic = CmsTopic::factory()->create()->refresh();
    $off = CmsTopic::factory()->off()->create(['sort' => 7])->refresh();

    expect($topic->is_active)->toBeTrue()->and($topic->sort)->toBe(0)
        ->and($topic->slug)->toMatch('/\A[a-z0-9]+(-[a-z0-9]+)*\z/')
        ->and($off->is_active)->toBeFalse()->and($off->sort)->toBe(7)
        ->and($off->slug)->not->toBe($topic->slug);
});

it('is reached through a route only by who may edit website content', function (): void {
    SettingsFixtures::bootRoutes();
    CmsTopic::factory()->create();
    $editor = SettingsFixtures::adminLogin(['CE']);
    $other = SettingsFixtures::adminLogin(['OPS']);

    expect(CmsTopic::query()->visibleTo($editor)->count())->toBe(1)
        ->and(CmsTopic::query()->visibleTo($other)->count())->toBe(0)
        ->and(CmsTopic::query()->visibleTo(User::factory()->create())->count())->toBe(0)
        ->and(CmsTopic::query()->visibleTo(null)->count())->toBe(0);
});

/*
 * The five routes (decision 22a): the list, a topic's three writes and the topics of one post. Who may call each is
 * asked of every route; the database rules themselves are Wp10SchemaTest's, two people at once is Wp10RaceTest's.
 */

const CMS_TOPIC_STALE = 'W/"00000000000000000000000000000000"';

/** @param  array<string, mixed>  $over */
function cmsTopicMake(string $slug, array $over = []): CmsTopic
{
    return CmsTopic::factory()->create(['slug' => $slug, 'name_bn' => "বিষয় {$slug}", 'name_en' => "Topic {$slug}", ...$over])->refresh();
}

/** @param  array<string, mixed>  $over */
function cmsTopicBody(array $over = []): array
{
    return ['slug' => 'child-health', 'nameBn' => 'শিশুর স্বাস্থ্য', 'nameEn' => 'Child health', 'sort' => 20, ...$over];
}

/** @param  array<string, mixed>  $over */
function cmsTopicChange(CmsTopic $topic, array $over = []): array
{
    return [
        'nameBn' => 'নতুন নাম', 'nameEn' => 'New name', 'sort' => 5, 'isActive' => true,
        'version' => ETag::of('cms_topics', $topic->id), ...$over,
    ];
}

/** @param  list<string>  $topicIds */
function cmsTopicPut(mixed $test, CmsEntry $entry, array $topicIds, ?string $version = null): TestResponse
{
    return $test->putJson("/admin/cms/entries/{$entry->id}/topics", ['topics' => $topicIds, 'version' => $version ?? ETag::of('cms_entries', $entry->id)]);
}

/** @return list<string> the topic slugs of one entry row, in their order, after checking that the places are 1 to n */
function cmsTopicsOf(CmsEntry $entry): array
{
    $links = DB::table('cms_entry_topics as l')->join('cms_topics as t', 't.id', '=', 'l.topic_id')
        ->where('l.entry_id', $entry->id)->orderBy('l.position')->get(['t.slug', 'l.position']);
    expect($links->pluck('position')->all())->toBe($links->isEmpty() ? [] : range(1, $links->count()));

    return $links->pluck('slug')->all();
}

function cmsTopicAudit(string $action): object
{
    $rows = DB::table('audit_logs')->where('action', $action)->get();
    expect($rows)->toHaveCount(1, "one audit row {$action}");

    return (object) [
        'subject' => $rows[0]->subject_id,
        'before' => json_decode((string) $rows[0]->before, true),
        'after' => json_decode((string) $rows[0]->after, true),
    ];
}

/** @return array<string, mixed> the props of an admin page */
function cmsTopicProps(mixed $test, string $url): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url)->assertOk();
    $test->flushHeaders();

    return $response->json('props');
}

describe('who may call the topic routes', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        $this->topic = cmsTopicMake('heart');
        ['bn' => $this->bn, 'en' => $this->en] = CmsFixtures::pair('post', 'health-tips');
        $this->call = fn (string $route): TestResponse => match ($route) {
            'list' => $this->withHeaders(SettingsFixtures::inertia())->get('/admin/cms/topics'),
            'create' => $this->postJson('/admin/cms/topics', cmsTopicBody()),
            'change' => $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic)),
            'delete' => $this->deleteJson("/admin/cms/topics/{$this->topic->id}", ['version' => ETag::of('cms_topics', $this->topic->id)]),
            'put' => cmsTopicPut($this, $this->en, [$this->topic->id]),
        };
    });

    $routes = ['list' => 200, 'create' => 303, 'change' => 303, 'delete' => 303, 'put' => 303];

    it('lets a content editor and an admin through', function (string $role, string $route) use ($routes): void {
        SettingsFixtures::adminLogin([$role]);

        ($this->call)($route)->assertStatus($routes[$route]);
    })->with(['CE', 'ADM'])->with(array_keys($routes));

    it('refuses a login without the key with 403 before a topic or an entry is read, and a guest', function (string $route): void {
        $this->app->make('auth')->forgetGuards();
        $guest = ($this->call)($route);
        $this->flushHeaders();
        expect($guest->status())->toBeIn([302, 401, 409]);

        foreach (['OPS', 'ML', 'FIN', 'APR'] as $role) {
            SettingsFixtures::adminLogin([$role], stepUp: true);
            $version = ETag::of('cms_topics', $this->topic->id);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $answer = match ($route) {
                'list' => $this->getJson('/admin/cms/topics'),
                'create' => $this->postJson('/admin/cms/topics', cmsTopicBody()),
                'change' => $this->patchJson("/admin/cms/topics/{$this->topic->id}", ['version' => $version]),
                'delete' => $this->deleteJson("/admin/cms/topics/{$this->topic->id}", ['version' => $version]),
                'put' => $this->putJson("/admin/cms/entries/{$this->en->id}/topics", ['topics' => []]),
            };
            $read = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => preg_match('/cms_(topics|entries|entry_topics)/', $sql) === 1);
            DB::disableQueryLog();

            $answer->assertForbidden();
            expect(array_values($read))->toBe([], "{$role} {$route}");
        }
        expect(DB::table('cms_topics')->pluck('slug')->all())->toBe(['heart'])
            ->and(DB::table('cms_entry_topics')->count())->toBe(0);
    })->with(array_keys($routes));
});

describe('the topics page', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        SettingsFixtures::adminLogin(['CE']);
    });

    it('lists every topic by order, then slug, each with its own row version and its number of posts', function (): void {
        $late = cmsTopicMake('a-late', ['sort' => 30]);
        $second = cmsTopicMake('second', ['sort' => 10]);
        $first = cmsTopicMake('first', ['sort' => 10, 'is_active' => false]);
        $one = CmsFixtures::pair('post', 'one');
        $two = CmsFixtures::pair('post', 'two');
        cmsTopicPut($this, $one['en'], [$first->id, $late->id])->assertStatus(303);
        cmsTopicPut($this, $two['bn'], [$first->id])->assertStatus(303);

        $props = cmsTopicProps($this, '/admin/cms/topics');
        $rows = $props['topics']['data'];

        expect(array_column($rows, 'slug'))->toBe(['first', 'second', 'a-late'])
            // One post is a bn and an en row: it counts once.
            ->and(array_column($rows, 'posts'))->toBe([2, 0, 1])
            ->and(array_column($rows, 'isActive'))->toBe([false, true, true])
            ->and(array_column($rows, 'version'))->toBe(array_map(fn (CmsTopic $t): ?string => ETag::of('cms_topics', $t->id), [$first, $second, $late]))
            ->and($rows[0])->toMatchArray(['id' => $first->id, 'nameBn' => 'বিষয় first', 'nameEn' => 'Topic first', 'sort' => 10])
            ->and($rows[0]['updateUrl'])->toEndWith("/admin/cms/topics/{$first->id}")
            ->and($rows[0]['deleteUrl'])->toEndWith("/admin/cms/topics/{$first->id}")
            ->and($props['topics']['meta'])->toBe(['limit' => 100, 'has_more' => false, 'next_cursor' => null])
            ->and($props['actions']['create'])->toEndWith('/admin/cms/topics');
    });

    it('reads them in one query, however many there are', function (): void {
        foreach (range(1, 7) as $n) {
            cmsTopicMake("topic-{$n}");
        }
        DB::enableQueryLog();
        cmsTopicProps($this, '/admin/cms/topics');
        $read = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'cms_'));
        DB::disableQueryLog();

        expect($read)->toHaveCount(1);
    });
});

describe('a new topic', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        SettingsFixtures::adminLogin(['CE']);
    });

    it('is made active, with trimmed names, and audited in readable words', function (): void {
        $this->postJson('/admin/cms/topics', cmsTopicBody(['nameEn' => '  Child health ']))->assertStatus(303);

        $topic = CmsTopic::query()->sole();
        $kept = ['slug' => 'child-health', 'name_bn' => 'শিশুর স্বাস্থ্য', 'name_en' => 'Child health', 'sort' => 20, 'is_active' => true];
        $audit = cmsTopicAudit('cms.topic_created');

        expect($topic->only(array_keys($kept)))->toBe($kept)
            ->and($audit->subject)->toBe($topic->id)
            ->and($audit->after)->toEqualCanonicalizing($kept)
            ->and($audit->after['name_bn'])->toBe('শিশুর স্বাস্থ্য');
    });

    it('refuses a slug outside the pattern', function (mixed $slug): void {
        $this->postJson('/admin/cms/topics', cmsTopicBody(['slug' => $slug]))->assertStatus(422)->assertJsonValidationErrors(['slug']);

        expect(CmsTopic::query()->count())->toBe(0);
    })->with([
        'nothing' => [''], 'upper case' => ['Heart'], 'a space' => ['heart care'], 'two hyphens' => ['heart--care'],
        'a hyphen last' => ['heart-'], 'Bangla' => ['হার্ট'], '81 characters' => [str_repeat('a', 81)], 'a list' => [['heart']],
    ]);

    it('refuses a name nobody can read, in either language', function (string $field, mixed $name): void {
        $this->postJson('/admin/cms/topics', cmsTopicBody([$field => $name]))->assertStatus(422)->assertJsonValidationErrors([$field]);

        expect(CmsTopic::query()->count())->toBe(0);
    })->with(['nameBn', 'nameEn'])->with([
        'nothing' => [''], 'spaces' => ['   '], '61 characters' => [str_repeat('ক', 61)], 'a list' => [['Heart']],
        'a line break' => ["Heart\ncare"], 'a tab' => ["Heart\tcare"], 'a zero width space' => ["Heart\u{200B}care"],
        'a text direction mark' => ["Heart\u{202E}care"], 'a soft hyphen' => ["Heart\u{00AD}care"], 'a line separator' => ["Heart\u{2028}care"],
        'marks alone' => ['...'], 'joiners between marks' => [".\u{200D}\u{200C}."],
    ]);

    it('keeps the two joiners Bangla words need, and takes 60 characters', function (): void {
        $rash = "র\u{200D}্যাশ ও এক\u{200C}জিমা";
        $this->postJson('/admin/cms/topics', cmsTopicBody(['nameBn' => $rash, 'nameEn' => str_repeat('a', 60)]))->assertStatus(303);

        expect(CmsTopic::query()->sole()->name_bn)->toBe($rash);
    });

    it('refuses an order that is no whole number from 0 to 9999', function (mixed $sort): void {
        $this->postJson('/admin/cms/topics', cmsTopicBody(['sort' => $sort]))->assertStatus(422)->assertJsonValidationErrors(['sort']);
    })->with(['a word' => ['ten'], 'a fraction' => [1.5], 'minus one' => [-1], 'ten thousand' => [10000], 'nothing' => ['']]);

    it('refuses a slug that is taken, on its field, also when the other topic is switched off', function (): void {
        cmsTopicMake('child-health', ['is_active' => false]);

        $this->postJson('/admin/cms/topics', cmsTopicBody())->assertStatus(422)
            ->assertJsonPath('errors.slug.0', Words::get('admin_cms.error.slug_taken'));

        expect(CmsTopic::query()->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('action', 'cms.topic_created')->count())->toBe(0);
    });

    it('stops at 100 topics', function (): void {
        DB::insert("INSERT INTO cms_topics (slug, name_bn, name_en) SELECT 'topic-' || n, 'বিষয়', 'Topic' FROM generate_series(1, 99) n");

        $this->postJson('/admin/cms/topics', cmsTopicBody())->assertStatus(303);
        $this->postJson('/admin/cms/topics', cmsTopicBody(['slug' => 'one-more']))->assertStatus(422)->assertJsonValidationErrors(['topic']);

        expect(CmsTopic::query()->count())->toBe(100);
    });
});

describe('a changed topic', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        SettingsFixtures::adminLogin(['CE']);
        $this->topic = cmsTopicMake('heart', ['sort' => 3]);
    });

    it('takes new names, a new order and the switch, with one audit row that shows both sides', function (): void {
        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, ['isActive' => false]))->assertStatus(303);

        $audit = cmsTopicAudit('cms.topic_changed');
        expect($this->topic->refresh()->only(['slug', 'name_bn', 'name_en', 'sort', 'is_active']))
            ->toBe(['slug' => 'heart', 'name_bn' => 'নতুন নাম', 'name_en' => 'New name', 'sort' => 5, 'is_active' => false])
            ->and($audit->subject)->toBe($this->topic->id)
            ->and($audit->before)->toEqualCanonicalizing(['name_bn' => 'বিষয় heart', 'name_en' => 'Topic heart', 'sort' => 3, 'is_active' => true])
            ->and($audit->after)->toEqualCanonicalizing(['name_bn' => 'নতুন নাম', 'name_en' => 'New name', 'sort' => 5, 'is_active' => false]);
    });

    it('refuses a slug in the body, even the one it has', function (mixed $slug): void {
        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, ['slug' => $slug]))
            ->assertStatus(422)->assertJsonValidationErrors(['slug']);

        expect($this->topic->refresh()->name_en)->toBe('Topic heart');
    })->with(['another' => ['lungs'], 'its own' => ['heart'], 'an empty one' => ['']]);

    it('holds the names, the order and the switch to their rules', function (string $field, mixed $value): void {
        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, [$field => $value]))
            ->assertStatus(422)->assertJsonValidationErrors([$field]);

        expect($this->topic->refresh()->name_en)->toBe('Topic heart');
    })->with([
        ['nameBn', "ক\u{202E}খ"], ['nameEn', ''], ['nameEn', str_repeat('a', 61)], ['sort', 10000], ['isActive', 'perhaps'], ['isActive', null],
    ]);

    it('refuses an old, a missing and an empty version as stale_write', function (?string $version): void {
        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, ['version' => $version]))
            ->assertStatus(409)->assertJsonPath('code', 'stale_write');

        expect($this->topic->refresh()->name_en)->toBe('Topic heart')
            ->and(DB::table('audit_logs')->where('action', 'cms.topic_changed')->count())->toBe(0);
    })->with(['old' => [CMS_TOPIC_STALE], 'missing' => [null], 'empty' => ['']]);

    it('refuses the second of two saves from one page', function (): void {
        $page = ETag::of('cms_topics', $this->topic->id);

        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, ['version' => $page]))->assertStatus(303);
        $this->patchJson("/admin/cms/topics/{$this->topic->id}", cmsTopicChange($this->topic, ['nameEn' => 'Second', 'version' => $page]))
            ->assertStatus(409)->assertJsonPath('code', 'stale_write');

        expect($this->topic->refresh()->name_en)->toBe('New name');
    });

    it('answers 404 for a topic that is not there', function (): void {
        $this->patchJson('/admin/cms/topics/0193b6f2-7c1a-7000-8000-000000000001', cmsTopicChange($this->topic))->assertNotFound();
        $this->deleteJson('/admin/cms/topics/0193b6f2-7c1a-7000-8000-000000000001', ['version' => CMS_TOPIC_STALE])->assertNotFound();
    });
});

describe('a deleted topic', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        SettingsFixtures::adminLogin(['CE']);
        $this->topic = cmsTopicMake('heart', ['sort' => 3]);
    });

    it('goes when no post uses it, and the audit row says what it was', function (): void {
        $this->deleteJson("/admin/cms/topics/{$this->topic->id}", ['version' => ETag::of('cms_topics', $this->topic->id)])->assertStatus(303);

        $audit = cmsTopicAudit('cms.topic_deleted');
        expect(CmsTopic::query()->count())->toBe(0)
            ->and($audit->subject)->toBe($this->topic->id)
            ->and($audit->before)->toEqualCanonicalizing(['slug' => 'heart', 'name_bn' => 'বিষয় heart', 'name_en' => 'Topic heart', 'sort' => 3, 'is_active' => true]);
    });

    it('stays while a post uses it, switched off or not: topic_in_use, in words on its field', function (bool $active): void {
        $post = CmsFixtures::pair('post', 'health-tips');
        cmsTopicPut($this, $post['en'], [$this->topic->id])->assertStatus(303);
        DB::table('cms_topics')->where('id', $this->topic->id)->update(['is_active' => $active]);
        $body = ['version' => ETag::of('cms_topics', $this->topic->id)];
        $words = Words::get('admin_cms.error.topic_in_use');

        $this->deleteJson("/admin/cms/topics/{$this->topic->id}", $body)
            ->assertStatus(409)->assertJsonPath('code', 'topic_in_use')->assertJsonPath('errors.topic.0', $words);
        $this->withHeaders(SettingsFixtures::inertia('/admin/cms/topics'))->delete("/admin/cms/topics/{$this->topic->id}", $body)
            ->assertStatus(303)->assertSessionHasErrors(['topic' => $words]);

        expect(CmsTopic::query()->count())->toBe(1)
            ->and(cmsTopicsOf($post['bn']))->toBe(['heart'])
            ->and(DB::table('audit_logs')->where('action', 'cms.topic_deleted')->count())->toBe(0);
    })->with(['on' => [true], 'off' => [false]]);

    it('refuses an old and a missing version as stale_write', function (?string $version): void {
        $this->deleteJson("/admin/cms/topics/{$this->topic->id}", ['version' => $version])->assertStatus(409)->assertJsonPath('code', 'stale_write');

        expect(CmsTopic::query()->count())->toBe(1);
    })->with(['old' => [CMS_TOPIC_STALE], 'missing' => [null]]);
});

describe('the topics of a post', function (): void {
    beforeEach(function (): void {
        SettingsFixtures::bootRoutes();
        SettingsFixtures::adminLogin(['CE']);
        ['bn' => $this->bn, 'en' => $this->en] = CmsFixtures::pair('post', 'health-tips');
        foreach (['heart', 'child', 'diet', 'sleep'] as $slug) {
            $this->{$slug} = cmsTopicMake($slug);
        }
    });

    it('are written in the order sent, on both language rows, with one audit row on the row shown', function (string $from): void {
        $shown = $this->{$from};
        $before = ['bn' => ETag::of('cms_entries', $this->bn->id), 'en' => ETag::of('cms_entries', $this->en->id)];

        cmsTopicPut($this, $shown, [$this->diet->id, $this->heart->id, $this->child->id])->assertStatus(303);

        $audit = cmsTopicAudit('cms.topics_set');
        expect(cmsTopicsOf($this->bn))->toBe(['diet', 'heart', 'child'])
            ->and(cmsTopicsOf($this->en))->toBe(['diet', 'heart', 'child'])
            ->and($audit->subject)->toBe($shown->id)
            ->and($audit->before)->toBe(['topics' => []])
            ->and($audit->after)->toEqualCanonicalizing(['topics' => ['diet', 'heart', 'child'], 'rows' => 2])
            ->and($audit->after['topics'])->toBe(['diet', 'heart', 'child'])
            ->and(ETag::of('cms_entries', $this->bn->id))->not->toBe($before['bn'])
            ->and(ETag::of('cms_entries', $this->en->id))->not->toBe($before['en']);
    })->with(['bn', 'en']);

    it('are replaced as one list: another order, another topic, none', function (): void {
        cmsTopicPut($this, $this->en, [$this->heart->id, $this->child->id])->assertStatus(303);
        cmsTopicPut($this, $this->bn, [$this->child->id, $this->heart->id])->assertStatus(303);
        expect(cmsTopicsOf($this->en))->toBe(['child', 'heart'])->and(cmsTopicsOf($this->bn))->toBe(['child', 'heart']);

        cmsTopicPut($this, $this->en, [$this->sleep->id])->assertStatus(303);
        expect(cmsTopicsOf($this->en))->toBe(['sleep'])->and(cmsTopicsOf($this->bn))->toBe(['sleep']);

        cmsTopicPut($this, $this->en, [])->assertStatus(303);
        expect(DB::table('cms_entry_topics')->count())->toBe(0);

        $last = DB::table('audit_logs')->where('action', 'cms.topics_set')->orderByDesc('id')->get()->map(fn (object $r): array => json_decode((string) $r->before, true)['topics'])->all();
        expect($last)->toContain(['sleep']);
    });

    it('take a switched-off topic: only the public website looks at the switch', function (): void {
        DB::table('cms_topics')->where('id', $this->diet->id)->update(['is_active' => false]);

        cmsTopicPut($this, $this->en, [$this->diet->id])->assertStatus(303);

        expect(cmsTopicsOf($this->bn))->toBe(['diet']);
    });

    it('touch no other post and no other kind of the same slug', function (): void {
        $other = CmsFixtures::pair('post', 'another');
        $page = CmsFixtures::pair('page', 'health-tips');
        cmsTopicPut($this, $other['en'], [$this->child->id])->assertStatus(303);
        $version = ETag::of('cms_entries', $page['en']->id);

        cmsTopicPut($this, $this->en, [$this->heart->id])->assertStatus(303);

        expect(cmsTopicsOf($other['bn']))->toBe(['child'])
            ->and(ETag::of('cms_entries', $page['en']->id))->toBe($version);
    });

    it('answer 404 for an entry that is no post, and for none', function (): void {
        foreach (['page', 'faq', 'legal', 'service'] as $kind) {
            cmsTopicPut($this, CmsFixtures::entry($kind), [$this->heart->id])->assertNotFound();
        }
        $this->putJson('/admin/cms/entries/0193b6f2-7c1a-7000-8000-000000000001/topics', ['topics' => []])->assertNotFound();

        expect(DB::table('cms_entry_topics')->count())->toBe(0);
    });

    it('are refused as topic_gone, in words on their field, when a topic is not there', function (): void {
        cmsTopicPut($this, $this->en, [$this->heart->id])->assertStatus(303);
        $gone = '0193b6f2-7c1a-7000-8000-00000000ffff';
        $words = Words::get('admin_cms.error.topic_gone');

        cmsTopicPut($this, $this->en, [$this->child->id, $gone])
            ->assertStatus(422)->assertJsonPath('code', 'topic_gone')->assertJsonPath('errors.topics.0', $words);
        $this->withHeaders(SettingsFixtures::inertia("/admin/cms/entries/{$this->en->id}"))
            ->put("/admin/cms/entries/{$this->en->id}/topics", ['topics' => [$gone], 'version' => ETag::of('cms_entries', $this->en->id)])
            ->assertStatus(303)->assertSessionHasErrors(['topics' => $words]);

        expect(cmsTopicsOf($this->en))->toBe(['heart'])->and(cmsTopicsOf($this->bn))->toBe(['heart']);
    });

    it('refuse a body that is no list of different ids', function (mixed $topics): void {
        $this->putJson("/admin/cms/entries/{$this->en->id}/topics", ['topics' => $topics, 'version' => ETag::of('cms_entries', $this->en->id)])->assertStatus(422);

        expect(DB::table('cms_entry_topics')->count())->toBe(0);
    })->with([
        'nothing' => [null], 'a word' => ['heart'], 'a slug' => [['heart']], 'a map' => [['first' => '0193b6f2-7c1a-7000-8000-00000000ffff']],
        'a number' => [[7]], 'the same id in two cases' => [['0193b6f2-7c1a-7000-8000-00000000ffff', '0193B6F2-7C1A-7000-8000-00000000FFFF']],
    ]);

    it('need the field topics: a body without it takes nothing off', function (): void {
        cmsTopicPut($this, $this->en, [$this->heart->id])->assertStatus(303);

        $this->putJson("/admin/cms/entries/{$this->en->id}/topics", ['version' => ETag::of('cms_entries', $this->en->id)])
            ->assertStatus(422)->assertJsonValidationErrors(['topics']);

        expect(cmsTopicsOf($this->en))->toBe(['heart']);
    });

    it('are at most what the setting says, read fresh; a post over a lowered number keeps its topics until its next save', function (): void {
        $all = [$this->heart->id, $this->child->id, $this->diet->id, $this->sleep->id];
        cmsTopicPut($this, $this->en, $all)->assertStatus(422)->assertJsonPath('errors.topics.0', Words::get('admin_cms.topics.too_many', ['max' => 3]));
        cmsTopicPut($this, $this->en, array_slice($all, 0, 3))->assertStatus(303);

        // Between two requests: the system actor changes a setting from the console only (MarkHttpRequest).
        $this->app->instance('request', Request::create('/'));
        app(SettingsService::class)->asSystem()->set('site.post_topics_max', 1, SettingScope::global(), 'One topic is enough');

        cmsTopicPut($this, $this->en, array_slice($all, 0, 2))->assertStatus(422)->assertJsonValidationErrors(['topics']);
        expect(cmsTopicsOf($this->en))->toBe(['heart', 'child', 'diet']);
        cmsTopicPut($this, $this->en, [$this->sleep->id])->assertStatus(303);
        expect(cmsTopicsOf($this->bn))->toBe(['sleep']);
    });

    it('are refused from an old page as stale_write, whichever language it showed', function (): void {
        $bn = ETag::of('cms_entries', $this->bn->id);
        cmsTopicPut($this, $this->en, [$this->heart->id])->assertStatus(303);

        cmsTopicPut($this, $this->bn, [$this->child->id], $bn)->assertStatus(409)->assertJsonPath('code', 'stale_write');
        cmsTopicPut($this, $this->bn, [$this->child->id], '')->assertStatus(409)->assertJsonPath('code', 'stale_write');

        expect(cmsTopicsOf($this->bn))->toBe(['heart'])->and(cmsTopicsOf($this->en))->toBe(['heart']);
    });

    it('leave the draft, its versions and its state alone', function (): void {
        $row = CmsFixtures::row($this->en);

        cmsTopicPut($this, $this->en, [$this->heart->id])->assertStatus(303);

        $now = CmsFixtures::row($this->en);
        expect([$now->status, $now->published_version_id, $now->scheduled_version_id, $now->sort])
            ->toBe([$row->status, $row->published_version_id, $row->scheduled_version_id, $row->sort])
            ->and(DB::table('cms_entry_versions')->where('entry_id', $this->en->id)->count())->toBe(1);
    });

    it('stand in the editor of the post in their order, beside every topic there is; other kinds have none', function (): void {
        DB::table('cms_topics')->where('id', $this->diet->id)->update(['is_active' => false]);
        cmsTopicPut($this, $this->bn, [$this->sleep->id, $this->diet->id])->assertStatus(303);

        $props = cmsTopicProps($this, "/admin/cms/entries/{$this->en->id}");
        $topics = $props['topics'];

        expect($topics['chosen'])->toBe([$this->sleep->id, $this->diet->id])
            ->and(array_column($topics['options'], 'nameEn'))->toBe(['Topic child', 'Topic diet', 'Topic heart', 'Topic sleep'])
            ->and(array_column($topics['options'], 'isActive'))->toBe([true, false, true, true])
            ->and($topics['options'][0])->toBe(['id' => $this->child->id, 'nameBn' => 'বিষয় child', 'nameEn' => 'Topic child', 'isActive' => true])
            ->and($topics['max'])->toBe(3)
            ->and($topics['saveUrl'])->toEndWith("/admin/cms/entries/{$this->en->id}/topics")
            ->and($topics['listUrl'])->toEndWith('/admin/cms/topics')
            ->and($props['entry']['version'])->toBe(ETag::of('cms_entries', $this->en->id));

        $page = CmsFixtures::entry('page', 'about-us');
        expect(cmsTopicProps($this, "/admin/cms/entries/{$page->id}")['topics'])->toBeNull();
    });
});
