<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\DataRights\ErasureRun;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\Support\LockForReturn;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\TombstoneLogin;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, H-1 (plan-WP-08 decision 37, the way back, point 1): the mark on an account that was locked for a number it
 * left. It is what the way back is asked with, so every way it is set, kept and cleared is written here.
 */

const RETURN_MARK_REASON = 'The owner is on the phone with the old number';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user] = PeopleFixtures::patient();
    $this->old = (string) $this->user->phone_enc;
});

/** The number the account is marked with, or null: compared as hex, so a failure can be read. */
function returnMark(User $user): ?string
{
    $hex = DB::scalar("SELECT encode(frozen_phone_hash, 'hex') FROM users WHERE id = ?", [$user->id]);

    return is_string($hex) ? $hex : null;
}

function returnMarkOf(string $phone): string
{
    return bin2hex(BlindIndex::of(BlindIndex::PHONE, $phone));
}

/** @return array<string, mixed> the account of the AD-09 page after a search for $phone, held to the contract */
function returnMarkPage(string $phone): array
{
    $found = test()->withHeaders(SettingsFixtures::inertia('http://localhost/admin/accounts'))
        ->post('/admin/accounts/search', ['phone' => $phone, 'reason' => RETURN_MARK_REASON])->assertStatus(303);
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get((string) parse_url((string) $found->headers->get('Location'), PHP_URL_PATH))->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['searched', 'account', 'actions']));
    expect(AdminPagesContract::mismatches('admin/accounts/lookup', $props))->toBe([]);

    return $props['account'];
}

/** The words the next page shows after a POST. */
function returnMarkToast(string $url, string $reason = RETURN_MARK_REASON): string
{
    test()->withHeaders(SettingsFixtures::inertia('http://localhost/admin/accounts'))->post($url, ['reason' => $reason])->assertStatus(303);
    test()->flushHeaders();

    return (string) session('inertia.flash_data.toast.message');
}

it('marks the account with the number the link was sent to, after a move of either kind', function (string $method): void {
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), $method);

    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));

    expect($this->user->status)->toBe('locked')
        ->and(returnMark($this->user))->toBe(returnMarkOf($this->old))
        ->and(DB::table('auth_events')->where('user_id', $this->user->id)->where('event', 'frozen_by_link')->count())->toBe(1);
})->with(['support' => ['support_check'], 'both codes' => ['old_and_new_codes']]);

it('keeps the number of the earlier move when two such links are pressed, in either order', function (bool $earlierFirst): void {
    $between = FlowsFixtures::phone();
    MoveFixtures::moved($this->user, $between, ago: '3 hours');
    MoveFixtures::moved($this->user, FlowsFixtures::phone(), 'old_and_new_codes', '1 hour');
    $numbers = $earlierFirst ? [$this->old, $between] : [$between, $this->old];

    foreach ($numbers as $number) {
        MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $number));
    }

    expect(returnMark($this->user))->toBe(returnMarkOf($this->old));
})->with(['the earlier link first' => [true], 'the later link first' => [false]]);

it('sets no mark for a number the account has now, for one it never left, and for an account that is no patient', function (): void {
    MoveFixtures::freeze($this->user, (string) $this->user->phone_hash);
    expect($this->user->status)->toBe('locked')->and(returnMark($this->user))->toBeNull();

    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, FlowsFixtures::phone()));
    expect(returnMark($this->user))->toBeNull();

    $doctor = AccessFixtures::staff(['OPS'], 'Office Person');
    $left = (string) $doctor->phone_hash;
    MoveFixtures::moved($doctor, FlowsFixtures::phone(), 'old_and_new_codes');
    $link = app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, $left, 'staff', $doctor->id)->ticket;
    app(FreezeFromLink::class)->handle($link);
    expect($doctor->refresh()->status)->toBe('locked')->and(returnMark($doctor))->toBeNull();
});

it('never marks by a plain staff lock, and a staff lock on a marked account leaves the mark', function (): void {
    $staff = AccessFixtures::actor(['OPS']);
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    app(LockAccount::class)->handle($staff, $this->user->id, RETURN_MARK_REASON);
    expect(returnMark($this->user))->toBeNull();

    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));
    app(LockAccount::class)->handle($staff, $this->user->id, RETURN_MARK_REASON);
    expect(returnMark($this->user))->toBe(returnMarkOf($this->old));
});

it('clears the mark with the unlock and asks for a new PIN; a plain lock asks for none', function (): void {
    $admin = AccessFixtures::actor(['ADM']);
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));

    app(UnlockAccount::class)->handle($admin, $this->user->id, RETURN_MARK_REASON);
    expect($this->user->refresh()->status)->toBe('active')
        ->and($this->user->pin_reset_required)->toBeTrue()
        ->and(returnMark($this->user))->toBeNull();

    [$other] = PeopleFixtures::patient('Karima Khatun');
    app(LockAccount::class)->handle($admin, $other->id, RETURN_MARK_REASON);
    app(UnlockAccount::class)->handle($admin, $other->id, RETURN_MARK_REASON);
    expect($other->refresh()->status)->toBe('active')->and($other->pin_reset_required)->toBeFalse();
});

