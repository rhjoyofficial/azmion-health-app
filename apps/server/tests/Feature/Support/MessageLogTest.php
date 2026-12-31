<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\MessageState;
use App\Core\Notify\Models\MessageLog;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Support\Actions\Log\ListMessages;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\TextFixtures;

/*
 * The message log of the office (plan-WP-15 decision 18): what went when to which masked number and what became of it. Never the words
 * of a message, never a full number, and a searched number in no address, no log and no audit line.
 */

const LOG_PHONE = '+8801711000123';

beforeEach(function (): void {
    TextFixtures::boot();
});

function logStaff(string $role = 'OPS'): User
{
    $staff = AccessFixtures::staff([$role], 'Sadia Support');
    AccessFixtures::signIn($staff, stepUp: false);

    return $staff;
}

/**
 * A row in any state. In life it gets there step by step, and the database watches each step; here only its look matters.
 *
 * @param  array<string, mixed>  $columns
 */
function logRow(array $columns = [], string $phone = LOG_PHONE): MessageLog
{
    $state = $columns['status'] ?? 'logged';
    DB::statement('SET LOCAL session_replication_role = replica');
    $row = MessageLog::factory()->to($phone)->create([
        'provider' => ($columns['channel'] ?? 'sms') === 'email' ? 'smtp' : 'log_only',
        'sent_at' => $state === 'sent' ? now() : null,
        'claimed_at' => $state === 'unknown' ? now() : null,
        ...$columns,
    ]);
    DB::statement('SET LOCAL session_replication_role = origin');

    return $row;
}

/** @return array<string, mixed> */
function logPage(string $query = ''): array
{
    return TextFixtures::page('/admin/message-log'.$query, 'admin/message-log/index', 'MessageLogPage', 'pages/admin/message-log/types.ts');
}

/** @return list<string> */
function logIds(string $query = ''): array
{
    return array_column(logPage($query)['rows']['data'], 'id');
}

/** @return TestResponse<Response> */
function logSearch(string $phone = LOG_PHONE): TestResponse
{
    $response = test()->withHeaders(SettingsFixtures::inertia('http://localhost/admin/message-log'))->post('/admin/message-log/search', ['phone' => $phone]);
    test()->flushHeaders();

    return $response;
}

function logQuery(TestResponse $search): string
{
    return '?'.parse_url((string) $search->assertStatus(303)->headers->get('Location'), PHP_URL_QUERY);
}

it('shows the newest first with time, channel, masked number, state, reason and parts, and never the words or a whole number', function (): void {
    logStaff();
    $first = logRow(['template_key' => 'booking.confirmed', 'status' => 'sent', 'parts' => 1, 'body_enc' => 'Marmalade code 445566']);
    $second = logRow(['template_key' => 'otp.number_limit', 'status' => 'skipped', 'reason' => 'number_limit', 'body_enc' => 'Marmalade code 778899']);
    $page = logPage();
    [$a, $b] = $page['rows']['data'];

    expect([$a['id'], $b['id']])->toBe([$second->id, $first->id])
        ->and(array_diff_key($b, ['id' => 1, 'at' => 1]))->toBe(['channel' => 'sms', 'template' => 'booking.confirmed', 'name' => TextFixtures::live('booking.confirmed', 'in_app', app()->getLocale())->title, 'to' => '01XXXXXX123', 'is_receiver_erased' => false, 'status' => 'sent', 'reason' => null, 'parts' => 1])
        ->and($b['at'])->toEndWith('+06:00')->and($a['reason'])->toBe('number_limit');
    $all = json_encode($page, JSON_THROW_ON_ERROR);
    foreach (['Marmalade', '445566', '778899', '1711000123', bin2hex(BlindIndex::of(BlindIndex::PHONE, LOG_PHONE))] as $hidden) {
        expect($all)->not->toContain($hidden);
    }
});

it('does not even read the column with the words', function (): void {
    logStaff();
    logRow();
    $asked = [];
    DB::listen(function ($query) use (&$asked): void {
        if (str_contains($query->sql, 'message_logs')) {
            $asked[] = $query->sql;
        }
    });
    logPage();
    logPage(logQuery(logSearch()));

    expect($asked)->not->toBeEmpty()->and(implode(' ', $asked))->not->toContain('body_enc')->not->toMatch('/select \*/i');
});

