<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Jobs\PurgePhoneMoveEvidenceJob;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Models\ExportJob;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\AdminPagesContract;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, H-1 (plan-WP-08 decision 37, the way back, points 2 to 8): the holder of the number an account was moved away
 * from asks for it back. X is that number, N the one the account has now. The same form answers it, and tells nobody that it
 * is something else; N hears it and may speak, but cannot stop it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    [$this->user] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** @return list<PhoneChangeRequest> the open support requests of $user */
function wayBackOpen(User $user): array
{
    return PhoneChangeRequest::query()->where('user_id', $user->id)->where('method', 'support_check')->whereIn('status', ['pending', 'verified'])->get()->all();
}

/** The path of the link in the one text that tells N of the way back. */
function wayBackLink(User $user): string
{
    $texts = AccessFixtures::texts((string) $user->phone_enc, 'accounts.phone_return_requested');
    expect($texts)->toHaveCount(1)->and(preg_match('~/phone-move/object/[A-Za-z0-9_-]{43}~', $texts[0], $found))->toBe(1);

    return $found[0];
}

/** The state of the page of that link, its props held to the contract. */
function wayBackState(string $verb, string $link): string
{
    return wayBackSays($verb, $link)[0];
}

/** @return array{0: string, 1: bool} the state of the page of that link, and whether it says that this is a way back */
function wayBackSays(string $verb, string $link): array
{
    $page = json_decode((string) json_encode(test()->{$verb}($link)->assertOk()->viewData('page')), true);
    $props = array_intersect_key($page['props'], array_flip(['state', 'returns', 'actions']));
    expect(AccountsPagesContract::mismatches('website/number-move-object', $props))->toBe([])
        ->and($props['actions']['confirm'] !== null)->toBe($props['state'] === 'confirm');

    return [$props['state'], $props['returns']];
}

it('opens a way back for the holder of the marked number, tells the number of now and the staff', function (string $method): void {
    MoveFixtures::wrongMove($this->user, $method);
    $now = (string) $this->user->phone_enc;

    MoveFixtures::wayBack($this->user, $this->old);

    [$request] = wayBackOpen($this->user);
    expect($request->returns)->toBeTrue()
        ->and($request->status)->toBe('pending')
        ->and(bin2hex((string) $request->getAttribute('old_phone_hash')))->toBe(bin2hex(BlindIndex::of(BlindIndex::PHONE, $now)))
        ->and(bin2hex((string) $request->getAttribute('new_phone_hash')))->toBe(bin2hex(BlindIndex::of(BlindIndex::PHONE, $this->old)))
        ->and($request->name_matched)->toBeTrue()
        ->and($request->birth_date_matched)->toBeTrue()
        ->and($request->owner_warned_at)->not->toBeNull()
        ->and($request->wait_hours)->toBe(24)
        ->and(PhoneChangeEvidence::query()->where('request_id', $request->id)->count())->toBe(1)
        ->and(AccessFixtures::texts($this->old, 'accounts.phone_return_requested'))->toBe([])
        ->and(AccessFixtures::texts($now, 'accounts.phone_move_requested'))->toBe([])
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_return_received'))->toBe(1)
        ->and(AccessFixtures::notices($this->user, 'accounts.phone_move_requested'))->toBe(0)
        ->and($this->user->refresh()->status)->toBe('locked');
    wayBackLink($this->user);
})->with(['after a support move' => ['support_check'], 'after a move with both codes' => ['old_and_new_codes']]);

it('is asked only with the number just proven: any other typed number opens nothing', function (): void {
    MoveFixtures::wrongMove($this->user);

    // Somebody who knows X, with a SIM of their own.
    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($this->user, ['old_phone' => $this->old]))->assertStatus(202);
    // X itself, but typing a number that is not X.
    MoveFixtures::submit('api', MoveFixtures::ticket($this->old), MoveFixtures::form($this->user, ['old_phone' => FlowsFixtures::phone()]))->assertStatus(202);

    expect(PhoneChangeRequest::query()->where('user_id', $this->user->id)->where('status', '<>', 'completed')->count())->toBe(0);
});

