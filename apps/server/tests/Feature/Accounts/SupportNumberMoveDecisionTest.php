<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Accounts\Support\AccountsSignInGates;
use App\Modules\Accounts\Support\MoveDecision;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Foundation\Support\PinHasher;
use App\Modules\Foundation\Support\PinResetCooloff;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

// The staff side of a support number move (plan-WP-08 decision 37): the queue, the request and its photo, the check of one
// person, the approval of another, the refusal. This is the path that hands an account to a SIM.

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** An open request of a fresh patient made by the real guest path. @return array{0: User, 1: PhoneChangeRequest, 2: string, 3: string} */
function moveOpen(?string $new = null): array
{
    [$user] = PeopleFixtures::patient();
    $user->forceFill(['locale' => 'en'])->save();
    $new ??= FlowsFixtures::phone();

    return [$user, MoveFixtures::request($user, $new), (string) $user->phone_enc, $new];
}

/** As moveOpen(), checked by the checker. @return array{0: User, 1: PhoneChangeRequest, 2: string, 3: string} */
function moveChecked(?string $new = null): array
{
    $open = moveOpen($new);
    MoveFixtures::check(test()->checker, $open[1]->id, 'Video call at noon, the face matched', 'Checked on a video call');
    $open[1]->refresh();

    return $open;
}

/** A page of the admin panel: its component and its own props (types/admin-pages.d.ts). @return array{0: string, 1: array<string, mixed>} */
function movePage(string $url): array
{
    app()->forgetScopedInstances();
    $response = test()->withHeaders(SettingsFixtures::inertia())->get($url);
    test()->flushHeaders();
    $response->assertOk();

    return [(string) $response->json('component'), array_intersect_key($response->json('props'), array_flip(['moves', 'move', 'viewerIsChecker', 'actions']))];
}

/** An Inertia form post of a staff member (step-up fresh unless told). */
function moveDecide(User $staff, PhoneChangeRequest $request, string $step, ?array $data = null, bool $stepUp = true): TestResponse
{
    AccessFixtures::signIn($staff, $stepUp);
    $data ??= MoveFixtures::approval($request, 'Both checks were done');

    return PeopleFixtures::form('post', "/admin/phone-moves/{$request->id}/{$step}", $data, "/admin/phone-moves/{$request->id}");
}

/** What the request, the account and its devices look like: equal before and after a refusal that writes nothing. */
function moveSnapshot(PhoneChangeRequest $request): array
{
    $row = array_map(fn (mixed $value): mixed => is_resource($value) ? bin2hex((string) stream_get_contents($value)) : $value,
        (array) DB::table('phone_change_requests')->where('id', $request->id)->first());

    return [
        $row,
        DB::table('users')->where('id', $request->user_id)->value('phone_enc'),
        DB::table('device_sessions')->where('user_id', $request->user_id)->whereNull('revoked_at')->count(),
        DB::table('audit_logs')->where('action', 'like', 'phone_move.%')->count(),
    ];
}

it('lists the open requests, oldest first, with both numbers masked, and no closed or code move', function (): void {
    [$first, $older] = moveOpen();
    $this->clock->advance('5 minutes');
    [, $newer] = moveChecked();
    $this->clock->advance('5 minutes');
    [, $closed] = moveOpen();
    $closed->forceFill(['status' => 'rejected', 'new_phone_enc' => null])->save();
    PhoneChangeRequest::factory()->create(['status' => 'pending']);
    AccessFixtures::signIn($this->checker);

    [$component, $page] = movePage('/admin/phone-moves');

    $rows = $page['moves']['data'];
    expect($component)->toBe('admin/accounts/phone-moves')
        ->and(AdminPagesContract::mismatches($component, $page))->toBe([])
        ->and(array_column($rows, 'requestId'))->toBe([$older->id, $newer->id])
        ->and(array_column($rows, 'status'))->toBe(['pending', 'verified'])
        ->and($rows[0]['accountName'])->toBe('Rahima Begum')
        ->and($rows[0]['nameMatched'])->toBeTrue()
        ->and(json_encode($page))->not->toContain(substr((string) $first->phone_enc, 4))
        ->and(json_encode($page))->not->toContain(substr((string) $older->new_phone_enc, 4));
});