it('filters by state, channel, text and reason, also after an answer that never came, and refuses any other filter', function (): void {
    logStaff();
    $sent = logRow(['template_key' => 'booking.confirmed', 'status' => 'sent']);
    $mail = logRow(['template_key' => 'staff.invite', 'status' => 'failed', 'channel' => 'email', 'reason' => 'no_address']);
    $late = logRow(['template_key' => 'booking.moved', 'status' => 'skipped', 'reason' => 'too_late']);
    $unknown = logRow(['template_key' => 'booking.moved', 'status' => 'unknown', 'reason' => 'after_unknown_too_late']);
    $limit = logRow(['template_key' => 'otp.number_limit', 'status' => 'skipped', 'reason' => 'number_limit']);

    expect(logIds('?filter[status]=sent'))->toBe([$sent->id])->and(logIds('?filter[channel]=email'))->toBe([$mail->id])
        ->and(logIds('?filter[template]=booking.moved'))->toBe([$unknown->id, $late->id])
        ->and(logIds('?filter[reason]=too_late'))->toBe([$unknown->id, $late->id])->and(logIds('?filter[reason]=number_limit'))->toBe([$limit->id])
        ->and(logIds('?filter[status]=skipped&filter[template]=booking.moved'))->toBe([$late->id]);
    foreach (['status' => 'gone', 'channel' => 'pigeon', 'reason' => 'whatever', 'phone' => '01711000123', 'to' => '01XXXXXX123'] as $filter => $value) {
        $this->getJson("/admin/message-log?filter[{$filter}]={$value}")->assertStatus(422);
    }
    $page = logPage();
    expect($page['statuses'])->toBe(array_column(MessageState::cases(), 'value'))->and($page['reasons'])->toContain('number_limit')
        ->and(array_column($page['templates'], 'key'))->toContain('otp.number_limit', 'otp.sign_in', 'booking.confirmed')->not->toContain('security.pin_changed');
});

it('offers every reason that our code writes', function (): void {
    $written = [];
    foreach (glob(app_path('Core/Notify/*.php')) ?: [] as $file) {
        preg_match_all("/(?:reason(?:'\s*=>|:)|MessageState::(?:Skipped|Failed), )\s*'([a-z][a-z_]{2,39})'/", (string) file_get_contents($file), $found);
        $written = [...$written, ...$found[1]];
    }

    expect($written)->not->toBeEmpty()->and(array_values(array_diff(array_unique($written), ListMessages::REASONS)))->toBe([]);
});

it('gives 20 a page and the next ones, without a query for a row', function (): void {
    logStaff();
    $ids = array_map(fn (int $n): string => logRow()->id, range(1, 23));
    $first = logPage();
    $next = '?cursor='.$first['rows']['meta']['next_cursor'];
    expect([...array_column($first['rows']['data'], 'id'), ...logIds($next)])->toBe(array_reverse($ids))->and($first['rows']['data'])->toHaveCount(20);

    $count = function (string $query): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        logPage($query);

        return count(DB::getQueryLog());
    };
    expect($count('?limit=20'))->toBe($count('?limit=1'));
});

it('finds what went to one number, and what is written for its login but has not left', function (): void {
    logStaff();
    $login = MessageFixtures::login(LOG_PHONE);
    $sent = logRow(['status' => 'sent']);
    $waiting = logRow(['to_hash' => null, 'to_masked' => null, 'user_id' => $login->id, 'status' => 'waiting', 'due_at' => now()->addHour()]);
    // What went to the earlier number of this login is another number's, and somebody else's is nobody's business.
    logRow(['user_id' => $login->id], '+8801711000777');
    logRow([], '+8801711000888');
    $page = logPage(logQuery(logSearch('01711-000123')));

    expect(array_column($page['rows']['data'], 'id'))->toBe([$waiting->id, $sent->id])->and($page['searchedFor'])->toBe('*******123')->and($page['isSearchOver'])->toBeFalse()
        ->and($page['rows']['data'][0]['to'])->toBeNull();
});

it('says that the account is gone when a message about a held patient has no receiver any more, and no search finds it', function (): void {
    logStaff();
    $login = MessageFixtures::login(LOG_PHONE);
    $gone = ['to_enc' => null, 'to_hash' => null, 'to_masked' => null, 'status' => 'skipped'];
    $erased = logRow([...$gone, 'user_id' => null, 'person_id' => PeopleFixtures::patient()[1]->id, 'reason' => 'too_late']);
    $ended = logRow([...$gone, 'user_id' => $login->id, 'reason' => 'too_late']);
    $rows = array_column(logPage()['rows']['data'], null, 'id');

    expect([$rows[$erased->id]['to'], $rows[$erased->id]['is_receiver_erased']])->toBe([null, true])
        // This one has a login, whose number was never read.
        ->and([$rows[$ended->id]['to'], $rows[$ended->id]['is_receiver_erased']])->toBe([null, false])
        ->and(logIds(logQuery(logSearch())))->toBe([$ended->id]);
});

