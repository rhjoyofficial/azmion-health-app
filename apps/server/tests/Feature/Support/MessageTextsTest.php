<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\SmsTexts;
use App\Core\Time\TestClock;
use App\Core\Ui\Words;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Support\Actions\Texts\ListTexts;
use App\Modules\Support\Actions\Texts\PublishText;
use App\Modules\Support\Actions\Texts\RestoreText;
use App\Modules\Support\Support\TextNames;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\TextFixtures;

/*
 * AD-37, the texts of our messages (plan-WP-15 decision 19): a content editor writes, an admin publishes with a fresh step-up, only
 * the words that stood on the page, and there is always exactly one published text.
 */

const TEXT_NEW = '{{brand}}: your consult is booked for {{date}}, {{time}}. See the app.';

beforeEach(function (): void {
    TextFixtures::boot();
});

function textPublished(NotificationTemplate $text): int
{
    return DB::table('notification_templates')->where(['key' => $text->key, 'channel' => $text->channel->value, 'locale' => $text->locale, 'status' => 'published'])->count();
}

/** @return array{key: mixed, channel: mixed, locale: mixed, version: mixed} what the last audit line with this action says */
function textAudit(string $action): array
{
    $rows = AccessFixtures::audits($action);

    return json_decode((string) end($rows)->after, true, flags: JSON_THROW_ON_ERROR);
}

it('lists every key and channel once, 20 a page, with the words of both languages and what waits', function (): void {
    $editor = TextFixtures::editor();
    TextFixtures::save(TextFixtures::live(), TEXT_NEW)->assertSessionHasNoErrors();
    $rows = [];
    $url = '';
    do {
        $page = TextFixtures::index($url);
        expect(count($page['rows']['data']))->toBeLessThanOrEqual(20);
        $rows = [...$rows, ...$page['rows']['data']];
        $next = $page['rows']['meta']['next_cursor'];
        $url = '?cursor='.$next;
    } while ($next !== null);
    $names = array_map(fn (array $row): string => "{$row['key']} {$row['channel']}", $rows);
    $mine = $rows[array_search('booking.confirmed sms', $names, true)];

    expect($names)->toHaveCount(DB::table('notification_templates')->distinct()->count(DB::raw("key || ' ' || channel")))->and(array_unique($names))->toHaveCount(count($names))
        ->and($mine['waiting'])->toBe(['en'])->and($mine['parts'])->toBe(['bn' => 1, 'en' => 1])->and($mine['area'])->toBe('booking')
        ->and($mine['words']['bn'])->toBe(TextFixtures::live(locale: 'bn')->body)
        ->and($editor->id)->toBeString();
});

it('gives every text and every code a name in plain words, and every area too, in both languages', function (string $locale): void {
    app()->setLocale($locale);
    $keys = [...NotificationTemplate::query()->distinct()->pluck('key')->all(), ...array_map(fn (CodePurpose $purpose): string => 'otp.'.$purpose->value, CodePurpose::cases()), 'otp.number_limit'];
    $names = app(TextNames::class)->of($keys);
    $areas = array_map(fn (string $area): string => Words::get("message_texts.area.{$area}"), app(ListTexts::class)->areas());

    expect(array_keys($names))->toEqualCanonicalizing($keys)->and(array_filter($names, fn (string $name, string $key): bool => $name === '' || $name === $key || str_contains($name, '{{'), ARRAY_FILTER_USE_BOTH))->toBe([])
        ->and($names['booking.confirmed'])->toBe(TextFixtures::live('booking.confirmed', 'in_app', $locale)->title)
        ->and($areas)->not->toBeEmpty()->and(implode(' ', $areas))->not->toContain('message_texts.');
})->with(['bn', 'en']);

it('filters by channel, by area and by what waits for an admin, and refuses any other filter', function (): void {
    TextFixtures::editor();
    TextFixtures::save(TextFixtures::live(), TEXT_NEW)->assertSessionHasNoErrors();

    expect(array_unique(array_column(TextFixtures::index('?filter[channel]=email')['rows']['data'], 'channel')))->toBe(['email'])
        ->and(array_unique(array_column(TextFixtures::index('?filter[area]=booking')['rows']['data'], 'area')))->toBe(['booking'])
        ->and(array_column(TextFixtures::index('?filter[waiting]=yes')['rows']['data'], 'key'))->toBe(['booking.confirmed']);
    $this->getJson('/admin/message-texts?filter[channel]=pigeon')->assertStatus(422);
    $this->getJson('/admin/message-texts?filter[body]=x')->assertStatus(422);
});