it('shows one request with its photo and the buttons of its state, never a full number', function (): void {
    [$user, $request, $old, $new] = moveOpen();
    AccessFixtures::signIn($this->checker);

    [$component, $page] = movePage("/admin/phone-moves/{$request->id}");
    $base = config('app.url')."/admin/phone-moves/{$request->id}";
    expect($component)->toBe('admin/accounts/phone-move')
        ->and(AdminPagesContract::mismatches($component, $page))->toBe([])
        ->and($page['move']['status'])->toBe('pending')
        ->and($page['move']['evidence'])->toHaveCount(1)
        ->and($page['viewerIsChecker'])->toBeFalse()
        ->and($page['actions'])->toBe(['numbers' => $base.'/numbers', 'warn' => null, 'check' => $base.'/check', 'approve' => null, 'refuse' => $base.'/refuse', 'back' => config('app.url').'/admin/phone-moves'])
        ->and(json_encode($page))->not->toContain(substr($old, 4))
        ->and(json_encode($page))->not->toContain(substr($new, 4));

    MoveFixtures::check($this->checker, $request->id, 'Video call at noon, the face matched', 'Checked');
    [, $checked] = movePage("/admin/phone-moves/{$request->id}");
    expect($checked['viewerIsChecker'])->toBeTrue()
        ->and($checked['actions']['check'])->toBeNull()
        ->and($checked['actions']['approve'])->toBeNull()
        ->and($checked['move']['checkedByName'])->toBe('Ops Checker')
        ->and($checked['move']['checkNote'])->toBe('Video call at noon, the face matched');
    AccessFixtures::signIn($this->approver);
    [, $other] = movePage("/admin/phone-moves/{$request->id}");
    expect($other['actions']['approve'])->toBe($base.'/approve');

    $request->refresh()->forceFill(['status' => 'rejected', 'new_phone_enc' => null, 'objected_at' => $this->clock->now()])->save();
    [, $closed] = movePage("/admin/phone-moves/{$request->id}");
    expect($closed['move']['oldPhoneMasked'])->toBeNull()
        ->and($closed['move']['newPhoneMasked'])->toBeNull()
        ->and($closed['move']['objectedAt'])->not->toBeNull()
        ->and($closed['actions']['refuse'])->toBeNull()
        ->and(AdminPagesContract::mismatches($component, $closed))->toBe([]);
});

it('opens for OPS and ADM only, and finds only support requests', function (): void {
    [, $request] = moveOpen();
    $codes = PhoneChangeRequest::factory()->create(['status' => 'pending']);
    $paths = ['get' => ['', "/{$request->id}"], 'post' => ["/{$request->id}/check", "/{$request->id}/approve", "/{$request->id}/refuse", "/{$request->id}/numbers", "/{$request->id}/warn"]];
    $data = MoveFixtures::checked(['note' => 'A long enough note', 'reason' => 'A reason', 'checked_at' => '2027-01-15T12:00:00.000000+06:00']);

    foreach ($paths as $method => $urls) {
        foreach ($urls as $url) {
            $method === 'get' ? $this->get('/admin/phone-moves'.$url)->assertRedirect() : $this->post('/admin/phone-moves'.$url, $data)->assertRedirect();
        }
    }
    foreach (['CE', 'ML', 'FIN', 'APR'] as $role) {
        AccessFixtures::signIn(AccessFixtures::staff([$role], "Staff {$role}"));
        $this->getJson('/admin/phone-moves')->assertForbidden();
        $this->getJson("/admin/phone-moves/{$request->id}")->assertForbidden();
        foreach ($paths['post'] as $url) {
            $this->postJson('/admin/phone-moves'.$url, $data)->assertForbidden();
        }
    }
    [$patient] = PeopleFixtures::patient('Karima Khatun');
    PeopleFixtures::web($patient);
    expect($this->get('/admin/phone-moves')->status())->not->toBe(200);

    AccessFixtures::signIn(AccessFixtures::staff(['ADM'], 'Admin One'));
    $this->get('/admin/phone-moves')->assertOk();
    foreach ([$codes->id, '01948f2e-0000-7000-8000-000000000001', 'not-a-uuid'] as $id) {
        $this->get("/admin/phone-moves/{$id}")->assertNotFound();
        foreach (['check', 'approve', 'refuse', 'numbers', 'warn'] as $step) {
            $this->postJson("/admin/phone-moves/{$id}/{$step}", $data)->assertNotFound();
        }
    }
    expect($request->refresh()->status)->toBe('pending')->and($codes->refresh()->status)->toBe('pending');
});