it('gives the filters and the next page of a search only rows of that number', function (): void {
    logStaff();
    foreach (range(1, 22) as $n) {
        logRow(['status' => 'sent']);
        logRow(['status' => 'sent'], '+8801711000888');
    }
    $search = logQuery(logSearch());
    $first = logPage($search.'&filter[status]=sent');
    $second = logPage($search.'&filter[status]=sent&cursor='.$first['rows']['meta']['next_cursor']);

    expect(array_unique(array_column([...$first['rows']['data'], ...$second['rows']['data']], 'to')))->toBe(['01XXXXXX123'])
        ->and($second['rows']['data'])->toHaveCount(2);
});

it('writes the searched number into no address, no log, no audit line and no session, also when it is wrong', function (): void {
    $staff = logStaff();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message.json_encode($line->context);
    });
    $search = logSearch();
    $wrong = logSearch('017110001239999')->assertSessionHasErrors('phone');
    $audit = AccessFixtures::audits('message_log.searched');
    $places = [(string) $search->headers->get('Location'), (string) $wrong->headers->get('Location'), implode(' ', $logged), TextFixtures::line($audit[0]), serialize(session()->all())];

    expect((string) $search->headers->get('Location'))->toMatch('#/admin/message-log\?search=[0-9a-f-]{36}\z#')
        ->and($audit)->toHaveCount(1)->and($audit[0]->actor_user_id)->toBe($staff->id)->and($audit[0]->subject_id)->toBe($staff->id)->and([$audit[0]->before, $audit[0]->after])->toBe([null, null]);
    foreach ($places as $place) {
        expect($place)->not->toContain('1711000123')->not->toContain('017110001239999');
    }
    expect(TextFixtures::withoutIds(TextFixtures::line($audit[0]).implode(' ', $logged)))->not->toContain('0123')->not->toContain(bin2hex(BlindIndex::of(BlindIndex::PHONE, LOG_PHONE)));
});

it('says that a search is over, and never shows the whole list in its place', function (string $how): void {
    $clock = TestClock::install('2027-01-15 06:00:00');
    logStaff();
    logRow();
    $query = logQuery(logSearch());
    match ($how) {
        'too old' => $clock->advance('11 minutes'),
        'somebody else' => logStaff('ADM'),
        'unknown' => $query = '?search='.Str::uuid(),
        'no id' => $query = '?search=01711000123',
        'a list' => $query = '?search[]=1',
        default => null,
    };
    $page = logPage($query);

    expect($page['rows'])->toBeNull()->and($page['isSearchOver'])->toBeTrue()->and($page['searchedFor'])->toBeNull();
})->with(['too old', 'somebody else', 'unknown', 'no id', 'a list']);

it('keeps two searches of two tabs apart', function (): void {
    logStaff();
    $one = logRow();
    $two = logRow([], '+8801711000888');
    $first = logQuery(logSearch());
    $second = logQuery(logSearch('01711000888'));

    expect(logIds($first))->toBe([$one->id])->and(logIds($second))->toBe([$two->id])->and(logIds($first))->toBe([$one->id]);
});

it('lets only the office and an admin in', function (string $who): void {
    match ($who) {
        'a patient' => PeopleFixtures::web(PeopleFixtures::patient()[0]),
        'a guest' => null,
        default => logStaff($who),
    };
    logRow();
    $may = in_array($who, ['OPS', 'ADM'], true);
    $answers = [$this->get('/admin/message-log'), logSearch()];

    foreach ($answers as $number => $answer) {
        expect($answer->status())->toBeIn($may ? [[200], [303]][$number] : (in_array($who, ['a patient', 'a guest'], true) ? [302, 303, 401, 403] : [403]))
            ->and((string) $answer->getContent())->not->toContain($may ? 'Marmalade' : '01XXXXXX123');
    }
    expect(AccessFixtures::audits('message_log.searched'))->toHaveCount($may ? 1 : 0);
})->with(['OPS', 'ADM', 'CE', 'FIN', 'HW', 'ML', 'a patient', 'a guest']);

it('reads the list and a search through an index', function (): void {
    $columns = 'SELECT id, created_at FROM message_logs';
    $hash = Bytea::literal(BlindIndex::of(BlindIndex::PHONE, LOG_PHONE));

    expect(IndexPlan::of("{$columns} ORDER BY id DESC LIMIT 21"))->toContain('_pkey')->not->toContain('Seq Scan')
        ->and(IndexPlan::of("{$columns} WHERE (to_hash = ? OR (to_hash IS NULL AND user_id IN (?))) ORDER BY id DESC LIMIT 21", [$hash, (string) Str::uuid7()]))
        ->toContain('to_hash')->toContain('user_id')->not->toContain('Seq Scan');
});
