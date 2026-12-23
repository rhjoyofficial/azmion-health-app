<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PinHasher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review of 22 Dec 2026 (plan-WP-08 decision 37). The text to the OLD number promised the owner 72 hours to object,
 * but two staff may approve within minutes, and from then on that link did nothing: a promise that was not true, and an owner
 * with nothing left. Now the text at the request names no time, and the text after the approval carries WP-07's own freeze
 * link (R12: 72 hours, once), which locks the moved account.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A support move that one person has checked. @return array{user: User, request: PhoneChangeRequest, old: string, new: string} */
function ownerLockChecked(string $locale = 'en'): array
{
    [$user] = PeopleFixtures::patient();
    $user->forceFill(['locale' => $locale])->save();
    $new = FlowsFixtures::phone();
    $request = MoveFixtures::request($user, $new);
    MoveFixtures::check(test()->checker, $request->id, 'Video call at noon', 'Checked');

    return ['user' => $user, 'request' => $request->refresh(), 'old' => (string) $user->phone_enc, 'new' => $new];
}

function ownerLockApprove(PhoneChangeRequest $request): void
{
    AccessFixtures::signIn(test()->approver);
    MoveFixtures::approve(test()->approver, $request->id, 'All in order');
    app('auth')->forgetGuards();
    test()->flushSession();
}

/** The one text of $key to $phone, with its link taken out. @return array{0: string, 1: string|null} the words, the path of the link */
function ownerLockText(string $phone, string $key): array
{
    $texts = AccessFixtures::texts($phone, $key);
    expect($texts)->toHaveCount(1);
    $link = preg_match('~'.preg_quote((string) config('app.url'), '~').'(/[a-z/-]+/[A-Za-z0-9_-]{43})\b~', $texts[0], $found) === 1 ? $found : [null, null];

    return [$link[0] === null ? $texts[0] : str_replace($link[0], 'LINK', $texts[0]), $link[1]];
}

/** An approved move and the path of the lock link its old number got. @return array{user: User, request: PhoneChangeRequest, old: string, new: string, link: string} */
function ownerLockMoved(): array
{
    $move = ownerLockChecked();
    ownerLockApprove($move['request']);
    $move['user']->refresh();

    return $move + ['link' => (string) ownerLockText($move['old'], 'accounts.phone_move_old_number')[1]];
}

/** The state of the freeze page or of the objection page. */
function ownerLockState(TestResponse $answer, string $component = 'website/freeze'): string
{
    $page = json_decode((string) json_encode($answer->assertOk()->viewData('page')), true);
    expect($page['component'])->toBe($component);

    return $page['props']['state'];
}

/** A pin_reset ticket won with a code to $phone. */
function ownerLockPinTicket(string $phone): string
{
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone, 'app' => 'patient', 'purpose' => 'pin_reset'])->assertStatus(202);

    return (string) test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => (string) FlowsFixtures::code($phone), 'purpose' => 'pin_reset'])
        ->assertOk()->json('ticket');
}

it('promises no time in the text at the request, only a link to stop it now', function (string $locale, string $words): void {
    $move = ownerLockChecked($locale);

    [$text, $link] = ownerLockText($move['old'], 'accounts.phone_move_requested');

    expect($text)->toEndWith($words)
        ->and($text)->not->toMatch('/[0-9০-৯]/u')
        ->and($link)->toStartWith('/phone-move/object/');
})->with([
    'en' => ['en', 'If this was not you, stop it here now: LINK'],
    'bn' => ['bn', 'আপনি না হলে এখনই এখানে থামান: LINK'],
]);

it('sends the old number one link to lock the account after the approval, and the new number none', function (string $locale, string $words): void {
    $move = ownerLockChecked($locale);
    ownerLockApprove($move['request']);

    [$text, $link] = ownerLockText($move['old'], 'accounts.phone_move_old_number');
    $ticket = DB::table('auth_tickets')->where('user_id', $move['user']->id)->whereNull('consumed_at')->sole();

    expect($text)->toEndWith($words)
        ->and($text)->not->toContain('Rahima')
        ->and($link)->toStartWith('/freeze/')
        ->and($ticket->kind)->toBe('freeze')
        ->and((int) $this->clock->now()->diffInHours($ticket->expires_at))->toBe(72)
        ->and(implode(' ', AccessFixtures::texts($move['new'])))->not->toContain('/freeze/')
        ->and(implode(' ', AccessFixtures::texts($move['new'])))->not->toContain('http');
})->with([
    'en' => ['en', 'your account no longer uses this number. If you did not ask for this, lock the account here within 72 hours: LINK'],
    'bn' => ['bn', 'আপনার অ্যাকাউন্ট আর এই নম্বর ব্যবহার করছে না। আপনি না চাইলে 72 ঘণ্টার মধ্যে এখানে অ্যাকাউন্ট লক করুন: LINK'],
]);