it('serves the photo of the request with nosniff and no script right, and logs every view', function (): void {
    [$user, $request] = moveOpen();
    [, $other] = moveOpen();
    AccessFixtures::signIn($this->checker);
    [, $page] = movePage("/admin/phone-moves/{$request->id}");
    $url = $page['move']['evidence'][0]['url'];
    $row = PhoneChangeEvidence::query()->where('request_id', $request->id)->sole();
    $personId = DB::table('persons')->where('user_id', $user->id)->value('id');

    $photo = $this->get($url)->assertOk();
    expect($photo->headers->get('Content-Type'))->toBe('image/jpeg')
        ->and($photo->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($photo->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($photo->headers->get('Cache-Control'))->toContain('no-store')
        ->and($photo->streamedContent())->toBe(app(FileStore::class)->read(StoredFile::query()->findOrFail($row->file_id)));
    $this->get($url)->assertOk();
    $views = DB::table('access_logs')->where('subject_type', 'phone_change_evidence')->get();
    expect($views)->toHaveCount(2)
        ->and($views[0]->subject_id)->toBe($row->id)
        ->and($views[0]->person_id)->toBe($personId)
        ->and($views[0]->user_id)->toBe($this->checker->id)
        ->and($views[0]->basis)->toBe('staff_permission');

    // Without its signature, through another request, past its time, and for a role without the key.
    $this->get(strtok($url, '?'))->assertForbidden();
    $this->get(str_replace($request->id, $other->id, $url))->assertNotFound();
    $this->clock->advance('2 days');
    AccessFixtures::signIn($this->checker);
    $this->get($url)->assertForbidden();
    AccessFixtures::signIn(AccessFixtures::staff(['CE'], 'Editor One'));
    $this->get($url)->assertForbidden();
    expect(DB::table('access_logs')->where('subject_type', 'phone_change_evidence')->count())->toBe(2);
});

it('writes the check: verified, by whom, the note, the reason on the audit row, and nothing moves', function (): void {
    [$user, $request, $old] = moveOpen();

    moveDecide($this->checker, $request, 'check', MoveFixtures::checked(['note' => 'Video call at noon, the face matched', 'reason' => 'Ticket 41']))->assertStatus(303)
        ->assertRedirect(config('app.url')."/admin/phone-moves/{$request->id}");

    $request->refresh();
    $audit = AccessFixtures::audits('phone_move.checked');
    expect($request->status)->toBe('verified')
        ->and($request->checked_by)->toBe($this->checker->id)
        ->and($request->check_note)->toBe('Video call at noon, the face matched')
        ->and($request->face_matched)->toBeTrue()
        ->and($request->old_number_answer)->toBe('knows')
        ->and($request->approved_by)->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe('Ticket 41')
        ->and($user->refresh()->phone_enc)->toBe($old);
});

it('needs a note and a reason for the check, and a reason for the approval and the refusal', function (): void {
    [, $request] = moveOpen();
    $before = moveSnapshot($request);

    moveDecide($this->checker, $request, 'check', ['note' => 'short', 'reason' => ''])->assertRedirect();
    expect(array_keys(PeopleFixtures::errors(moveDecide($this->checker, $request, 'check', []))))->toEqualCanonicalizing(['note', 'reason', 'face_matched', 'old_number_answer']);
    moveDecide($this->checker, $request, 'refuse', []);
    moveDecide($this->approver, $request, 'approve', []);

    expect(moveSnapshot($request))->toEqual($before);
});

it('moves the account when a second person approves: the number, the sessions, the notices, the request', function (string $role): void {
    [$user, $request, $old, $new] = moveChecked();
    FlowsFixtures::appToken($user);
    FlowsFixtures::trustedDevice($user);
    [$stranger] = PeopleFixtures::patient('Karima Khatun');
    FlowsFixtures::appToken($stranger);
    $approver = $role === 'OPS' ? $this->approver : AccessFixtures::staff([$role], 'Admin One');

    moveDecide($approver, $request, 'approve', MoveFixtures::approval($request, 'Second look, all in order'))->assertStatus(303);

    $user->refresh();
    $request->refresh();
    expect($user->phone_enc)->toBe($new)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, $new))
        ->and($user->status)->toBe('active')
        ->and($request->status)->toBe('completed')
        ->and($request->approved_by)->toBe($approver->id)
        ->and($request->checked_by)->toBe($this->checker->id)
        ->and($request->approved_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->completed_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->new_phone_enc)->toBeNull()
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNotNull('trust_token_hash')->count())->toBe(0)
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('auth_tickets')->where('user_id', $user->id)->whereNull('consumed_at')->pluck('kind')->all())->toBe(['freeze'])
        // Nobody else is signed out.
        ->and(DB::table('device_sessions')->where('user_id', $stranger->id)->whereNull('revoked_at')->count())->toBe(1)
        ->and(DB::table('auth_events')->where('user_id', $user->id)->where('event', 'phone_changed')->count())->toBe(1)
        ->and(AccessFixtures::audits('phone_move.completed')[0]->reason)->toBe('Second look, all in order');

    $toNew = AccessFixtures::texts($new, 'accounts.phone_move_decided');
    $toOld = AccessFixtures::texts($old, 'accounts.phone_move_old_number');
    expect($toNew)->toHaveCount(1)
        ->and($toOld)->toHaveCount(1)
        ->and(AccessFixtures::notices($user, 'accounts.phone_move_decided'))->toBe(1)
        ->and($toNew[0].$toOld[0])->not->toContain('Rahima')
        ->and($toNew[0].$toOld[0])->not->toContain('Ops ')
        ->and($toOld[0])->not->toContain(substr($new, -4))
        ->and($toNew[0])->not->toContain(substr($old, -4));
})->with(['OPS', 'ADM']);

