<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Models\User;
use App\Modules\Accounts\Jobs\OpenSupportNumberMoveJob;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\UnlockAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Review RW8D2, H-1 (plan-WP-08 decision 37, the way back, points 2 to 4): the holder of the number an account was moved away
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
    $page = json_decode((string) json_encode(test()->{$verb}($link)->assertOk()->viewData('page')), true);
    $props = array_intersect_key($page['props'], array_flip(['state', 'actions']));
    expect(AccountsPagesContract::mismatches('website/number-move-object', $props))->toBe([])
        ->and($props['actions']['confirm'] !== null)->toBe($props['state'] === 'confirm');

    return $props['state'];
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