it('is not there without the mark: a staff lock, or an unlocked account locked again, opens nothing', function (string $case): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    if ($case === 'staff lock') {
        MoveFixtures::moved($this->user, FlowsFixtures::phone());
    } else {
        MoveFixtures::wrongMove($this->user);
        app(UnlockAccount::class)->handle($admin, $this->user->id, 'The holder of N proved to be the owner');
    }
    app(LockAccount::class)->handle($admin, $this->user->id, 'Reported a stolen phone');

    MoveFixtures::wayBack($this->user, $this->old);

    expect(wayBackOpen($this->user))->toBe([]);
})->with(['staff lock', 'unlocked and locked again']);

it('answers every kind of old number alike, with as many queries', function (): void {
    Queue::fake([OpenSupportNumberMoveJob::class]);
    $moved = function (string $name): array {
        [$user] = PeopleFixtures::patient($name);
        $old = (string) $user->phone_enc;

        return [$user, $old];
    };
    [$normal, $normalNumber] = $moved('Normal Match');
    MoveFixtures::wrongMove($this->user);
    [$staffLocked, $lockedNumber] = $moved('Staff Locked');
    MoveFixtures::moved($staffLocked, FlowsFixtures::phone());
    app(LockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $staffLocked->id, 'Reported a stolen phone');
    [$erased, $erasedNumber] = $moved('Erased Person');
    MoveFixtures::moved($erased, FlowsFixtures::phone());
    DB::table('persons')->where('user_id', $erased->id)->update(['user_id' => null]);
    DB::update("UPDATE users SET status = 'erased', phone_enc = NULL, phone_hash = NULL, email = NULL, pin_hash = NULL, erased_at = now() WHERE id = ?", [$erased->id]);

    $nobody = FlowsFixtures::phone();
    $seen = [];
    $queries = [];
    // [typed, proven]: the proven number is the typed one wherever a way back could be.
    foreach ([
        'nobody' => [$nobody, $nobody], 'normal match' => [$normalNumber, FlowsFixtures::phone()], 'way back' => [$this->old, $this->old],
        'staff lock' => [$lockedNumber, $lockedNumber], 'erased' => [$erasedNumber, $erasedNumber],
    ] as $case => [$typed, $proven]) {
        $this->clock->advance('2 minutes');
        $ticket = MoveFixtures::ticket($proven);
        $form = MoveFixtures::form($this->user, ['old_phone' => $typed]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $seen[$case] = serialize(MoveFixtures::seen(MoveFixtures::submit('api', $ticket, $form)->assertStatus(202)));
        $queries[$case] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    expect(array_unique($seen))->toHaveCount(1, (string) json_encode($seen))
        ->and(array_unique($queries))->toHaveCount(1, (string) json_encode($queries));
});

it('gives the thief no place on a frozen account: his own request opens neither before nor after the way back', function (): void {
    MoveFixtures::wrongMove($this->user);
    $thief = function (): void {
        $this->clock->advance('2 minutes');
        MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($this->user))->assertStatus(202);
    };

    $thief();
    expect(wayBackOpen($this->user))->toBe([]);
    MoveFixtures::wayBack($this->user, $this->old);
    $thief();

    [$request] = wayBackOpen($this->user);
    expect(wayBackOpen($this->user))->toHaveCount(1)
        ->and($request->returns)->toBeTrue()
        ->and($request->other_claims)->toBe(0);
});

it('takes a second try as a photo more, not as a second request', function (): void {
    MoveFixtures::wrongMove($this->user);
    MoveFixtures::wayBack($this->user, $this->old);
    $this->clock->advance('2 minutes');
    MoveFixtures::wayBack($this->user, $this->old);

    [$request] = wayBackOpen($this->user);
    expect($request->tries)->toBe(2)
        ->and(PhoneChangeEvidence::query()->where('request_id', $request->id)->count())->toBe(2);
});

it('is not stopped by an objection: once it goes back to be checked with both sides heard, later ones change nothing', function (bool $checked): void {
    MoveFixtures::wrongMove($this->user);
    MoveFixtures::wayBack($this->user, $this->old);
    [$request] = wayBackOpen($this->user);
    if ($checked) {
        MoveFixtures::check($this->checker, $request->id);
    }
    $link = wayBackLink($this->user);
    expect(wayBackState('get', $link))->toBe('confirm');

    expect(wayBackState('post', $link))->toBe('noted');

    $first = $request->refresh()->objected_at;
    expect($request->status)->toBe('pending')
        ->and($first?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->new_phone_enc)->toBe($this->old)
        ->and([$request->checked_by, $request->checked_at, $request->check_note, $request->old_number_answer])->toBe([null, null, null, null])
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_return_objected'))->toBe(1)
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_move_objected'))->toBe(0)
        ->and(AccessFixtures::audits('phone_move.both_claim'))->toHaveCount(1);

    // Checked again, with both sides heard: the thief presses once more and stops nothing.
    MoveFixtures::check($this->checker, $request->id);
    $this->clock->advance('10 minutes');
    expect(wayBackState('get', $link))->toBe('noted')
        ->and(wayBackState('post', $link))->toBe('noted')
        ->and($request->refresh()->status)->toBe('verified')
        ->and($request->objected_at?->equalTo($first))->toBeTrue()
        ->and(AccessFixtures::notices($this->checker, 'accounts.phone_return_objected'))->toBe(1)
        ->and(AccessFixtures::audits('phone_move.both_claim'))->toHaveCount(1);
})->with(['waiting' => [false], 'checked' => [true]]);

it('is not ended by the link of the number in between, and is ended when the mark moves to an earlier number', function (): void {
    $between = FlowsFixtures::phone();
    MoveFixtures::moved($this->user, $between, ago: '3 hours');
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), 'old_and_new_codes', '1 hour');
    $hash = fn (string $phone): string => BlindIndex::of(BlindIndex::PHONE, $phone);

    // The number in between is marked first and asks; then the owner's own link comes.
    MoveFixtures::freeze($this->user, $hash($between));
    MoveFixtures::wayBack($this->user, $between);
    [$middle] = wayBackOpen($this->user);
    MoveFixtures::freeze($this->user, $hash($this->old));
    expect($middle->refresh()->status)->toBe('rejected');

    MoveFixtures::wayBack($this->user, $this->old);
    MoveFixtures::freeze($this->user, $hash($between));
    expect(wayBackOpen($this->user))->toHaveCount(1)
        ->and(wayBackOpen($this->user)[0]->returns)->toBeTrue();
});