it('holds the old number back from a new account, as after a move with both codes, and lets the owner in with a new PIN only (RW8D2, M-5)', function (string $locale, string $words): void {
    [$user, $request, $old, $new] = moveChecked();
    $user->forceFill(['locale' => $locale])->save();
    moveDecide($this->approver, $request, 'approve')->assertStatus(303);

    expect(AccessFixtures::texts($new, 'accounts.phone_move_decided')[0])->toEndWith($words);
    expect(app(AccountsSignInGates::class)->mayRegister(BlindIndex::of(BlindIndex::PHONE, $old)))->toBeFalse();
    app('auth')->forgetGuards();
    $this->flushSession();
    // One who knows the old PIN does not get in with it, so the cool-off of a reset runs for everybody.
    expect($user->refresh()->pin_reset_required)->toBeTrue();
    FlowsFixtures::apiSignIn($user)->assertOk()->assertJsonPath('gate', 'pin_reset_required')->assertJsonMissingPath('token');
    $this->clock->advance('2 minutes');
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $new, 'app' => 'patient', 'purpose' => 'pin_reset'])->assertStatus(202);
    $ticket = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $new, 'code' => (string) FlowsFixtures::code($new), 'purpose' => 'pin_reset'])->assertOk()->json('ticket');
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $ticket, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertSuccessful();
    $this->clock->advance('2 minutes');
    app('auth')->forgetGuards();
    FlowsFixtures::webSignIn($user->refresh(), 'app', '739164')->assertRedirect('/app');
    expect(app(PinResetCooloff::class)->active($user->refresh()))->toBeTrue();
})->with([
    'en' => ['en', 'your account now uses this number. Sign in with this number and choose a new PIN.'],
    'bn' => ['bn', 'আপনার অ্যাকাউন্ট এখন এই নম্বরে। এই নম্বর দিয়ে সাইন ইন করে নতুন পিন দিন।'],
]);

it('never lets one person do both steps', function (): void {
    [, $request] = moveChecked();
    $before = moveSnapshot($request);

    $answer = moveDecide($this->checker, $request, 'approve');

    expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.phone_move_same_person')])
        ->and(moveSnapshot($request))->toEqual($before);
    AccessFixtures::signIn($this->checker);
    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'Again'))->assertStatus(403)->assertJsonPath('code', 'phone_move_same_person');
});

it('asks a fresh step-up for the approval, at the route and in the Action', function (): void {
    [, $request] = moveChecked();
    $before = moveSnapshot($request);
    AccessFixtures::signIn($this->approver, false);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))->assertStatus(403)->assertJsonPath('code', 'step_up_required');
    expect(AccessFixtures::problem(fn () => MoveFixtures::approve($this->approver, $request->id, 'All in order')))->toBe('step_up_required')
        ->and(moveSnapshot($request))->toEqual($before);
});

