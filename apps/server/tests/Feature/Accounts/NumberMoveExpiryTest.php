<?php

declare(strict_types=1);

use App\Core\Queues\QueueName;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Jobs\CloseOldNumberMovesJob;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, M-3 (plan-WP-08 decision 37): a request nobody decided closes itself 14 days after it was made, and until
 * then the owner's link stops it. The person who sent it hears the same words as after a refusal, and may send another.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A request made now, checked when asked. @return array{0: User, 1: PhoneChangeRequest, 2: string} */
function expiryMove(bool $checked = false): array
{
    [$user] = PeopleFixtures::patient();
    $new = FlowsFixtures::phone();
    $move = MoveFixtures::request($user, $new, hoursAgo: 0);
    if ($checked) {
        MoveFixtures::check(test()->checker, $move->id);
    }

    return [$user, $move->refresh(), $new];
}

function expiryRun(): void
{
    app()->call([new CloseOldNumberMovesJob, 'handle']);
}

/** @return array<string, mixed> */
function expiryPage(PhoneChangeRequest $move): array
{
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get("/admin/phone-moves/{$move->id}")->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return $props;
}

it('closes an undecided request after 14 days, not a minute before, once, and tells the number that asked', function (bool $checked): void {
    [$user, $move, $new] = expiryMove($checked);
    [, $young] = expiryMove();
    $young->forceFill(['created_at' => $this->clock->now()->addMinute()])->save();
    $this->clock->advance('13 days 23 hours 59 minutes');
    expiryRun();
    expect($move->refresh()->status)->toBe($checked ? 'verified' : 'pending');

    $this->clock->advance('1 minute');
    expiryRun();
    expiryRun();

    $audit = AccessFixtures::audits('phone_move.expired');
    expect($move->refresh()->status)->toBe('rejected')
        ->and($move->new_phone_enc)->toBeNull()
        ->and($move->objected_at)->toBeNull()
        ->and($user->refresh()->status)->toBe('active')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->subject_id)->toBe($move->id)
        ->and($audit[0]->actor_user_id)->toBeNull()
        ->and(AccessFixtures::texts($new, 'accounts.phone_move_refused'))->toHaveCount(1)
        ->and($young->refresh()->status)->toBe('pending');
    // The account and the number are free for another request.
    expect(MoveFixtures::request($user, $new)->status)->toBe('pending');
})->with(['pending' => [false], 'checked' => [true]]);

it('leaves a closed request alone, however old', function (): void {
    [, $move] = expiryMove();
    $move->forceFill(['status' => 'rejected', 'new_phone_enc' => null, 'objected_at' => $this->clock->now()])->save();
    $this->clock->advance('30 days');

    expiryRun();

    expect(AccessFixtures::audits('phone_move.expired'))->toBe([]);
});

it('takes no check and no approval of a request past its time, also before the job came round', function (): void {
    [$user, $move] = expiryMove(checked: true);
    [, $pending] = expiryMove();
    $old = (string) $user->phone_enc;
    AccessFixtures::signIn($this->approver);
    $closes = $this->clock->now()->addDays(14);
    expect(expiryPage($move)['move']['closesAt'])->toBe(DhakaTime::toDhaka($closes)->toIso8601String());
    $this->clock->advance('14 days');
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$move->id}/approve", MoveFixtures::approval($move))
        ->assertStatus(409)->assertJsonPath('code', 'phone_move_expired')->assertJsonPath('title', __('accounts_errors.phone_move_expired'));
    foreach (['check' => MoveFixtures::checked(), 'numbers' => [], 'warn' => []] as $step => $data) {
        $this->postJson("/admin/phone-moves/{$pending->id}/{$step}", $data)->assertStatus(409)->assertJsonPath('code', 'phone_move_expired');
    }

    expect($user->refresh()->phone_enc)->toBe($old)
        ->and($move->refresh()->status)->toBe('verified')
        ->and(array_filter(array_intersect_key(expiryPage($move)['actions'], array_flip(['approve', 'check', 'numbers', 'warn']))))->toBe([]);
    // A refusal still tells the person why nothing happened.
    $this->postJson("/admin/phone-moves/{$pending->id}/refuse", ['reason' => 'Nobody answered the calls'])->assertStatus(303);
    expect($pending->refresh()->status)->toBe('rejected');
});

it('runs every hour on the maintenance queue, never twice at once', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === CloseOldNumberMovesJob::class);

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe('0 * * * *')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and((new CloseOldNumberMovesJob)->queue)->toBe(QueueName::Maintenance->value);
});