it('asks no query for a row of the list', function (): void {
    TextFixtures::editor();
    TextFixtures::index();
    DB::enableQueryLog();
    TextFixtures::index('?limit=2');
    $few = count(DB::getQueryLog());
    DB::flushQueryLog();
    TextFixtures::index('?limit=50');

    expect(count(DB::getQueryLog()))->toBe($few);
});

it('reads the list and one text through an index', function (): void {
    $list = "SELECT id, key FROM notification_templates WHERE status = 'published' AND locale = 'bn' ORDER BY key, id LIMIT 21";
    $one = "SELECT * FROM notification_templates WHERE key = ? AND channel = ? AND locale = ? AND status <> 'retired' ORDER BY version DESC";

    expect(IndexPlan::of($list))->toMatch('/notification_templates_(one_published|version_unique)/')
        ->and(IndexPlan::of($one, ['booking.confirmed', 'sms', 'en']))->toMatch('/notification_templates_(one_published|version_unique)/');
});

it('shows both languages with a preview, the parts, the values, and to an editor no way to publish', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertStatus(303)->assertSessionHasNoErrors();
    $page = TextFixtures::show($text);
    $en = $page['texts']['en'];

    expect($page['textKey'])->toBe('booking.confirmed')->and($page['channel'])->toBe('sms')->and($page['pot'])->toBe('normal')->and($page['mayPublish'])->toBeFalse()
        ->and($en['live']['body'])->toBe($text->body)->and($en['draft']['body'])->toBe(TEXT_NEW)->and($en['draft']['by'])->toBe('Rima Writer')->and($en['live']['by'])->toBeNull()
        ->and($en['draft']['preview']['body'])->toBe('Dorodi: your consult is booked for 15/01/2027, 5:30 pm. See the app.')
        ->and($en['draft']['parts'])->toBe(1)->and($en['draft']['costs'])->toBeNull()
        ->and($en['values'])->toEqualCanonicalizing(['brand', 'date', 'time'])->and($en['publishUrl'])->toBeNull()
        ->and($page['texts']['bn']['draft'])->toBeNull();
    // The id of any version leads to the same page.
    $draft = NotificationTemplate::query()->where('status', 'draft')->sole();
    expect(TextFixtures::show($draft)['texts'])->toBe($page['texts']);
});

it('sends the old words until an admin has published the new ones, and then the new ones', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    $said = fn (): string => (string) app(SmsTexts::class)->of('booking.confirmed', 'en', ['date' => '01/02/2027', 'time' => '9:00 am'])?->body;
    expect($said())->not->toContain('See the app.')->and(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);

    TextFixtures::admin();
    TextFixtures::publish($text)->assertStatus(303)->assertSessionHasNoErrors();

    expect($said())->toBe('Dorodi: your consult is booked for 01/02/2027, 9:00 am. See the app.')->and(TextFixtures::versions($text))->toBe(['1 retired', '2 published']);
});

it('writes further on the same draft, and says who wrote it last', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    $admin = TextFixtures::admin();
    TextFixtures::save($text, TEXT_NEW.' Bye.')->assertSessionHasNoErrors();

    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft'])
        ->and(NotificationTemplate::query()->where('status', 'draft')->sole()->edited_by)->toBe($admin->id);
});

it('goes back to an old text as a new version, and leaves a waiting draft alone', function (): void {
    $admin = TextFixtures::admin();
    $first = TextFixtures::live();
    TextFixtures::save($first, TEXT_NEW)->assertSessionHasNoErrors();
    TextFixtures::publish($first)->assertSessionHasNoErrors();
    TextFixtures::save($first, TEXT_NEW.' Bye.')->assertSessionHasNoErrors();
    TextFixtures::post($first, '/restore', ['version' => TextFixtures::shown($first)])->assertStatus(303)->assertSessionHasNoErrors();
    $now = TextFixtures::live();

    expect(TextFixtures::versions($first))->toBe(['1 retired', '2 retired', '3 draft', '4 published'])->and($now->body)->toBe($first->body)->and($now->edited_by)->toBe($admin->id)
        ->and(textAudit('message_text.restored'))->toEqual(['channel' => 'sms', 'key' => 'booking.confirmed', 'locale' => 'en', 'version' => 4]);
});