it('approves only a checked request, and decides nothing twice', function (): void {
    [, $request] = moveOpen();
    $before = moveSnapshot($request);
    AccessFixtures::signIn($this->approver);
    $approve = fn (): TestResponse => $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'));

    $approve()->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');
    expect(moveSnapshot($request))->toEqual($before);

    MoveFixtures::check($this->checker, $request->id, 'Video call at noon', 'Checked');
    $approve()->assertStatus(303);
    $done = moveSnapshot($request);
    $approve()->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');
    $this->postJson("/admin/phone-moves/{$request->id}/check", MoveFixtures::checked(['note' => 'A long enough note', 'reason' => 'Again']))->assertStatus(409);
    $this->postJson("/admin/phone-moves/{$request->id}/refuse", ['reason' => 'Too late'])->assertStatus(409);
    expect(moveSnapshot($request))->toEqual($done);
});

it('never approves a request the owner objected to', function (): void {
    [$user, $request, $old] = moveChecked();
    PeopleFixtures::web($user);
    PeopleFixtures::form('post', "/app/phone-moves/{$request->id}/object", [], '/app')->assertStatus(303);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');
    expect($user->refresh()->phone_enc)->toBe($old)->and($request->refresh()->status)->toBe('rejected');
});

it('refuses a checker, then an approver, whose own number is the new number (O3)', function (): void {
    $insider = AccessFixtures::staff(['OPS'], 'Ops Insider');
    [, $request] = moveOpen((string) $insider->phone_enc);
    $before = moveSnapshot($request);
    AccessFixtures::signIn($insider);
    $this->postJson("/admin/phone-moves/{$request->id}/check", MoveFixtures::checked(['note' => 'A long enough note', 'reason' => 'Checked']))
        ->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number')->assertJsonPath('title', __('accounts_errors.phone_move_own_number'));
    expect(moveSnapshot($request))->toEqual($before);

    MoveFixtures::check($this->checker, $request->id, 'Video call at noon', 'Checked');
    $checked = moveSnapshot($request);
    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number');
    expect(moveSnapshot($request))->toEqual($checked);
});

it('refuses every decision of a staff member whose own number is the old number of the account (RW8D2, L-5)', function (): void {
    [$user, $request] = moveOpen();
    // The same person is staff and patient, on one number.
    $insider = AccessFixtures::staff(['OPS'], 'Ops Insider');
    $insider->forceFill(['phone_enc' => $user->phone_enc, 'phone_hash' => $user->phone_hash])->save();
    AccessFixtures::signIn($insider);
    $url = "/admin/phone-moves/{$request->id}";

    $before = moveSnapshot($request);
    $this->postJson("{$url}/check", MoveFixtures::checked())->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number');
    $this->postJson("{$url}/refuse", ['reason' => 'I changed my mind'])->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number');
    expect(moveSnapshot($request))->toEqual($before);

    MoveFixtures::check($this->checker, $request->id);
    $checked = moveSnapshot($request);
    $this->postJson("{$url}/approve", MoveFixtures::approval($request))->assertStatus(403)->assertJsonPath('code', 'phone_move_own_number');
    expect(moveSnapshot($request))->toEqual($checked);
});

it('refuses an approver whose key was taken away or whose account was locked, read from the tables and not a cached set (O4)', function (string $how): void {
    [, $request] = moveChecked();
    AccessFixtures::signIn($this->approver);
    // The permission set of this request is already in memory.
    expect($this->approver->can('accounts.phone_move.approve'))->toBeTrue();
    $before = moveSnapshot($request);
    if ($how === 'role') {
        DB::table('user_roles')->where('user_id', $this->approver->id)->update(['revoked_at' => $this->clock->now(), 'updated_at' => $this->clock->now()]);
        expect(app(PermissionSet::class)->permissionsFor($this->approver))->toContain('accounts.phone_move.approve');
    } else {
        DB::table('users')->where('id', $this->approver->id)->update(['status' => 'locked']);
    }

    expect(fn () => MoveFixtures::approve($this->approver, $request->id, 'All in order'))->toThrow(AuthorizationException::class)
        ->and(moveSnapshot($request))->toEqual($before);
})->with(['role', 'locked']);