it('locks the moved account from that link, ends the session of the new number, and works once', function (): void {
    ['user' => $user, 'request' => $request, 'new' => $new, 'link' => $link] = ownerLockMoved();
    [, $deviceId] = FlowsFixtures::appToken($user);

    // A message app that previews the link changes nothing.
    expect(ownerLockState($this->get($link)))->toBe('confirm')
        ->and($user->refresh()->status)->toBe('active');

    expect(ownerLockState($this->post($link)))->toBe('done')
        ->and($user->refresh()->status)->toBe('locked')
        ->and(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        // The finished move stays what it is: staff see that it happened, and the number did not go back by itself.
        ->and($request->refresh()->status)->toBe('completed')
        ->and($user->phone_enc)->toBe($new)
        ->and(AccessFixtures::audits('account.frozen_by_link'))->toHaveCount(1);

    app(UnlockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $user->id, 'The owner was verified');
    expect(ownerLockState($this->get($link)))->toBe('invalid')
        ->and(ownerLockState($this->post($link)))->toBe('invalid')
        ->and($user->refresh()->status)->toBe('active');
});

it('locks until 72 hours after the approval and not later', function (): void {
    ['user' => $user, 'link' => $link] = ownerLockMoved();
    $this->clock->advance('71 hours 59 minutes');
    expect(ownerLockState($this->get($link)))->toBe('confirm');

    $this->clock->advance('1 minute');

    expect(ownerLockState($this->get($link)))->toBe('invalid')
        ->and(ownerLockState($this->post($link)))->toBe('invalid')
        ->and($user->refresh()->status)->toBe('active');
});

it('still locks when the holder of the new number reset the PIN and moved the account on', function (): void {
    ['user' => $user, 'new' => $new, 'link' => $link] = ownerLockMoved();
    $ticket = ownerLockPinTicket($new);
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertSuccessful();
    $third = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $third, 'en');
    app(ConfirmPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($new), AccountsFlowsFixtures::codeFor($third), null);
    expect($user->refresh()->phone_enc)->toBe($third);

    expect(ownerLockState($this->post($link)))->toBe('done')
        ->and($user->refresh()->status)->toBe('locked');
});

it('leaves the holder of the new number no way to undo the lock: PIN reset, sign-in, a new move', function (): void {
    ['user' => $user, 'request' => $request, 'new' => $new, 'link' => $link] = ownerLockMoved();
    $before = ownerLockPinTicket($new);
    $this->clock->advance('2 minutes');
    // A second support move, opened by the same hands before the owner reads the text.
    $open = MoveFixtures::request($user);
    expect(ownerLockState($this->post($link)))->toBe('done')
        ->and($open->refresh()->status)->toBe('rejected')
        ->and($request->refresh()->status)->toBe('completed');

    // A PIN ticket won before the lock, and one asked for after it.
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $before, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $new, 'app' => 'patient', 'purpose' => 'pin_reset'])->assertStatus(202);
    $late = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $new, 'code' => (string) FlowsFixtures::code($new), 'purpose' => 'pin_reset']);
    expect($late->status())->toBeGreaterThanOrEqual(400)->and($late->json('ticket'))->toBeNull();

    // A sign-in with the code and the right PIN.
    $this->clock->advance('2 minutes');
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $new, 'app' => 'patient'])->assertStatus(202);
    $signIn = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $new, 'code' => (string) FlowsFixtures::code($new)]);
    if ($signIn->json('ticket') !== null) {
        $signIn = $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $signIn->json('ticket'), 'pin' => FlowsFixtures::PIN]);
    }
    $signIn->assertStatus(423)->assertJsonPath('code', 'account_locked');

    // Another support move: the answer is the usual one, and nothing opens. A marked account takes only the way back (H-1).
    $this->clock->advance('2 minutes');
    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($user->refresh()))->assertStatus(202);
    expect(PhoneChangeRequest::query()->where('user_id', $user->id)->whereIn('status', ['pending', 'verified'])->count())->toBe(0)
        ->and($user->refresh()->phone_enc)->toBe($new);

    expect($user->refresh()->status)->toBe('locked')
        ->and(app(PinHasher::class)->check($user->id, FlowsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('says on the objection link that the move is done, and objects to nothing', function (): void {
    $move = ownerLockChecked();
    $objection = (string) ownerLockText($move['old'], 'accounts.phone_move_requested')[1];
    ownerLockApprove($move['request']);

    foreach ([$this->get($objection), $this->post($objection)] as $answer) {
        $props = array_intersect_key(json_decode((string) json_encode($answer->viewData('page')), true)['props'], ['state' => 0, 'returns' => 0, 'actions' => 0]);
        expect(ownerLockState($answer, 'website/number-move-object'))->toBe('moved')
            ->and($props['returns'])->toBeFalse()
            ->and($props['actions']['confirm'])->toBeNull()
            ->and(AccountsPagesContract::mismatches('website/number-move-object', $props))->toBe([]);
    }
    expect($move['request']->refresh()->status)->toBe('completed')
        ->and($move['request']->objected_at)->toBeNull()
        ->and(AccessFixtures::audits('phone_move.objected'))->toBe([]);
    $this->clock->advance('14 days');
    expect(ownerLockState($this->get($objection), 'website/number-move-object'))->toBe('invalid');
});

it('puts the lock link into the one text and nowhere else: no log line, audit row, notification or readable message row', function (): void {
    Log::spy();
    ['link' => $link] = ownerLockMoved();
    $token = basename($link);
    $this->post($link)->assertOk();

    expect($token)->toMatch('/\A[A-Za-z0-9_-]{43}\z/');
    foreach (['audit_logs', 'notifications', 'message_logs', 'auth_tickets', 'phone_change_requests'] as $table) {
        $rows = implode("\n", array_column(DB::select("SELECT row_to_json(t)::text AS j FROM {$table} t"), 'j'));
        expect($rows)->not->toBe('', $table)->and(str_contains($rows, $token))->toBeFalse($table);
    }
    foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'log'] as $level) {
        Log::shouldNotHaveReceived($level, fn (mixed ...$with): bool => str_contains((string) json_encode($with), $token));
    }
});

it('moves nothing when no link can be made for the owner: the public address is not usable', function (): void {
    $move = ownerLockChecked();
    AccessFixtures::signIn($this->approver);
    config(['app.url' => '']);

    expect(fn () => MoveFixtures::approve($this->approver, $move['request']->id, 'All in order'))->toThrow(RuntimeException::class);

    expect($move['user']->refresh()->phone_enc)->toBe($move['old'])
        ->and($move['request']->refresh()->status)->toBe('verified');
});