it('goes back only to a text that has ended, and not to the words that are sent now', function (): void {
    TextFixtures::admin();
    $first = TextFixtures::live();
    TextFixtures::post($first, '/restore', ['version' => TextFixtures::shown($first)])->assertSessionHasErrors('form');
    TextFixtures::save($first, TEXT_NEW)->assertSessionHasNoErrors();
    TextFixtures::publish($first)->assertSessionHasNoErrors();
    TextFixtures::post($first, '/restore', ['version' => TextFixtures::shown($first)])->assertSessionHasNoErrors();
    TextFixtures::post($first, '/restore', ['version' => TextFixtures::shown($first)])->assertSessionHasErrors('form');

    expect(TextFixtures::versions($first))->toBe(['1 retired', '2 retired', '3 published']);
});

it('never lets a content editor publish or go back, by no way', function (): void {
    $editor = TextFixtures::editor();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    // With a fresh step-up too: it is the right that is missing.
    AccessFixtures::signIn($editor, stepUp: true);
    $draft = NotificationTemplate::query()->where('status', 'draft')->sole();
    foreach ([$text, $draft] as $one) {
        TextFixtures::publish($one)->assertForbidden();
        TextFixtures::post($one, '/restore', ['version' => TextFixtures::shown($one)])->assertForbidden();
    }
    // A form cannot smuggle it in with the words.
    TextFixtures::save($text, TEXT_NEW.' Bye.', ['status' => 'published', 'edited_by' => (string) Str::uuid()])->assertSessionHasNoErrors();
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);

    // And the Action asks for itself, whoever calls it later.
    expect(fn () => app(PublishText::class)->handle($editor, $text->id, TextFixtures::shown($text), null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreText::class)->handle($editor, $text->id, TextFixtures::shown($text), null))->toThrow(AuthorizationException::class)
        ->and(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);
});

it('asks an admin for a fresh step-up before publishing and before going back', function (): void {
    $admin = TextFixtures::admin(stepUp: false);
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    foreach (['/publish', '/restore'] as $rest) {
        TextFixtures::post($text, $rest, ['version' => TextFixtures::shown($text)])->assertStatus(303)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    }

    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft'])
        ->and(AccessFixtures::problem(fn () => app(PublishText::class)->handle($admin, $text->id, TextFixtures::shown($text), null)))->toBe('step_up_required');
});

it('lets nobody else in, on any address, and answers 404 for an id that is none', function (string $who): void {
    $text = TextFixtures::live();
    match ($who) {
        'the office' => AccessFixtures::actor(['OPS']),
        'finance' => AccessFixtures::actor(['FIN']),
        'a patient' => PeopleFixtures::web(PeopleFixtures::patient()[0]),
        'an editor', 'an admin' => null,
        default => null,
    };
    if (in_array($who, ['an editor', 'an admin'], true)) {
        $who === 'an editor' ? TextFixtures::editor() : TextFixtures::admin();
        $none = (new NotificationTemplate)->forceFill([...$text->getAttributes(), 'id' => (string) Str::uuid7()]);
        $this->get("/admin/message-texts/{$none->id}")->assertNotFound();
        TextFixtures::post($none, '', ['body' => TEXT_NEW, 'version' => TextFixtures::shown($text)])->assertNotFound();
        TextFixtures::post($none, '/publish', ['version' => TextFixtures::shown($text)])->assertStatus($who === 'an admin' ? 404 : 403);
        TextFixtures::post($none, '/restore', ['version' => TextFixtures::shown($text)])->assertStatus($who === 'an admin' ? 404 : 403);
        $this->get('/admin/message-texts/not-an-id')->assertNotFound();

        return;
    }
    $answers = [$this->get('/admin/message-texts'), $this->get("/admin/message-texts/{$text->id}"), TextFixtures::save($text, TEXT_NEW), TextFixtures::publish($text), TextFixtures::post($text, '/restore', [])];
    foreach ($answers as $answer) {
        expect($answer->status())->toBeIn(in_array($who, ['a patient', 'a guest'], true) ? [302, 303, 401, 403] : [403])->and((string) $answer->getContent())->not->toContain($text->body);
    }
    expect(TextFixtures::versions($text))->toBe(['1 published']);
})->with(['the office', 'finance', 'a patient', 'a guest', 'an editor', 'an admin']);