it('clears the mark with an erasure of the login', function (): void {
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));
    $person = (string) DB::table('persons')->where('user_id', $this->user->id)->value('id');

    app(TombstoneLogin::class)->handle($this->user, new ErasureRun('data_rights', 'data_rights.deletion_request', 'at once', (string) Str::uuid7(), $person));

    expect($this->user->refresh()->status)->toBe('erased')->and(returnMark($this->user))->toBeNull();
});

it('lets an admin lock an account they found by a number it left, with the mark, and only then', function (): void {
    AccessFixtures::actor(['ADM']);
    $new = FlowsFixtures::phone();
    MoveFixtures::moved($this->user, $new, ago: '4 days');
    $open = PhoneChangeRequest::factory()->support()->create(['user_id' => $this->user->id, 'old_phone_hash' => $this->user->phone_hash]);

    // By the number it has now the page offers a plain lock only.
    expect(returnMarkPage($new)['actions']['lockForReturn'])->toBeNull();
    $page = returnMarkPage($this->old);
    expect($page['lock'])->toBeNull()->and($page['actions']['lockForReturn'])->toEndWith('/lock-for-return');

    expect(returnMarkToast($page['actions']['lockForReturn']))->toBe(Words::get('accounts.admin.toast.locked_for_return'))
        ->and($this->user->refresh()->status)->toBe('locked')
        ->and(returnMark($this->user))->toBe(returnMarkOf($this->old))
        // A move that waited is over: while the mark stands only the way back may open.
        ->and($open->refresh()->status)->toBe('rejected')
        ->and(collect(AccessFixtures::audits('account.locked'))->sole()->reason)->toBe(RETURN_MARK_REASON);

    $after = returnMarkPage($this->old);
    expect($after['lock'])->toBe(['for' => 'left_number', 'by' => 'admin', 'at' => $this->clock->now()->setTimezone('Asia/Dhaka')->toIso8601String()])
        ->and($after['actions']['lockForReturn'])->toBeNull();
});

it('marks an account that staff locked before, too', function (): void {
    $admin = AccessFixtures::actor(['ADM']);
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    app(LockAccount::class)->handle($admin, $this->user->id, RETURN_MARK_REASON);
    $page = returnMarkPage($this->old);
    expect($page['lock'])->toBe(['for' => 'staff', 'by' => null, 'at' => null]);

    returnMarkToast($page['actions']['lockForReturn']);

    expect(returnMark($this->user))->toBe(returnMarkOf($this->old));
});

it('refuses that lock to support staff, past the reuse block, and for a move that is not of this account', function (): void {
    $move = MoveFixtures::moved($this->user, FlowsFixtures::phone(), ago: '4 days');
    $support = AccessFixtures::actor(['OPS']);
    $page = returnMarkPage($this->old);
    expect($page['actions']['lockForReturn'])->toBeNull();
    $this->post('/admin/accounts/lookups/'.Str::random(40).'/lock-for-return', ['reason' => RETURN_MARK_REASON])->assertForbidden();

    $lock = fn (User $by, string $moveId): ?string => AccessFixtures::problem(fn () => app(LockForReturn::class)->handle($by, $this->user->id, $moveId, RETURN_MARK_REASON));
    $admin = AccessFixtures::actor(['ADM']);
    [$other] = PeopleFixtures::patient('Karima Khatun');
    $foreign = MoveFixtures::moved($other, FlowsFixtures::phone());
    expect($lock($support, $move->id))->toBe('not_found')
        ->and($lock($admin, $foreign->id))->toBe('not_found')
        ->and($lock($admin, (string) Str::uuid7()))->toBe('not_found');

    // accounts.number_reuse_block_days is 90 by default.
    DB::update("UPDATE phone_change_requests SET completed_at = completed_at - interval '90 days' WHERE id = ?", [$move->id]);
    expect($lock($admin, $move->id))->toBe('not_found')
        ->and($this->user->refresh()->status)->toBe('active');
});

it('says on AD-09 and at the unlock what the lock is', function (): void {
    AccessFixtures::actor(['ADM']);
    MoveFixtures::moved($this->user, FlowsFixtures::phone());
    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));

    $page = returnMarkPage($this->old);
    expect($page['lock']['for'])->toBe('left_number')
        ->and($page['lock']['by'])->toBe('link')
        ->and(json_encode($page))->not->toContain(returnMarkOf($this->old))
        ->and(returnMarkToast($page['actions']['unlock']))->toBe(Words::get('accounts.admin.toast.unlocked_left_number'))
        ->and(ReturnMark::lockOf($this->user->refresh()))->toBeNull();

    // Once the events of that time are pruned the page still says which lock it is.
    MoveFixtures::freeze($this->user, BlindIndex::of(BlindIndex::PHONE, $this->old));
    DB::table('auth_events')->where('user_id', $this->user->id)->delete();
    expect(ReturnMark::lockOf($this->user))->toBe(['for' => 'left_number', 'by' => null, 'at' => null]);
});
