<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\LockAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * CR-33 (owner decision, 22 Dec 2026): a lost-number move waits before it can be approved, 24 hours unless the setting says
 * otherwise, so the owner has time to read the text on the old number and stop it. The wait runs from the request, not from
 * the check, and is judged by the server clock under the locks of the approval.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A request opened NOW by the real job, without a web request before it (a setting can still change), and checked. */
function waitMove(bool $checked = true): PhoneChangeRequest
{
    [$user] = PeopleFixtures::patient();
    $user->forceFill(['locale' => 'en'])->save();
    app()->call([new OpenSupportNumberMoveJob(PhoneChangeEvidence::factory()->create()->id, $user->id, (string) $user->phone_enc, FlowsFixtures::phone(), true, true), 'handle']);
    $request = PhoneChangeRequest::query()->where('user_id', $user->id)->sole();
    if ($checked) {
        MoveFixtures::check(test()->checker, $request->id, 'Video call at noon', 'Checked');
    }

    return $request->refresh();
}

/** The approval by its Action: null when the account moved, else the problem code. */
function waitApprove(PhoneChangeRequest $request, ?User $approver = null): ?string
{
    $approver ??= test()->approver;
    AccessFixtures::signIn($approver);

    return AccessFixtures::problem(fn () => MoveFixtures::approve($approver, $request->id, 'All in order'));
}

/** The approval over the page's own route, as the page posts it or as JSON. */
function waitPost(string $side, PhoneChangeRequest $request): TestResponse
{
    AccessFixtures::signIn(test()->approver);
    $url = "/admin/phone-moves/{$request->id}";

    return $side === 'json'
        ? test()->postJson("{$url}/approve", MoveFixtures::approval($request, 'All in order'))
        : PeopleFixtures::form('post', "{$url}/approve", MoveFixtures::approval($request, 'All in order'), $url);
}

/** What an approval would change. @return list<mixed> */
function waitState(PhoneChangeRequest $request): array
{
    return [
        DB::table('phone_change_requests')->where('id', $request->id)->first(['status', 'checked_by', 'approved_by', 'completed_at', 'updated_at']),
        DB::table('users')->where('id', $request->user_id)->value('phone_enc'),
        DB::table('audit_logs')->where('action', 'like', 'phone_move.%')->count(),
        DB::table('auth_tickets')->where('user_id', $request->user_id)->whereNull('consumed_at')->count(),
        DB::table('message_logs')->count(),
    ];
}

/** The page of one request. @return array<string, mixed> its own props */
function waitPage(PhoneChangeRequest $request): array
{
    AccessFixtures::signIn(test()->approver);
    app()->forgetScopedInstances();
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get("/admin/phone-moves/{$request->id}");
    test()->flushHeaders();
    $answer->assertOk();
    $page = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $page))->toBe([]);

    return $page;
}

it('is a setting of 0 to 72 hours, 24 by default, changed only with a fresh step-up', function (): void {
    $row = DB::table('setting_definitions')->where('key', 'accounts.phone_move_wait_hours')->sole();

    expect($row->type)->toBe('int')
        ->and(json_decode((string) $row->default_value))->toBe(24)
        ->and(json_decode((string) $row->min_value))->toBe(0)
        ->and(json_decode((string) $row->max_value))->toBe(72)
        ->and($row->takes_effect)->toBe('new_records')
        ->and($row->needs_step_up)->toBeTrue()
        ->and($row->step_up_class)->toBe('role');
});

it('refuses an approval one minute early, says from when it is possible, and moves the account at that time', function (string $side): void {
    $request = waitMove();
    $from = $this->clock->now()->addHours(24);
    $words = __('accounts_errors.phone_move_too_early');
    $this->clock->advance('23 hours 59 minutes');
    $before = waitState($request);

    $early = waitPost($side, $request);

    if ($side === 'json') {
        $early->assertStatus(409)->assertJsonPath('code', 'phone_move_too_early')->assertJsonPath('approvable_at', DhakaTime::toDhaka($from)->toIso8601String());
        $told = (string) $early->json('title');
    } else {
        $told = (string) PeopleFixtures::errors($early)['form'];
    }
    expect($words)->not->toBe('accounts_errors.phone_move_too_early')
        ->and($told)->toContain(DateFormat::dateTime($from))
        ->and(waitState($request))->toEqual($before);

    $this->clock->advance('1 minute');
    waitPost($side, $request)->assertStatus(303);
    expect($request->refresh()->status)->toBe('completed');
})->with(['json', 'inertia']);

it('shows on the page from when it can be approved, and gives the button only then', function (): void {
    $request = waitMove();
    $from = DhakaTime::toDhaka($this->clock->now()->addHours(24))->toIso8601String();

    $waiting = waitPage($request);
    expect($waiting['move']['approvableAt'])->toBe($from)
        ->and($waiting['actions']['approve'])->toBeNull()
        ->and($waiting['actions']['refuse'])->not->toBeNull();

    $this->clock->advance('24 hours');
    $ready = waitPage($request);
    expect($ready['move']['approvableAt'])->toBe($from)
        ->and($ready['actions']['approve'])->toEndWith("/admin/phone-moves/{$request->id}/approve");

    waitPost('inertia', $request)->assertStatus(303);
    $closed = waitPage($request);
    expect($closed['move']['approvableAt'])->toBeNull()->and($closed['actions']['approve'])->toBeNull();
});