it('refuses the save of a page that is no longer the latest with 409, and changes nothing', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live();
    $page = TextFixtures::shown($text);
    TextFixtures::save($text, TEXT_NEW, ['version' => $page])->assertSessionHasNoErrors();
    $answer = TextFixtures::save($text, TEXT_NEW.' Mine.', ['version' => $page])->assertStatus(409)->assertJsonPath('code', StaleWrite::CODE);

    // The page is opened again where the words were typed; the form keeps them (show.test.tsx).
    expect($answer->headers->get('X-Inertia-Redirect'))->toEndWith("/admin/message-texts/{$text->id}")
        ->and(NotificationTemplate::query()->where('status', 'draft')->sole()->body)->toBe(TEXT_NEW)->and(AccessFixtures::audits('message_text.saved'))->toHaveCount(1);
    foreach ([null, '*', 'W/"'.str_repeat('0', 32).'"'] as $bad) {
        TextFixtures::save($text, TEXT_NEW.' Mine.', ['version' => $bad])->assertStatus(409);
    }
});

it('gives every write another number, also when the clock stands or goes back', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    $numbers = [TextFixtures::shown($text)];
    // The clock of the tests stands. Three saves, a publish, a save, a way back; then the clock goes back an hour.
    foreach (['', ' One.', ' Two.'] as $more) {
        TextFixtures::save($text, TEXT_NEW.$more)->assertStatus(303)->assertSessionHasNoErrors();
        $numbers[] = TextFixtures::shown($text);
    }
    TextFixtures::publish($text)->assertStatus(303)->assertSessionHasNoErrors();
    $numbers[] = TextFixtures::shown($text);
    TextFixtures::save($text, TEXT_NEW.' Three.')->assertStatus(303)->assertSessionHasNoErrors();
    $numbers[] = TextFixtures::shown($text);
    TextFixtures::post($text, '/restore', ['version' => TextFixtures::shown($text)])->assertStatus(303)->assertSessionHasNoErrors();
    $numbers[] = TextFixtures::shown($text);
    $before = DB::table('notification_templates')->where('status', 'draft')->value('updated_at');
    // The step-up stays fresh for the hour before it.
    TestClock::install('2027-01-15 05:00:00');
    TextFixtures::save($text, TEXT_NEW.' Four.')->assertStatus(303)->assertSessionHasNoErrors();
    $numbers[] = TextFixtures::shown($text);

    expect(array_unique($numbers))->toHaveCount(count($numbers))
        ->and(DB::table('notification_templates')->where('status', 'draft')->value('updated_at'))->toBeGreaterThan($before);
});

it('publishes only the words that stood on the page of the admin', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    $read = TextFixtures::shown($text);
    TextFixtures::save($text, TEXT_NEW.' Changed after the admin has read it.')->assertSessionHasNoErrors();
    TextFixtures::admin();
    TextFixtures::publish($text, ['version' => $read])->assertStatus(409);
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);

    // Somebody has published something else meanwhile: a second publish and a way back from the old page are refused as well.
    $now = TextFixtures::shown($text);
    TextFixtures::publish($text, ['version' => $now])->assertSessionHasNoErrors();
    TextFixtures::publish($text, ['version' => $now])->assertStatus(409);
    TextFixtures::post($text, '/restore', ['version' => $now])->assertStatus(409);
    TextFixtures::save($text, 'x', ['version' => $now])->assertStatus(409);
    expect(TextFixtures::versions($text))->toBe(['1 retired', '2 published']);
});