it('sends the request back when the checker was locked between the check and the approval (O4)', function (): void {
    [$user, $request, $old] = moveChecked();
    app(LockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $this->checker->id, 'Left the company today');
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))->assertStatus(409)->assertJsonPath('code', 'phone_move_check_again');

    $request->refresh();
    $audit = AccessFixtures::audits('phone_move.sent_back');
    expect($request->status)->toBe('pending')
        ->and($request->checked_by)->toBeNull()
        ->and($request->check_note)->toBeNull()
        ->and($request->new_phone_enc)->not->toBeNull()
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->reason)->toBe('the checker is no longer active')
        ->and($user->refresh()->phone_enc)->toBe($old);

    // Two others can finish it.
    MoveFixtures::check($this->approver, $request->id, 'Checked again on a call', 'Checked again');
    moveDecide(AccessFixtures::staff(['OPS'], 'Ops Third'), $request, 'approve')->assertStatus(303);
    expect($request->refresh()->status)->toBe('completed');
});

it('writes nothing when the new number has a patient account by now, and leaves the request for staff to refuse', function (): void {
    [, $request, , $new] = moveChecked();
    [$signedUp] = PeopleFixtures::patient('Karima Khatun');
    $signedUp->forceFill(['phone_enc' => $new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new)])->save();
    $before = moveSnapshot($request);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))
        ->assertStatus(409)->assertJsonPath('code', 'phone_move_unavailable')->assertJsonPath('title', __('accounts_errors.phone_move_unavailable'));

    expect(moveSnapshot($request))->toEqual($before);
    $this->postJson("/admin/phone-moves/{$request->id}/refuse", ['reason' => 'The number has an account'])->assertStatus(303);
    expect($request->refresh()->status)->toBe('rejected');
});

// A switched-off account is moved (plan decision 51, SwitchedOffTest); an erased one is not.
it('moves no account that changed after the request: another number, erased', function (string $how): void {
    [$user, $request] = moveChecked();
    $moved = FlowsFixtures::phone();
    $user->forceFill($how === 'erased' ? ['status' => 'erased', 'erased_at' => CarbonImmutable::now(), 'phone_enc' => null, 'phone_hash' => null, 'email' => null, 'pin_hash' => null] : ['phone_enc' => $moved, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $moved)])->save();
    $before = moveSnapshot($request);
    AccessFixtures::signIn($this->approver);

    $this->postJson("/admin/phone-moves/{$request->id}/approve", MoveFixtures::approval($request, 'All in order'))->assertStatus(409)->assertJsonPath('code', 'phone_move_account_changed');

    expect(moveSnapshot($request))->toEqual($before);
})->with(['another number', 'erased']);

it('moves a locked account and leaves the lock on it', function (): void {
    [$user, $request, , $new] = moveChecked();
    $user->forceFill(['status' => 'locked'])->save();

    moveDecide($this->approver, $request, 'approve')->assertStatus(303);

    expect($user->refresh()->phone_enc)->toBe($new)->and($user->status)->toBe('locked');
});

it('refuses a request: the reason on the audit row only, the new number cleared and told in general words', function (string $status): void {
    [$user, $request, $old, $new] = $status === 'pending' ? moveOpen() : moveChecked();

    moveDecide($this->approver, $request, 'refuse', ['reason' => 'Name of Rahima did not match the card'], false)->assertStatus(303);

    $texts = AccessFixtures::texts($new, 'accounts.phone_move_refused');
    expect($request->refresh()->status)->toBe('rejected')
        ->and($request->new_phone_enc)->toBeNull()
        ->and($request->objected_at)->toBeNull()
        ->and($user->refresh()->phone_enc)->toBe($old)
        ->and(AccessFixtures::audits('phone_move.refused')[0]->reason)->toBe('Name of Rahima did not match the card')
        ->and($texts)->toHaveCount(1)
        // The person who asked may not be the owner: no name, and not which detail failed.
        ->and($texts[0])->not->toContain('Rahima')
        ->and($texts[0])->not->toContain('match')
        ->and(MessageLog::query()->get()->filter(fn (MessageLog $row): bool => str_contains((string) $row->body_enc, 'did not match'))->count())->toBe(0);
})->with(['pending', 'verified']);