it('leaves the place to an honest request once an admin has unlocked the account', function (): void {
    MoveFixtures::wrongMove($this->user);
    MoveFixtures::wayBack($this->user, $this->old);
    [$dead] = wayBackOpen($this->user);
    app(UnlockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $this->user->id, 'The holder of N proved to be the owner');
    // Nobody can be told "noted" about a request that has no mark behind it: from now on the link stops it.
    expect(wayBackState('get', wayBackLink($this->user)))->toBe('confirm');

    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($this->user))->assertStatus(202);

    expect($dead->refresh()->status)->toBe('rejected')
        ->and(wayBackOpen($this->user))->toHaveCount(1)
        ->and(wayBackOpen($this->user)[0]->returns)->toBeFalse();
});

// The page of the link promises what the press does: a way back is not stopped by it, every other request is.
it('tells the holder of the link that it is a way back, before the press and after it', function (): void {
    MoveFixtures::wrongMove($this->user);
    MoveFixtures::wayBack($this->user, $this->old);
    $link = wayBackLink($this->user);

    expect(wayBackSays('get', $link))->toBe(['confirm', true])
        ->and(wayBackSays('post', $link))->toBe(['noted', true])
        ->and(wayBackSays('get', $link))->toBe(['noted', true]);
});

it('says no way back once the mark is gone: then the press stops the request', function (): void {
    MoveFixtures::wrongMove($this->user);
    MoveFixtures::wayBack($this->user, $this->old);
    $link = wayBackLink($this->user);
    app(UnlockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $this->user->id, 'The holder of N proved to be the owner');

    expect(wayBackSays('get', $link))->toBe(['confirm', false])
        ->and(wayBackSays('post', $link))->toBe(['done', false])
        ->and(wayBackSays('get', $link))->toBe(['done', false]);
});

