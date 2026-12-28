<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\FlowsFixtures;
use Tests\Support\NoticeFixtures;
use Tests\Support\PeopleFixtures;

uses(RefreshDatabase::class);

/* Marking as read, some or all, on the website and in the app (plan-WP-15 decision 16). */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    [$this->user] = PeopleFixtures::patient();
    [$this->other] = PeopleFixtures::patient('Karim Uddin');
    $this->mine = NoticeFixtures::row($this->user);
    $this->second = NoticeFixtures::row($this->user);
    $this->theirs = NoticeFixtures::row($this->other);
});

dataset('doors of reading', [
    'the website' => fn ($user, array $data) => NoticeFixtures::read($user, $data),
    'the app' => fn ($user, array $data) => NoticeFixtures::api($user, 'POST', '/read', $data),
]);

it('marks the notices it is given, and says how many are left', function (Closure $read): void {
    $read($this->user, ['ids' => [$this->mine->id]])->assertNoContent()->assertHeader('X-Unread-Count', '1');

    expect(NoticeFixtures::readAt($this->mine))->toBe('2027-01-15 06:00:00')->and(NoticeFixtures::readAt($this->second))->toBeNull();
})->with('doors of reading');

it('changes nothing for the id of somebody else or an unknown one, answers the same and writes nothing about it', function (Closure $read): void {
    $lines = 0;
    Event::listen(MessageLogged::class, function () use (&$lines): void {
        $lines++;
    });
    $before = DB::table('audit_logs')->count();
    $foreign = $read($this->user, ['ids' => [$this->theirs->id]])->assertNoContent()->assertHeader('X-Unread-Count', '2');
    $unknown = $read($this->user, ['ids' => [(string) Str::uuid7()]])->assertNoContent()->assertHeader('X-Unread-Count', '2');

    expect(NoticeFixtures::readAt($this->theirs))->toBeNull()->and($foreign->getContent())->toBe($unknown->getContent())
        ->and($lines)->toBe(0)->and(DB::table('audit_logs')->count())->toBe($before);

    // Together with an own one, the own one is still marked.
    $read($this->user, ['ids' => [$this->theirs->id, $this->mine->id]])->assertHeader('X-Unread-Count', '1');
    expect(NoticeFixtures::readAt($this->theirs))->toBeNull()->and(NoticeFixtures::readAt($this->mine))->not->toBeNull();
})->with('doors of reading');

it('marks all own ones, and nobody else\'s', function (Closure $read): void {
    $read($this->user, ['all' => true])->assertNoContent()->assertHeader('X-Unread-Count', '0');

    expect(NoticeFixtures::readAt($this->mine))->not->toBeNull()->and(NoticeFixtures::readAt($this->second))->not->toBeNull()
        ->and(NoticeFixtures::readAt($this->theirs))->toBeNull();
})->with('doors of reading');

it('leaves a notice unread that came after the page was made', function (Closure $read): void {
    $late = NoticeFixtures::row($this->user, over: ['at' => '2027-01-15 05:59:59.500001']);

    $read($this->user, ['all' => true, 'up_to' => '2027-01-15T05:59:59.500000Z'])->assertHeader('X-Unread-Count', '1');

    expect(NoticeFixtures::readAt($late))->toBeNull()->and(NoticeFixtures::readAt($this->mine))->not->toBeNull();
})->with('doors of reading');

it('keeps the first time when the button is pressed twice', function (Closure $read): void {
    $read($this->user, ['ids' => [$this->mine->id]]);
    $this->clock->advance('+5 minutes');
    $read($this->user, ['ids' => [$this->mine->id, $this->mine->id]])->assertNoContent();
    $read($this->user, ['all' => true])->assertNoContent();

    expect(NoticeFixtures::readAt($this->mine))->toBe('2027-01-15 06:00:00')->and(NoticeFixtures::readAt($this->second))->toBe('2027-01-15 06:05:00');
})->with('doors of reading');

it('refuses a body that says nothing, both, too much or no ids', function (Closure $read, array $data): void {
    $read($this->user, $data)->assertStatus(422);

    expect(NoticeFixtures::readAt($this->mine))->toBeNull();
})->with('doors of reading')->with([
    'nothing' => [[]],
    'an empty list' => [['ids' => []]],
    'not an id' => [['ids' => ['1}, {']]],
    'a list of lists' => [['ids' => [['0194d2a0-0000-7000-8000-000000000001']]]],
    'all is no' => [['all' => false]],
    'both' => [['ids' => ['0194d2a0-0000-7000-8000-000000000001'], 'all' => true]],
    'more than a hundred' => [['ids' => array_fill(0, 101, '0194d2a0-0000-7000-8000-000000000001')]],
    'a time that is none' => [['all' => true, 'up_to' => 'tomorrow']],
    'a time for some' => [['ids' => ['0194d2a0-0000-7000-8000-000000000001'], 'up_to' => '2027-01-15T05:59:59.500000Z']],
]);

it('counts no further than a hundred', function (): void {
    NoticeFixtures::many($this->user, 150);

    expect(NoticeFixtures::page($this->user)['unread'])->toBe(100);
});