it('stops an open support request, checked or not, when the owner moves the number or freezes the account', function (string $status, string $how): void {
    [$user, $request] = $status === 'pending' ? moveOpen() : moveChecked();

    if ($how === 'own move') {
        app(StartPhoneChange::class)->handle($user, Surface::PatientWeb, FlowsFixtures::phone(), 'en');
    } else {
        $link = app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, (string) $user->phone_hash, 'patient', $user->id);
        app(FreezeFromLink::class)->handle($link->ticket);
    }

    expect($request->refresh()->status)->toBe('rejected')->and($request->new_phone_enc)->toBeNull();
})->with(['pending', 'verified'])->with(['own move', 'freeze link']);

it('leaves no way in from before the move: no forgot-PIN or sign-in ticket, no trusted device, no app token', function (): void {
    [$user, $request, $old, $new] = moveChecked();
    // Won before the move with codes to the old number, by whoever holds the lost phone.
    $win = function (array $asked, string $next) use ($old): string {
        $this->postJson('/api/v1/auth/otp/request', ['phone' => $old, 'app' => 'patient'] + $asked)->assertStatus(202);

        return (string) $this->postJson('/api/v1/auth/otp/verify', ['phone' => $old, 'code' => (string) FlowsFixtures::code($old)] + $asked)
            ->assertOk()->assertJsonPath('next_step', $next)->json('ticket');
    };
    $reset = $win(['purpose' => 'pin_reset'], 'pin_reset');
    $this->clock->advance('2 minutes');
    $signIn = $win([], 'second_step');
    [$token] = FlowsFixtures::appToken($user);
    $trust = FlowsFixtures::trustedDevice($user, 'patient_app');
    $auth = ['Authorization' => "Bearer {$token}"];
    app('auth')->forgetGuards();

    moveDecide($this->approver, $request, 'approve')->assertStatus(303);
    app('auth')->forgetGuards();
    $this->flushSession();

    $user->refresh();
    $this->postJson('/api/v1/auth/pin/reset', ['ticket' => $reset, 'pin' => '739164', 'pin_confirmation' => '739164'])->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    $this->postJson('/api/v1/auth/pin/verify', ['ticket' => $signIn, 'pin' => FlowsFixtures::PIN])->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    $this->postJson('/api/v1/me/step-up', ['pin' => FlowsFixtures::PIN], $auth)->assertUnauthorized();
    expect(app(PinHasher::class)->check($user->id, FlowsFixtures::PIN, $user->pin_hash))->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNotNull('trust_token_hash')->count())->toBe(0);

    // The trusted device opens nothing on the new number either: the code leads to a new PIN.
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/auth/otp/request', ['phone' => $new, 'app' => 'patient'])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => $new, 'code' => (string) FlowsFixtures::code($new), 'trust_token' => $trust])
        ->assertOk()->assertJsonPath('gate', 'pin_reset_required')->assertJsonMissingPath('token');
});

it('takes an approval only of the check its page showed (RW8D2, L-7)', function (): void {
    [, $request] = moveChecked();
    $url = "/admin/phone-moves/{$request->id}";
    $page = function () use ($url): string {
        $props = $this->withHeaders(SettingsFixtures::inertia())->get($url)->assertOk()->json('props');
        $this->flushHeaders();

        return (string) $props['move']['checkedAt'];
    };
    AccessFixtures::signIn($this->approver);
    $seen = $page();
    // The check is lost and made again by somebody else, while the first page stays open.
    $request->forceFill(['status' => 'pending', ...MoveDecision::UNCHECKED])->save();
    expect($request->refresh()->checked_at)->toBeNull();
    $this->clock->advance('1 second');
    $other = AccessFixtures::staff(['OPS'], 'Ops Other');
    MoveFixtures::check($other, $request->id, 'The papers were read again', 'Checked again');
    $before = moveSnapshot($request);

    $this->postJson("{$url}/approve", ['reason' => 'All in order', 'checked_at' => $seen])->assertStatus(409)->assertJsonPath('code', 'phone_move_changed');
    $this->postJson("{$url}/approve", ['reason' => 'All in order'])->assertStatus(422)->assertJsonValidationErrors(['checked_at']);
    $this->postJson("{$url}/approve", ['reason' => 'All in order', 'checked_at' => 'yes'])->assertStatus(422)->assertJsonValidationErrors(['checked_at']);
    expect(moveSnapshot($request))->toEqual($before);

    $this->postJson("{$url}/approve", ['reason' => 'All in order', 'checked_at' => $page()])->assertStatus(303);
    expect($request->refresh()->status)->toBe('completed');
});
