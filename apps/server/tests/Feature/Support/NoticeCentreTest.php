<?php

declare(strict_types=1);

use App\Core\Http\ListQuery;
use App\Core\Notify\Models\Notification;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Support\Actions\Notices\ListNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\OpenApiAnswer;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/* The notice centre as a page (plan-WP-15 decision 16): one page for patients, doctors and staff, the same rows in the app. */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
});

it('shows a patient, a doctor and a member of staff their own notices, each on the own website', function (): void {
    $logins = ['patient' => $this->user, 'console' => FlowsFixtures::login(['DOC']), 'admin' => AccessFixtures::staff(['OPS'])];
    foreach ($logins as $name => $login) {
        NoticeFixtures::row($login, 'security.pin_changed', ['title' => "For {$name}", 'body' => "Text for {$name}"]);
    }

    foreach ($logins as $name => $login) {
        $prefix = NoticeFixtures::in($login);
        $page = $this->get("/{$prefix}/notices", SettingsFixtures::inertia())->assertOk()->json();

        expect($page['component'])->toBe("shared/notices/{$name}")
            ->and(array_column($page['props']['list']['data'], 'title'))->toBe(["For {$name}"])
            ->and($page['props']['list']['data'][0])->toMatchArray(['body' => "Text for {$name}", 'href' => null, 'isRead' => false])
            ->and($page['props']['unread'])->toBe(1)
            ->and($page['props']['readUrl'])->toBe("/{$prefix}/notices/read");
    }
});

it('sends exactly these props, and no name of a doctor in an address', function (): void {
    NoticeFixtures::row($this->user);
    $props = NoticeFixtures::page($this->user);

    // Everything else on the page is a shared prop.
    $own = array_intersect_key($props, array_flip(['list', 'unread', 'asOf', 'readUrl']));
    $files = ['types/notices-pages.d.ts', 'kit/data/list-query.ts'];

    expect((new PagesContract($files))->mismatches('NoticesPage', $own))->toBe([])
        ->and((new PagesContract($files, strict: true))->mismatches('NoticeRow', $own['list']['data'][0]))->toBe([]);
    expect(array_keys($props['list']['data'][0]))->toBe(['id', 'at', 'title', 'body', 'href', 'isRead'])
        ->and($props)->toHaveKeys(['list', 'unread', 'asOf', 'readUrl'])
        ->and($props['list']['data'][0]['at'])->toBe('2027-01-15T05:00:00.000000Z')
        ->and($props['asOf'])->toBe('2027-01-15T06:00:00.000000Z')
        // The banner of a sign-in with a recovery code lives under `notices` on every page.
        ->and($props['notices'])->toBe(['recoveryCodeUsed' => null]);
});

it('goes through the notices by cursor, newest first, 20 a page, none twice and none left out', function (): void {
    NoticeFixtures::many($this->user, 45);
    $seen = [];
    $query = '';
    $sizes = [];
    do {
        $list = NoticeFixtures::page($this->user, $query)['list'];
        $sizes[] = count($list['data']);
        $seen = [...$seen, ...$list['data']];
        $query = '?cursor='.urlencode((string) $list['meta']['next_cursor']);
    } while ($list['meta']['has_more']);
    $times = array_column($seen, 'at');
    $sorted = $times;
    rsort($sorted);

    expect($sizes)->toBe([20, 20, 5])->and(array_unique(array_column($seen, 'id')))->toHaveCount(45)->and($times)->toBe($sorted);
});

/** The statements of one page of notices, asked as a request of its own. */
function wp15b_statements(User $reader): int
{
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    DB::flushQueryLog();
    app(ListNotices::class)->handle($reader, ListQuery::from(request()));
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('asks no more statements for 20 notices than for one', function (): void {
    NoticeFixtures::row($this->user);
    wp15b_statements($this->user);
    $one = wp15b_statements($this->user);
    NoticeFixtures::many($this->user, 30);

    expect(wp15b_statements($this->user))->toBe($one);
});

it('asks no more statements for 20 notices about 20 people than for one of each kind', function (): void {
    BookingFixtures::shop();
    $doctor = CalendarFixtures::doctor();
    $group = PeopleFixtures::group($this->person);
    $day = 10;
    $round = function () use ($doctor, $group, &$day): void {
        $child = fn (): Person => PeopleFixtures::dependant($group);
        $cared = function (): Person {
            [$login, $person] = PeopleFixtures::patient('Salma Khatun');
            $link = CaregiverLink::factory()->active()->create(['person_id' => $person->id, 'caregiver_user_id' => $this->user->id, 'invited_by' => $login->id]);
            AccessGrant::factory()->create([
                'person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $this->user->id, 'scope' => 'bookings', 'source' => 'caregiver_link',
                'caregiver_link_id' => $link->id, 'valid_from' => now()->subMinute(), 'granted_by' => $login->id,
            ]);

            return $person;
        };
        foreach ([$child(), $cared()] as $person) {
            $booking = OfficeFixtures::row($person->id, $this->user->id, $doctor, 'confirmed', '2027-02-'.$day++.' 09:00');
            NoticeFixtures::row($this->user, 'booking.confirmed', ['type' => 'booking', 'id' => $booking->id, 'person' => $person->id]);
        }
        NoticeFixtures::row($this->user, 'accounts.export_ready', ['person' => $child()->id]);
        NoticeFixtures::row($this->user, 'accounts.caregiver_link_changed', ['person' => $cared()->id]);
        NoticeFixtures::row($this->user, 'payment.news', ['type' => 'checkout', 'person' => $cared()->id]);
    };
    $round();
    wp15b_statements($this->user);
    $one = wp15b_statements($this->user);
    foreach (range(1, 3) as $_) {
        $round();
    }

    expect(wp15b_statements($this->user))->toBe($one);
    $rows = NoticeFixtures::page($this->user)['list']['data'];
    // Nobody paid here; everything else may be read whole.
    expect($rows)->toHaveCount(20)->and(array_filter(array_column($rows, 'body')))->toHaveCount(16);
});

it('shows the rest of the page when one text cannot be read any more, and reports it without the text', function (): void {
    $broken = NoticeFixtures::row($this->user, 'security.new_sign_in');
    NoticeFixtures::row($this->user, 'security.pin_changed');
    DB::table('notifications')->where('id', $broken->id)->update(['body_enc' => 'not a cipher']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$logged): void {
        $logged[] = $line->message;
    });

    $rows = NoticeFixtures::page($this->user)['list']['data'];

    expect(array_column($rows, 'body'))->toBe(['Text of security.pin_changed', null])
        ->and($logged)->toHaveCount(1)->and($logged[0])->not->toContain('Title of');
});