it('keeps the wait a request was opened with, whatever the setting says later (RW8D2, L-6)', function (): void {
    $request = waitMove();
    // One admin with the setting and two approvers would else need a minute.
    MoveFixtures::setting('accounts.phone_move_wait_hours', 0);
    $this->clock->advance('23 hours 59 minutes');
    expect($request->wait_hours)->toBe(24)
        ->and(waitApprove($request))->toBe('phone_move_too_early');

    MoveFixtures::setting('accounts.phone_move_wait_hours', 72);
    $this->clock->advance('1 minute');
    expect(waitApprove($request))->toBeNull()->and($request->refresh()->status)->toBe('completed')
        ->and(waitMove(checked: false)->wait_hours)->toBe(72);
});

it('tells every active admin when the wait goes under a day, and only then', function (): void {
    $admins = [AccessFixtures::staff(['ADM'], 'Admin One'), AccessFixtures::staff(['ADM'], 'Admin Two')];
    $locked = AccessFixtures::staff(['ADM'], 'Admin Locked');
    $locked->forceFill(['status' => 'locked'])->save();
    $told = fn (): array => array_map(fn (User $user): int => AccessFixtures::notices($user, 'accounts.phone_move_wait_short'), [...$admins, $locked, $this->checker]);

    MoveFixtures::setting('accounts.phone_move_wait_hours', 48);
    MoveFixtures::setting('accounts.phone_move_wait_hours', 24);
    MoveFixtures::setting('accounts.phone_move_evidence_days', 40);
    expect($told())->toBe([0, 0, 0, 0]);

    MoveFixtures::setting('accounts.phone_move_wait_hours', 23);

    $notice = Notification::query()->where('template_key', 'accounts.phone_move_wait_short')->where('user_id', $admins[0]->id)->sole();
    expect($told())->toBe([1, 1, 0, 0])
        ->and($notice->title.$notice->body_enc)->toContain('23')
        ->and($notice->title.$notice->body_enc)->not->toContain('{');
});

it('has no wait when the setting is 0', function (): void {
    MoveFixtures::setting('accounts.phone_move_wait_hours', 0);
    $request = waitMove();

    expect(waitApprove($request))->toBeNull()->and($request->refresh()->status)->toBe('completed');
});

it('lets the owner stop the move inside the wait, for good', function (): void {
    $request = waitMove();
    $this->clock->advance('23 hours');
    app(ObjectToNumberMove::class)->bySignedIn(User::query()->findOrFail($request->user_id), $request);
    $this->clock->advance('2 hours');

    expect(waitApprove($request))->toBe('phone_move_changed')->and($request->refresh()->status)->toBe('rejected');
});

it('does not start the wait again when the request goes back to be checked', function (): void {
    $request = waitMove();
    $this->clock->advance('23 hours');
    app(LockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $this->checker->id, 'Left the company today');
    // The lost check is told first, also inside the wait.
    expect(waitApprove($request))->toBe('phone_move_check_again')->and($request->refresh()->status)->toBe('pending');
    MoveFixtures::check($this->approver, $request->id, 'Checked again on a call', 'Checked again');
    $third = AccessFixtures::staff(['OPS'], 'Ops Third');
    expect(waitApprove($request, $third))->toBe('phone_move_too_early');

    $this->clock->advance('1 hour');

    expect(waitApprove($request, $third))->toBeNull()->and($request->refresh()->status)->toBe('completed');
});

it('asks for the wait before it looks at the number, so an early try learns nothing about it', function (): void {
    $request = waitMove();
    [$other] = PeopleFixtures::patient('Karima Khatun');
    $other->forceFill(['phone_enc' => $request->new_phone_enc, 'phone_hash' => $request->new_phone_hash])->save();

    expect(waitApprove($request))->toBe('phone_move_too_early');

    $this->clock->advance('24 hours');
    expect(waitApprove($request))->toBe('phone_move_unavailable');
});

it('needs no wait for a check or a refusal', function (): void {
    $request = waitMove(checked: false);
    AccessFixtures::signIn($this->checker);
    $this->postJson("/admin/phone-moves/{$request->id}/check", MoveFixtures::checked(['note' => 'Video call at noon', 'reason' => 'Checked']))->assertStatus(303);
    expect($request->refresh()->status)->toBe('verified');

    AccessFixtures::signIn($this->approver);
    $this->postJson("/admin/phone-moves/{$request->id}/refuse", ['reason' => 'Not the owner'])->assertStatus(303);
    expect($request->refresh()->status)->toBe('rejected');
});
