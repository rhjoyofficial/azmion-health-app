<?php

declare(strict_types=1);

use App\Modules\Support\Actions\Notices\BellCount;
use App\Modules\Support\Actions\Notices\UnreadNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\IndexPlan;
use Tests\Support\NoticeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

uses(RefreshDatabase::class);

/*
 * The number on the bell stands on every signed-in page (plan-WP-15 decision 16), so it may cost one statement by an index and
 * nothing else, also for a login with thousands of unread notices, and no page may fall over it.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
});

/** @return array{0: array<string, mixed>, 1: list<string>} the props of a page, and the statements about notices it made */
function wp15b_page(string $url, array $headers = []): array
{
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $answer = test()->flushHeaders()->get($url, $headers === [] ? SettingsFixtures::inertia() : $headers)->assertOk();
    $asked = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'notifications')));
    DB::disableQueryLog();

    return [$answer->json('props'), $asked];
}

it('puts the number on the pages of all three websites, with one statement', function (Closure $login, string $home): void {
    $reader = $login();
    NoticeFixtures::row($reader);
    NoticeFixtures::row($reader);
    NoticeFixtures::row($reader, over: ['read' => '2027-01-15 05:00:00+00']);
    NoticeFixtures::in($reader);

    [$props, $asked] = wp15b_page($home);

    expect($props['unreadNotices'])->toBe(2)->and($asked)->toHaveCount(1);
})->with([
    // Not the home page: that one also shows the newest notices themselves (PatientHomeTest counts what it asks).
    'patient' => [fn () => test()->user, '/app/account'],
    'doctor' => [fn () => FlowsFixtures::login(['DOC']), '/console'],
    'staff' => [fn () => AccessFixtures::staff(['OPS']), '/admin'],
]);

it('leaves the number out when nothing is unread', function (): void {
    NoticeFixtures::row($this->user, over: ['read' => '2027-01-15 05:00:00+00']);
    NoticeFixtures::in($this->user);

    expect(wp15b_page('/app')[0])->not->toHaveKey('unreadNotices');
});

it('asks nothing on the public website, not even for somebody who is signed in', function (): void {
    NoticeFixtures::row($this->user);
    NoticeFixtures::in($this->user);

    [$props, $asked] = wp15b_page('/bn');

    expect($props)->not->toHaveKey('unreadNotices')->and($asked)->toBe([]);
});

it('counts to a hundred by the index of the unread ones, also with 5,000 of them', function (): void {
    NoticeFixtures::many($this->user, 5000);
    [$other] = PeopleFixtures::patient('Karim Uddin');
    NoticeFixtures::many($other, 500);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $count = app(UnreadNotices::class)->count($this->user);
    [$query] = DB::getQueryLog();
    DB::disableQueryLog();

    expect($count)->toBe(100)->and($query['query'])->toContain('limit 100')
        ->and(IndexPlan::of($query['query'], $query['bindings']))->toMatch('/Index (Only )?Scan using notifications_[a-z0-9_]+/')->not->toContain('Seq Scan');
    NoticeFixtures::in($this->user);
    expect(wp15b_page('/app')[0]['unreadNotices'])->toBe(100);
});

it('asks again for a part of a page only when the part names the number, and then also says none', function (): void {
    NoticeFixtures::in($this->user);
    $part = fn (string $only): array => [...SettingsFixtures::inertia(), 'X-Inertia-Partial-Component' => 'patient/home', 'X-Inertia-Partial-Data' => $only];

    [$without, $asked] = wp15b_page('/app', $part('auth'));
    expect($without)->not->toHaveKey('unreadNotices')->and($asked)->toBe([]);

    expect(wp15b_page('/app', $part('unreadNotices'))[0])->toMatchArray([BellCount::PROP => 0]);
});

it('opens the page without a number when the count fails, and reports the fault', function (): void {
    NoticeFixtures::row($this->user);
    NoticeFixtures::in($this->user);
    app()->bind(UnreadNotices::class, fn () => throw new RuntimeException('the count fell over'));
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message;
    });

    expect(wp15b_page('/app')[0])->not->toHaveKey('unreadNotices')->and($lines)->toBe(['the count fell over']);
});