it('says after the approval that the account went back: no later text can lock it', function (): void {
    MoveFixtures::wrongMove($this->user);
    $request = wayBackChecked($this->user, $this->old, $this->checker);
    $link = wayBackLink($this->user);
    expect(wayBackApprove($request, AccessFixtures::staff(['ADM'], 'Admin One')))->toBeNull();

    expect(wayBackSays('get', $link))->toBe(['moved', true])
        ->and(wayBackSays('post', $link))->toBe(['moved', true]);
    $this->clock->advance('14 days');
    expect(wayBackSays('get', $link))->toBe(['invalid', false]);
});

/** The way back of $user, checked by $checker and old enough to be approved. */
function wayBackChecked(User $user, string $old, User $checker, string $answer = 'knows'): PhoneChangeRequest
{
    MoveFixtures::wayBack($user, $old);
    [$request] = wayBackOpen($user);
    MoveFixtures::age($request->id, 72);
    MoveFixtures::check($checker, $request->id, 'Both numbers called', 'Checked', $answer);

    return $request->refresh();
}

/** What an approval of $request by $by answers: a problem code, or null when it passed. */
function wayBackApprove(PhoneChangeRequest $request, User $by): ?string
{
    AccessFixtures::signIn($by);

    return AccessFixtures::problem(fn () => MoveFixtures::approve($by, $request->id, 'The owner showed the paper'));
}

/** @return array<string, mixed> the props of the staff page of $request for $viewer, held to the contract */
function wayBackPage(PhoneChangeRequest $request, User $viewer): array
{
    AccessFixtures::signIn($viewer);
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/phone-moves/'.$request->id)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/phone-move', $props))->toBe([]);

    return $props;
}

it('gives the number back, opens the account with a new PIN to choose, and ends everything the thief had', function (string $method): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    MoveFixtures::wrongMove($this->user, $method);
    $thief = (string) $this->user->phone_enc;
    $request = wayBackChecked($this->user, $this->old, $this->checker);
    // A session, a link and a ticket that outlived everything before: none may outlive this.
    [, $deviceId] = FlowsFixtures::appToken($this->user);
    app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, BlindIndex::of(BlindIndex::PHONE, $thief), 'patient', $this->user->id);

    expect(wayBackApprove($request, $admin))->toBeNull();

    $user = $this->user->refresh();
    expect($user->phone_enc)->toBe($this->old)
        ->and($user->status)->toBe('active')
        ->and($user->frozen_phone_hash)->toBeNull()
        ->and($user->pin_reset_required)->toBeTrue()
        ->and($request->refresh()->status)->toBe('completed')
        ->and($request->approved_by)->toBe($admin->id)
        ->and(FlowsFixtures::tokens($deviceId))->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')->count())->toBe(0)
        ->and(AccessFixtures::texts($this->old, 'accounts.phone_move_decided'))->toHaveCount(1)
        ->and(AccessFixtures::texts($thief, 'accounts.phone_move_old_number'))->toBe([])
        ->and(collect(AccessFixtures::audits('account.unlocked'))->sole()->subject_id)->toBe($user->id)
        ->and(collect(AccessFixtures::audits('phone_move.completed'))->sole()->reason)->toBe('The owner showed the paper');
    [$text] = AccessFixtures::texts($thief, 'accounts.phone_return_old_number');
    expect($text)->not->toContain('http')->and($text)->not->toMatch('/[0-9]/');
    FlowsFixtures::apiSignIn($user)->assertOk()->assertJsonPath('gate', 'pin_reset_required')->assertJsonMissingPath('token');
})->with(['after a support move' => ['support_check'], 'after a move with both codes' => ['old_and_new_codes']]);

