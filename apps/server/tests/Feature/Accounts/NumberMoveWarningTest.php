<?php

declare(strict_types=1);

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Notify\Sms\SmsUnavailable;
use App\Core\Notify\Sms\UnavailableSmsSender;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, M-2 (plan-WP-08 decision 37, "the move waits"): the wait of CR-33 is there so the owner can read the text on
 * the old number. It counts from the moment the sender took that text, and a move whose owner was never warned is approved
 * by nobody.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    [$this->user] = PeopleFixtures::patient();
    $this->job = new OpenSupportNumberMoveJob(PhoneChangeEvidence::factory()->create()->id, $this->user->id, (string) $this->user->phone_enc, FlowsFixtures::phone(), true, true);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** No gateway from here on, or the one of the tests again. */
function warningGateway(bool $works): void
{
    app()->forgetInstance(SmsSender::class);
    $works ? SmsBinding::register(app()) : app()->instance(SmsSender::class, new UnavailableSmsSender);
}

/** The one request of the owner. */
function warningMove(): PhoneChangeRequest
{
    return PhoneChangeRequest::query()->where('user_id', test()->user->id)->sole();
}

function warningRun(): void
{
    app()->call([test()->job, 'handle']);
}

function warningApprove(): ?string
{
    AccessFixtures::signIn(test()->approver);

    return AccessFixtures::problem(fn () => MoveFixtures::approve(test()->approver, warningMove()->id));
}

/** @return array<string, mixed> the page of the request, held to the contract */
function warningPage(): array
{
    AccessFixtures::signIn(test()->checker);
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves/'.warningMove()->id)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return $props;
}

it('fails the job when the warning to the old number could not be sent, so the queue tries again, and nobody approves meanwhile', function (string $why): void {
    if ($why === 'no gateway') {
        warningGateway(false);
    } else {
        NotificationTemplate::query()->where('key', 'accounts.phone_move_requested')->where('channel', 'sms')->update(['status' => 'retired']);
    }

    expect(fn () => warningRun())->toThrow(SmsUnavailable::class);

    // The request stands, and the app and the staff heard of it.
    expect(warningMove()->owner_warned_at)->toBeNull()
        ->and(AccessFixtures::texts((string) $this->user->phone_enc))->toBe([])
        ->and(AccessFixtures::notices($this->user, 'accounts.phone_move_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_received'))->toBe(1);
    MoveFixtures::check($this->checker, warningMove()->id);
    warningGateway(true);
    $this->clock->advance('10 days');
    expect(warningApprove())->toBe('phone_move_not_warned')
        ->and(warningMove()->status)->toBe('verified');
    $page = warningPage();
    expect($page['move']['ownerWarnedAt'])->toBeNull()
        ->and($page['move']['approvableAt'])->toBeNull()
        ->and($page['actions']['approve'])->toBeNull()
        ->and($page['actions']['warn'])->toEndWith('/admin/phone-moves/'.warningMove()->id.'/warn');
})->with(['no gateway', 'no words for it']);

it('counts the wait from the text and not from the request', function (): void {
    warningGateway(false);
    expect(fn () => warningRun())->toThrow(SmsUnavailable::class);
    MoveFixtures::check($this->checker, warningMove()->id);
    $this->clock->advance('5 hours');
    warningGateway(true);

    warningRun();

    $warned = $this->clock->now();
    expect(warningMove()->owner_warned_at?->equalTo($warned))->toBeTrue()
        ->and(AccessFixtures::audits('phone_move.owner_warned'))->toHaveCount(1)
        // The second run warns the owner; the app and the staff were told by the first.
        ->and(AccessFixtures::notices($this->user, 'accounts.phone_move_requested'))->toBe(1)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_received'))->toBe(1);
    $page = warningPage();
    expect($page['move']['ownerWarnedAt'])->toBe(DhakaTime::toDhaka($warned)->toIso8601String())
        ->and($page['move']['approvableAt'])->toBe(DhakaTime::toDhaka($warned->addHours(24))->toIso8601String())
        ->and($page['actions']['warn'])->toBeNull();
    $this->clock->advance('23 hours 59 minutes');
    expect(warningApprove())->toBe('phone_move_too_early');

    $this->clock->advance('1 minute');
    expect(warningApprove())->toBeNull();
});

it('keeps the first time when the owner is warned twice', function (): void {
    warningRun();
    $first = warningMove()->owner_warned_at;
    $this->clock->advance('3 hours');

    warningRun();

    expect($first)->not->toBeNull()
        ->and(warningMove()->owner_warned_at?->equalTo($first))->toBeTrue()
        ->and(AccessFixtures::audits('phone_move.owner_warned'))->toHaveCount(1);
});

it('lets staff send the warning again while it was never sent, and not after', function (): void {
    warningGateway(false);
    expect(fn () => warningRun())->toThrow(SmsUnavailable::class);
    $url = '/admin/phone-moves/'.warningMove()->id;
    AccessFixtures::signIn($this->checker);
    $this->postJson("{$url}/warn")->assertStatus(503)->assertJsonPath('code', 'phone_move_text_not_sent')->assertJsonPath('title', __('accounts_errors.phone_move_text_not_sent'));
    expect(warningMove()->owner_warned_at)->toBeNull();

    warningGateway(true);
    $this->postJson("{$url}/warn")->assertStatus(303);

    $texts = AccessFixtures::texts((string) $this->user->phone_enc, 'accounts.phone_move_requested');
    expect(warningMove()->owner_warned_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($texts)->toHaveCount(1)
        ->and($texts[0])->toContain('/phone-move/object/')
        ->and(AccessFixtures::audits('phone_move.owner_warned')[0]->actor_user_id)->toBe($this->checker->id);
    $this->postJson("{$url}/warn")->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');
    expect(AccessFixtures::texts((string) $this->user->phone_enc, 'accounts.phone_move_requested'))->toHaveCount(1);
});

it('approves nothing while no text can be sent: the old number must hear that the account moved', function (): void {
    warningRun();
    MoveFixtures::check($this->checker, warningMove()->id);
    $this->clock->advance('24 hours');
    $old = (string) $this->user->phone_enc;
    warningGateway(false);

    expect(warningApprove())->toBe('phone_move_text_not_sent')
        ->and(warningMove()->status)->toBe('verified')
        ->and($this->user->refresh()->phone_enc)->toBe($old);

    warningGateway(true);
    expect(warningApprove())->toBeNull();
});
