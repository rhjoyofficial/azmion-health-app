<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Support\Actions\Notices\MarkNoticesRead;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\NoticeFixtures;
use Tests\Support\RacePair;

/*
 * Two tabs mark notices as read at the same moment (plan-WP-15 decision 16): the first time stays, and neither locks the other out,
 * in whatever order the rows lie on the disk or stand in the request.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->pair = new RacePair;
    // The newer one is written first, so that a reading in the order of the disk meets it first.
    [$this->user, $this->newer, $this->older] = $this->pair->committed(function (): array {
        $user = User::factory()->withPhone('+8801711000098')->create();

        return [$user, NoticeFixtures::row($user, over: ['at' => '2027-01-15 05:00:02']), NoticeFixtures::row($user, over: ['at' => '2027-01-15 05:00:01'])];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

it('keeps the time of the tab that came first', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn () => app(MarkNoticesRead::class)->these($this->user, [$this->older->id]),
        function (): string {
            TestClock::install('2027-01-15 06:07:00');
            app(MarkNoticesRead::class)->these($this->user, [$this->older->id]);

            return 'done';
        });

    expect($answer)->toMatchArray(['waited' => true, 'value' => 'done', 'error' => null])
        ->and($this->pair->on(fn (): ?string => NoticeFixtures::readAt($this->older)))->toBe('2027-01-15 06:00:00');
})->with(RacePair::LEVELS);

it('takes the rows oldest first, so two tabs never lock each other out', function (): void {
    // The first tab holds the older row. While the second one, which marks both, waits for it, the first asks for the newer row. Had the
    // second begun with the newer one, each would hold what the other waits for, and PostgreSQL would end one of them (40P01).
    $newerIsFree = null;
    Event::listen(QueryExecuted::class, function (QueryExecuted $asked) use (&$newerIsFree): void {
        $first = DB::connection('race_pair_first');
        if ($asked->connectionName !== 'race_pair_watch' || $newerIsFree !== null || ! $first->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', $asked->bindings)) {
            return;
        }
        $newerIsFree = count($first->select('SELECT id FROM notifications WHERE id = ? FOR UPDATE SKIP LOCKED', [$this->newer->id])) === 1;
    });

    $answer = $this->pair->race('READ COMMITTED',
        fn () => app(MarkNoticesRead::class)->these($this->user, [$this->older->id]),
        function (): string {
            app(MarkNoticesRead::class)->all($this->user);

            return 'done';
        });

    expect($newerIsFree)->toBeTrue()->and($answer)->toMatchArray(['waited' => true, 'value' => 'done', 'error' => null])
        ->and($this->pair->on(fn (): ?string => NoticeFixtures::readAt($this->newer)))->toBe('2027-01-15 06:00:00');
});