it('shows staff the wrong move beside the way back, in neutral facts', function (): void {
    $viewer = AccessFixtures::staff(['ADM'], 'Admin One');
    // The honest move away from a stolen phone looks the same from here: whoever holds X now pressed the link.
    $first = MoveFixtures::wrongMove($this->user, ago: '2 hours');
    $photo = PhoneChangeEvidence::factory()->create(['request_id' => $first->id]);
    MoveFixtures::wayBack($this->user, $this->old);
    [$request] = wayBackOpen($this->user);

    $move = wayBackPage($request, $viewer)['move'];

    expect($move['returns'])->toBeTrue()
        ->and($move['firstMove']['leftBy'])->toBe('support')
        ->and($move['firstMove']['leftAt'])->toBe($first->completed_at?->setTimezone('Asia/Dhaka')->toIso8601String())
        ->and($move['firstMove']['lockedBy'])->toBe('link')
        ->and($move['firstMove']['lockedAt'])->toBe($this->clock->now()->setTimezone('Asia/Dhaka')->toIso8601String())
        ->and($move['firstMove']['checkedByName'])->toBe('First Checker')
        ->and($move['firstMove']['approvedByName'])->toBe('First Approver')
        ->and($move['firstMove']['checkNote'])->toBe('The first call')
        ->and($move['firstMove']['viewerChecked'])->toBeFalse()
        ->and(array_column($move['firstMove']['evidence'], 'evidenceId'))->toBe([$photo->id])
        ->and($move['evidence'])->toHaveCount(1)
        ->and($move['evidence'][0]['evidenceId'])->not->toBe($photo->id);
    // N heard it, and says that the account is theirs.
    wayBackState('post', wayBackLink($this->user));
    expect(wayBackPage($request, $viewer)['move']['objectedAt'])->not->toBeNull();

    // Any other move has no first move to show.
    [$other] = PeopleFixtures::patient('Karima Khatun');
    $plain = wayBackPage(MoveFixtures::request($other), $viewer)['move'];
    expect($plain['returns'])->toBeFalse()->and($plain['firstMove'])->toBeNull();
});

it('can still be approved after an objection, once both sides were heard again', function (): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    MoveFixtures::wrongMove($this->user);
    $request = wayBackChecked($this->user, $this->old, $this->checker);
    wayBackState('post', wayBackLink($this->user));
    expect(wayBackApprove($request, $admin))->toBe('phone_move_changed');

    MoveFixtures::check($this->checker, $request->id, 'Both called again', 'Checked', 'does_not_know');

    expect($request->refresh()->old_number_answer)->toBe('does_not_know')
        ->and(wayBackApprove($request, $admin))->toBeNull()
        ->and($this->user->refresh()->phone_enc)->toBe($this->old);
});

it('is over once an admin has unlocked the account: the open request is refused with 409 and writes nothing', function (): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    MoveFixtures::wrongMove($this->user);
    $now = (string) $this->user->phone_enc;
    $request = wayBackChecked($this->user, $this->old, $this->checker);
    app(UnlockAccount::class)->handle($admin, $this->user->id, 'The holder of N proved to be the owner');

    expect(wayBackApprove($request, $admin))->toBe('phone_move_account_changed')
        ->and($request->refresh()->status)->toBe('verified')
        ->and($this->user->refresh()->phone_enc)->toBe($now);
});

it('approves no other move while the account is marked', function (): void {
    $approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    $request = MoveFixtures::request($this->user);
    MoveFixtures::check($this->checker, $request->id);
    // Marked in the same moment, so that the freeze did not see this request.
    DB::update("UPDATE users SET status = 'locked', frozen_phone_hash = phone_hash WHERE id = ?", [$this->user->id]);

    expect(wayBackApprove($request, $approver))->toBe('phone_move_account_changed');
});