it('does a press once, also when its answer was lost and it is sent again', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    $page = TextFixtures::shown($text);
    $save = (string) Str::uuid();
    TextFixtures::post($text, '', ['body' => TEXT_NEW, 'version' => $page], $save)->assertStatus(303);
    TextFixtures::post($text, '', ['body' => TEXT_NEW, 'version' => $page], $save)->assertStatus(303)->assertHeader('Idempotent-Replayed', 'true');
    $drafted = TextFixtures::shown($text);
    $publish = (string) Str::uuid();
    TextFixtures::post($text, '/publish', ['version' => $drafted], $publish)->assertStatus(303);
    TextFixtures::post($text, '/publish', ['version' => $drafted], $publish)->assertStatus(303)->assertHeader('Idempotent-Replayed', 'true');

    expect(TextFixtures::versions($text))->toBe(['1 retired', '2 published'])
        ->and(AccessFixtures::audits('message_text.saved'))->toHaveCount(1)->and(AccessFixtures::audits('message_text.published'))->toHaveCount(1);
});

it('keeps the old text when the work dies between ending it and publishing the new one', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    $dies = true;
    NotificationTemplate::updating(function (NotificationTemplate $row) use (&$dies): void {
        if ($dies && $row->status->value === 'published' && $row->isDirty('status')) {
            throw new RuntimeException('the worker is gone');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => TextFixtures::publish($text))->toThrow(RuntimeException::class, 'the worker is gone');
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);

    $dies = false;
    TextFixtures::publish($text)->assertSessionHasNoErrors();
    expect(TextFixtures::versions($text))->toBe(['1 retired', '2 published']);
});

it('has exactly one published text after every step, also after the seeder ran again', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    $steps = [
        fn () => TextFixtures::save($text, TEXT_NEW),
        fn () => TextFixtures::publish($text),
        fn () => TextFixtures::publish($text),
        fn () => TextFixtures::save($text, 'Go to http://bad.example now.'),
        fn () => TextFixtures::save($text, TEXT_NEW.' Two.'),
        fn () => TextFixtures::post($text, '/restore', ['version' => TextFixtures::shown($text)]),
        fn () => MessageFixtures::boot(),
        fn () => TextFixtures::publish($text),
        fn () => TextFixtures::post($text, '/restore', ['version' => 'old']),
    ];
    foreach ($steps as $number => $step) {
        $step();
        expect(textPublished($text))->toBe(1, "after step {$number}");
    }
    expect(TextFixtures::live()->body)->toBe(TEXT_NEW.' Two.');
});

/** @return list<string> every key, channel and language that has not exactly one published text */
function textsWithoutOne(): array
{
    return DB::table('notification_templates')->groupBy('key', 'channel', 'locale')->havingRaw("count(*) FILTER (WHERE status = 'published') <> 1")
        ->selectRaw("key || ' ' || channel || ' ' || locale AS text")->pluck('text')->all();
}

// TextVersions::lock() hangs on this: the published row is what the second one waits for.
it('leaves no text without its published one, by no way and at no fault', function (string $channel, string $locale): void {
    TextFixtures::admin();
    $text = TextFixtures::live($channel === 'email' ? 'booking.doctor_new' : 'booking.confirmed', $channel, $locale);
    $words = ['title' => $channel === 'sms' ? null : 'News', 'accept_parts' => null];
    $slots = DB::table('notification_templates')->distinct()->count(DB::raw("key || ' ' || channel || ' ' || locale"));
    $new = fn (string $body): bool => TextFixtures::save($text, $body, $words)->isRedirect();
    $back = fn () => TextFixtures::post($text, '/restore', ['version' => TextFixtures::shown($text)]);
    $new('First new words, {{date}}.');
    TextFixtures::publish($text)->assertSessionHasNoErrors();
    $new('Second new words, {{date}}.');
    $before = TextFixtures::versions($text);
    expect($before)->toBe(['1 retired', '2 published', '3 draft'])->and(textsWithoutOne())->toBe([]);

    // The work dies before the old one ends, between the two, and when the new one stands already.
    $dies = null;
    $die = function (string $where) use (&$dies): Closure {
        return function (NotificationTemplate $row) use (&$dies, $where): void {
            if ($dies === $where && $row->status->value === ($where === 'before' ? 'retired' : 'published')) {
                throw new RuntimeException("dead {$where}");
            }
        };
    };
    NotificationTemplate::updating($die('before'));
    NotificationTemplate::saving($die('between'));
    NotificationTemplate::saved($die('after'));
    $this->withoutExceptionHandling();
    foreach (['before', 'between', 'after'] as $dies) {
        foreach ([fn () => TextFixtures::publish($text), $back] as $way) {
            expect($way)->toThrow(RuntimeException::class, "dead {$dies}")
                ->and(TextFixtures::versions($text))->toBe($before)->and(textsWithoutOne())->toBe([]);
        }
    }
    $dies = null;
    $this->withExceptionHandling();

    // Wrong words, an old page, nothing to publish, a way back, and the seeder once more.
    foreach ([fn () => $new('{{nobody}}'), fn () => $new(''), fn () => $new('See bad.example'), fn () => TextFixtures::publish($text, ['version' => 'old']), $back, $back, fn () => TextFixtures::publish($text),
        fn () => TextFixtures::publish($text), $back, fn () => MessageFixtures::boot()] as $number => $step) {
        $step();
        expect(textsWithoutOne())->toBe([], "after step {$number}");
    }
    expect(DB::table('notification_templates')->distinct()->count(DB::raw("key || ' ' || channel || ' ' || locale")))->toBe($slots);
})->with(['sms', 'in_app', 'email'])->with(['bn', 'en']);