it('writes no title and no text of a notice into a log or an address', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    NoticeFixtures::row($this->user, 'security.new_sign_in', ['title' => 'Dr Selina Parvin', 'body' => 'Dr Selina Parvin at 9:00']);
    $props = NoticeFixtures::page($this->user);
    $addresses = [$props['readUrl'], $props['list']['data'][0]['href'], $props['list']['meta']['next_cursor'], ...array_values($props['list']['links'])];

    expect(implode(' ', array_filter($addresses)))->not->toContain('Selina')->and(implode(' ', $lines))->not->toContain('Selina');
});

it('never keeps the page in a store of the browser or of a proxy', function (): void {
    $prefix = NoticeFixtures::in($this->user);

    expect((string) $this->get("/{$prefix}/notices", SettingsFixtures::inertia())->headers->get('Cache-Control'))->toContain('no-store');
    expect((string) NoticeFixtures::api($this->user)->headers->get('Cache-Control'))->toContain('no-store');
});

it('refuses a cursor that is not of this list', function (): void {
    NoticeFixtures::api($this->user, path: '?cursor=nonsense')->assertStatus(422);
});

it('gives the app the same rows, with the thing in place of an address, and the number of unread ones', function (): void {
    NoticeFixtures::row($this->user, 'security.pin_changed', ['read' => '2027-01-15 05:30:00+00']);
    NoticeFixtures::row($this->user, 'accounts.invitation_accepted', ['type' => 'family_member', 'id' => '0194d2a0-0000-7000-8000-000000000001', 'person' => $this->person->id]);

    $answer = NoticeFixtures::api($this->user)->assertOk()->assertHeader('X-Unread-Count', '1');

    expect($answer->json('data.0'))->toMatchArray([
        'title' => 'Title of accounts.invitation_accepted', 'body' => 'Text of accounts.invitation_accepted',
        'link' => ['type' => 'family_member', 'id' => '0194d2a0-0000-7000-8000-000000000001'], 'is_read' => false,
    ])->and(array_keys($answer->json('data.0')))->toBe(['id', 'at', 'title', 'body', 'link', 'is_read'])
        ->and($answer->json('data.1'))->toMatchArray(['link' => null, 'is_read' => true])
        ->and($answer->json('meta'))->toHaveKeys(['limit', 'has_more', 'next_cursor']);
});

it('answers the app as openapi.yaml says, the list, the marking and their refusals', function (): void {
    $asked = fn (string $method, string $path) => tap($this->json($method, "/api/v1{$path}"), fn ($answer) => OpenApiAnswer::assertMatches($path, strtolower($method), $answer));
    $asked('GET', '/me/notifications')->assertUnauthorized();
    $asked('POST', '/me/notifications/read')->assertUnauthorized();

    $user = $this->user;
    $row = NoticeFixtures::row($user, 'accounts.invitation_accepted', ['type' => 'family_member', 'id' => '0194d2a0-0000-7000-8000-000000000001', 'person' => $this->person->id]);
    NoticeFixtures::row($user, 'security.pin_changed');
    $list = fn (string $path) => tap(NoticeFixtures::api($user, path: $path), fn ($answer) => OpenApiAnswer::assertMatches('/me/notifications', 'get', $answer));
    $read = fn (array $data) => tap(NoticeFixtures::api($user, 'POST', '/read', $data), fn ($answer) => OpenApiAnswer::assertMatches('/me/notifications/read', 'post', $answer));

    $first = $list('?limit=1')->assertOk();
    $list('?limit=1&cursor='.$first->json('meta.next_cursor'))->assertOk()->assertJsonPath('data.0.link.type', 'family_member');
    $list('?cursor=nonsense')->assertStatus(422);
    $read(['ids' => [$row->id]])->assertNoContent();
    $read(['all' => true, 'up_to' => '2027-01-15T06:00:00.000000Z'])->assertNoContent();
    $read(['all' => true, 'ids' => [$row->id]])->assertStatus(422);
});

it('lets nobody in without a sign-in', function (): void {
    $this->get('/app/notices')->assertRedirect();
    $this->get('/console/notices')->assertRedirect();
    $this->get('/admin/notices')->assertRedirect();
    $this->getJson('/api/v1/me/notifications')->assertUnauthorized();
    $this->postJson('/api/v1/me/notifications/read', ['all' => true])->assertUnauthorized();
    expect(Notification::query()->count())->toBe(0);
});