it('is decided by two people who had no part in the wrong move, one of whom may lift a lock, after the wait', function (): void {
    $first = MoveFixtures::wrongMove($this->user);
    $firstChecker = User::query()->findOrFail($first->checked_by);
    $approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    MoveFixtures::wayBack($this->user, $this->old);
    [$request] = wayBackOpen($this->user);

    // The checker of the wrong move, at both steps.
    expect(AccessFixtures::problem(fn () => MoveFixtures::check($firstChecker, $request->id)))->toBe('phone_move_first_checker')
        ->and($request->refresh()->status)->toBe('pending')
        ->and(wayBackPage($request, $firstChecker)['actions']['check'])->toBeNull()
        ->and(wayBackPage($request, $firstChecker)['move']['firstMove']['viewerChecked'])->toBeTrue()
        ->and(wayBackPage($request, $approver)['actions']['check'])->not->toBeNull();
    MoveFixtures::check($this->checker, $request->id);
    expect(wayBackApprove($request, $firstChecker))->toBe('phone_move_first_checker');

    // The wait of the warning to N: one minute early, then on time.
    $this->clock->advance('23 hours 59 minutes');
    expect(wayBackApprove($request, $admin))->toBe('phone_move_too_early')
        ->and(wayBackPage($request, $admin)['actions']['approve'])->toBeNull();
    $this->clock->advance('1 minute');
    expect(wayBackApprove($request, $approver))->toBe('phone_move_needs_unlock')
        ->and(wayBackPage($request, $approver)['actions']['approve'])->toBeNull()
        ->and(wayBackPage($request, $admin)['actions']['approve'])->not->toBeNull()
        ->and($this->user->refresh()->status)->toBe('locked')
        ->and(wayBackApprove($request, $admin))->toBeNull();
});

it('lets the owner choose a new PIN though the thief has used up the resets of the week', function (): void {
    MoveFixtures::wrongMove($this->user);
    $limit = app(SettingsService::class)->int('pin.resets_per_7_days');
    foreach (range(1, $limit) as $n) {
        DB::table('auth_events')->insert(['user_id' => $this->user->id, 'event' => 'pin_reset', 'factor' => 'pin', 'occurred_at' => $this->clock->now()->subMinutes($n)->format('Y-m-d H:i:s.uP')]);
    }
    $reset = fn (string $pin): ?string => AccessFixtures::problem(fn () => app(ResetPin::class)->handle($this->user->refresh(), $pin, $pin));
    expect($reset('482913'))->toBe('pin_resets_exhausted');

    $request = wayBackChecked($this->user, $this->old, $this->checker);
    expect(wayBackApprove($request, AccessFixtures::staff(['ADM'], 'Admin One')))->toBeNull();
    $this->clock->advance('1 minute');

    expect($reset('482913'))->toBeNull()
        ->and($this->user->refresh()->pin_reset_required)->toBeFalse();
    // The count begins again from there: it is not switched off.
    foreach (range(2, $limit) as $n) {
        $this->clock->advance('1 minute');
        expect($reset('48291'.$n))->toBeNull();
    }
    $this->clock->advance('1 minute');
    expect($reset('593824'))->toBe('pin_resets_exhausted');
});