it('refuses to publish nothing, or the words that are sent already, and to save what is unchanged', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    TextFixtures::publish($text)->assertSessionHasErrors('form');
    TextFixtures::save($text, $text->body)->assertSessionHasErrors('body');
    TextFixtures::save($text, TEXT_NEW)->assertSessionHasNoErrors();
    // Back to the published words: the draft is there, but it is nothing to publish.
    TextFixtures::save($text, $text->body)->assertSessionHasNoErrors();
    TextFixtures::publish($text)->assertSessionHasErrors('form');

    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft'])->and(TextFixtures::index('?filter[waiting]=yes')['rows']['data'])->toBe([]);
});

it('writes who did what to which text into the audit log, and never the words, not in part and not as a hash', function (): void {
    $editor = TextFixtures::editor();
    $text = TextFixtures::live('booking.doctor_new', 'email');
    $words = ['title' => 'Xylophone quartz', 'body' => 'Marmalade on {{date}} at {{time}}.'];
    TextFixtures::post($text, '', [...$words, 'version' => TextFixtures::shown($text)])->assertSessionHasNoErrors();
    TextFixtures::save($text, 'Marmalade twice on {{date}} at {{time}}.', ['title' => 'Xylophone again'])->assertSessionHasNoErrors();
    $admin = TextFixtures::admin();
    TextFixtures::publish($text)->assertSessionHasNoErrors();
    TextFixtures::post($text, '/restore', ['version' => TextFixtures::shown($text)])->assertSessionHasNoErrors();

    $lines = DB::table('audit_logs')->where('action', 'like', 'message_text.%')->orderBy('occurred_at')->orderBy('id')->get();
    expect($lines->pluck('action')->all())->toBe(['message_text.saved', 'message_text.saved', 'message_text.published', 'message_text.restored'])
        ->and($lines->pluck('actor_user_id')->all())->toBe([$editor->id, $editor->id, $admin->id, $admin->id]);
    foreach ($lines as $number => $line) {
        expect(json_decode((string) $line->after, true))->toEqual(['channel' => 'email', 'key' => 'booking.doctor_new', 'locale' => 'en', 'version' => [2, 2, 2, 3][$number]]);
        $all = TextFixtures::line($line);
        foreach (['Xylophone', 'xylophone', 'Marmalade', 'quartz', 'again', 'twice', (string) $text->title, 'hmac-sha256'] as $word) {
            expect($all)->not->toContain($word);
        }
    }
    // Whoever hands the words to the audit log one day finds them hashed.
    $row = TextFixtures::live('booking.doctor_new', 'email');
    app(AuditLogger::class)->audit('message_text.saved', $row, before: ['title' => 'Xylophone', 'body' => 'Marmalade'], after: ['title' => 'Xylophone', 'body' => 'Marmalade']);
    $last = TextFixtures::line(AccessFixtures::audits('message_text.saved')[2]);
    expect($last)->not->toContain('Xylophone')->not->toContain('Marmalade');
});
