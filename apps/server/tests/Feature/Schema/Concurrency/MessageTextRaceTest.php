<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Http\StaleWrite;
use App\Core\Notify\Models\NotificationTemplate;
use App\Models\User;
use App\Modules\Support\Actions\Texts\PublishText;
use App\Modules\Support\Actions\Texts\RestoreText;
use App\Modules\Support\Actions\Texts\SaveText;
use App\Modules\Support\Support\SupportPermissions;
use Illuminate\Support\Facades\DB;
use Tests\Support\RacePair;
use Tests\Support\TextFixtures;

/*
 * Two people at one message text at the same time (plan-WP-15 decision 19), with two real connections, at both isolation levels: the
 * second waits, sees that the page is old and changes nothing, and there is exactly one published text before, between and after.
 * The first one's page is the same as the second one's: both opened it before anybody pressed.
 */

const TEXT_RACE_KEY = 'race.text';

beforeEach(function (): void {
    $this->pair = new RacePair;
    // The first answer on a permission comes from this lookup, and a later Gate::before cannot change it.
    $may = Mockery::mock(PermissionLookup::class);
    $may->shouldReceive('permissionsFor')->andReturn([SupportPermissions::TEXTS_EDIT, SupportPermissions::TEXTS_PUBLISH]);
    app()->instance(PermissionLookup::class, $may);
    $gate = Mockery::mock(StepUpGate::class);
    $gate->shouldReceive('isFresh')->andReturnTrue();
    app()->instance(StepUpGate::class, $gate);
    [$this->who, $this->old, $this->live, $this->shown] = $this->pair->committed(function (): array {
        $who = User::factory()->create();
        $make = fn (int $version, string $status, string $body): NotificationTemplate => tap((new NotificationTemplate)->forceFill([
            'key' => TEXT_RACE_KEY, 'channel' => 'sms', 'locale' => 'en', 'version' => $version, 'title' => null, 'body' => $body, 'status' => $status, 'edited_by' => $who->id,
        ]))->save();
        $old = $make(1, 'retired', '{{brand}}: the first words.');
        $live = $make(2, 'published', '{{brand}}: the words of now.');
        $make(3, 'draft', '{{brand}}: the next words.');

        return [$who, $old->refresh(), $live->refresh(), TextFixtures::shown($live)];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

function textRaceStep(object $test, string $what): Closure
{
    [$who, $old, $live, $shown] = [$test->who, $test->old->id, $test->live->id, $test->shown];

    return match ($what) {
        'save' => fn () => app(SaveText::class)->handle($who, $live, null, '{{brand}}: words of one.', $shown),
        'save too' => fn () => app(SaveText::class)->handle($who, $live, null, '{{brand}}: words of another.', $shown),
        'publish' => fn () => app(PublishText::class)->handle($who, $live, $shown, null),
        'restore' => fn () => app(RestoreText::class)->handle($who, $old, $shown, null),
    };
}

it('lets one of two win and tells the other that the page is old', function (string $level, string $first, string $second, array $after): void {
    $between = null;
    $answer = $this->pair->raceThenAgain($level, function () use ($first, &$between): void {
        textRaceStep($this, $first)();
        // Nobody else sees half of it: another connection still reads one published text, the old one.
        $between = DB::connection('race_pair_watch')->table('notification_templates')->where(['key' => TEXT_RACE_KEY, 'status' => 'published'])->pluck('version')->all();
    }, textRaceStep($this, $second));
    $rows = $this->pair->on(fn (): array => TextFixtures::versions($this->live));

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain(StaleWrite::CODE)->and($between)->toBe([2])->and($rows)->toBe($after);
})->with(RacePair::LEVELS)->with([
    'two saves' => ['save', 'save too', ['1 retired', '2 published', '3 draft']],
    'a save, then a publish of words nobody read' => ['save', 'publish', ['1 retired', '2 published', '3 draft']],
    'two publish' => ['publish', 'publish', ['1 retired', '2 retired', '3 published']],
    'a publish, then a save' => ['publish', 'save', ['1 retired', '2 retired', '3 published']],
    'a publish, then a way back' => ['publish', 'restore', ['1 retired', '2 retired', '3 published']],
    'a way back, then a publish' => ['restore', 'publish', ['1 retired', '2 retired', '3 draft', '4 published']],
]);