it('ends what was given away since the wrong move, and leaves what stood before it', function (): void {
    [$caregiver] = PeopleFixtures::patient('Old Caregiver');
    [$other] = PeopleFixtures::patient('New Caregiver');
    $person = Person::query()->where('user_id', $this->user->id)->sole();
    $before = $this->clock->now()->subDays(2);
    $since = $this->clock->now()->subMinutes(30);
    $made = function (User $to, CarbonImmutable $at) use ($person): array {
        $by = ['person_id' => $person->id, 'created_at' => $at];
        $link = CaregiverLink::factory()->active()->create($by + ['caregiver_user_id' => $to->id, 'invited_by' => $this->user->id]);
        $grant = ['grantee_id' => $to->id, 'granted_by' => $this->user->id] + $by;

        return [
            $link,
            AccessGrant::factory()->create($grant + ['source' => 'caregiver_link', 'caregiver_link_id' => $link->id]),
            AccessGrant::factory()->create($grant + ['scope' => 'prescriptions']),
            ExportJob::factory()->create(['requested_by' => $this->user->id, 'status' => 'ready'] + $by),
        ];
    };
    $old = $made($caregiver, $before);
    $new = $made($other, $since);
    // A scope the thief added to the older link, an export already fetched, and one that still waits with its request.
    $added = AccessGrant::factory()->create(['person_id' => $person->id, 'grantee_id' => $caregiver->id, 'granted_by' => $this->user->id, 'source' => 'caregiver_link',
        'caregiver_link_id' => $old[0]->id, 'scope' => 'vault_all', 'created_at' => $since]);
    $fetched = ExportJob::factory()->downloaded()->create(['requested_by' => $this->user->id, 'person_id' => $person->id, 'created_at' => $since]);
    $queued = ExportJob::factory()->create(['requested_by' => $this->user->id, 'person_id' => $person->id, 'created_at' => $since]);
    $asked = DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $this->user->id, 'type' => 'export', 'status' => 'in_progress', 'export_job_id' => $queued->id]);
    PeopleFixtures::sync(Person::query()->where('user_id', $other->id)->sole());

    MoveFixtures::wrongMove($this->user);
    $invitation = AccountInvitation::factory()->create(['invited_by' => $this->user->id]);
    $request = wayBackChecked($this->user, $this->old, $this->checker);
    expect(wayBackApprove($request, AccessFixtures::staff(['ADM'], 'Admin One')))->toBeNull();

    expect($new[0]->refresh()->status)->toBe('revoked')
        ->and($new[1]->refresh()->revoked_at)->not->toBeNull()
        ->and($new[2]->refresh()->revoked_at)->not->toBeNull()
        ->and($new[3]->refresh()->status)->toBe('expired')
        ->and($added->refresh()->revoked_at)->not->toBeNull()
        ->and($queued->refresh()->status)->toBe('expired')
        ->and($asked->refresh()->status)->toBe('cancelled')
        ->and($invitation->refresh()->status)->toBe('cancelled')
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $other->id)
            ->where('roles.code', 'CG')->whereNull('user_roles.revoked_at')->count())->toBe(0)
        // From before the move, or already in the thief's hands: as they were.
        ->and($old[0]->refresh()->status)->toBe('active')
        ->and($old[1]->refresh()->revoked_at)->toBeNull()
        ->and($old[2]->refresh()->revoked_at)->toBeNull()
        ->and($old[3]->refresh()->status)->toBe('ready')
        ->and($fetched->refresh()->status)->toBe('ready');
    foreach (['caregiver_link.ended' => 1, 'access_grant.revoked' => 3, 'export.ended' => 2, 'data_request.cancelled' => 1] as $action => $count) {
        $rows = AccessFixtures::audits($action);
        expect($rows)->toHaveCount($count, $action)
            ->and(array_unique(array_column($rows, 'reason')))->toBe(['number_returned'], $action);
    }
});

it('cannot take a number that somebody else has meanwhile, and writes nothing then', function (): void {
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    MoveFixtures::wrongMove($this->user);
    $now = (string) $this->user->phone_enc;
    $request = wayBackChecked($this->user, $this->old, $this->checker);

    // Inside the reuse block nobody signs up on it.
    $this->clock->advance('2 minutes');
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $this->old])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => $this->old, 'code' => FlowsFixtures::code($this->old)])
        ->assertStatus(409)->assertJsonPath('code', 'number_reuse_blocked');

    User::factory()->create(['phone_enc' => $this->old, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $this->old), 'account_kind' => 'patient']);
    expect(wayBackApprove($request, $admin))->toBe('phone_move_unavailable')
        ->and($request->refresh()->status)->toBe('verified')
        ->and($this->user->refresh()->phone_enc)->toBe($now)
        ->and($this->user->status)->toBe('locked')
        ->and($this->user->frozen_phone_hash)->not->toBeNull();
});

it('keeps the photos of the wrong move while its number may come back, and no longer', function (): void {
    $first = MoveFixtures::wrongMove($this->user);
    $file = app(FileStore::class)->storeGenerated(ObjectPath::identityEvidence((string) Str::uuid7()), CmsFixtures::jpeg(20, 20), 'image/jpeg');
    $photo = PhoneChangeEvidence::factory()->create(['request_id' => $first->id, 'file_id' => $file->id]);
    DB::update("UPDATE phone_change_requests SET completed_at = completed_at - interval '60 days' WHERE id = ?", [$first->id]);
    $purge = fn () => app()->call([new PurgePhoneMoveEvidenceJob, 'handle']);

    $purge();
    expect(PhoneChangeEvidence::query()->whereKey($photo->id)->exists())->toBeTrue();

    app(UnlockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $this->user->id, 'The holder of N proved to be the owner');
    $purge();
    expect(PhoneChangeEvidence::query()->whereKey($photo->id)->exists())->toBeFalse();
});
