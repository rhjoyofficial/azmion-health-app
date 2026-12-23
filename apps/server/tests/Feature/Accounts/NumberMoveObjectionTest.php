<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

// "This was not me" of a support number move (plan-WP-08 decision 37, R16 b): the button on the patient website and in the
// app, and the single-use link in the SMS to the OLD number. An objection stops the move; it never locks the account.

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The path of the objection link in the last warning sent to the old number. */
function objectionLink(string $oldPhone): string
{
    $texts = AccessFixtures::texts($oldPhone, 'accounts.phone_move_requested');
    preg_match('~/phone-move/object/[A-Za-z0-9_-]{43}~', (string) end($texts), $found);

    return $found[0] ?? throw new RuntimeException('no objection link was sent');
}

/** The signed-in owner objects on the web or the app. */
function objectSignedIn(string $side, User $user, string $requestId): TestResponse
{
    if ($side === 'web') {
        PeopleFixtures::web($user);

        return PeopleFixtures::form('post', "/app/phone-moves/{$requestId}/object", [], '/app');
    }

    return PeopleFixtures::api('POST', "/api/v1/me/phone-change-requests/{$requestId}/object", [], PeopleFixtures::app($user));
}

/** The state the page of the link shows, its props held to the contract. */
function objectionState(TestResponse $answer): string
{
    $answer->assertOk();
    $page = json_decode(json_encode($answer->viewData('page')), true);
    $props = array_intersect_key($page['props'], ['state' => 0, 'returns' => 0, 'actions' => 0]);
    expect($page['component'])->toBe('website/number-move-object')
        ->and(AccountsPagesContract::mismatches($page['component'], $props))->toBe([])
        ->and($props['returns'])->toBeFalse()
        ->and($props['actions']['confirm'] !== null)->toBe($props['state'] === 'confirm');

    return $props['state'];
}

it('stops the move for the signed-in owner, from pending and from verified, and tells operations', function (string $side, string $status): void {
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$user] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $request = MoveFixtures::request($user);
    $request->forceFill(['status' => $status] + MoveFixtures::facts())->save();

    objectSignedIn($side, $user, $request->id)->assertStatus($side === 'web' ? 303 : 204);

    $request->refresh();
    expect($request->status)->toBe('rejected')
        ->and($request->objected_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($request->new_phone_enc)->toBeNull()
        // The account is as it was: the same number, not locked, still signed in.
        ->and($user->refresh()->phone_enc)->toBe($old)
        ->and($user->status)->toBe('active')
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(1)
        ->and(AccessFixtures::notices($ops, 'accounts.phone_move_objected'))->toBe(1)
        ->and(AccessFixtures::audits('phone_move.objected'))->toHaveCount(1);
})->with(['web', 'api'])->with(['pending', 'verified']);

it('answers a second objection the same and writes nothing again', function (string $side): void {
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    objectSignedIn($side, $user, $request->id);
    $at = $request->refresh()->objected_at;
    $this->clock->advance('10 minutes');

    objectSignedIn($side, $user, $request->id)->assertStatus($side === 'web' ? 303 : 204);

    expect($request->refresh()->objected_at?->equalTo($at))->toBeTrue()
        ->and(AccessFixtures::notices($ops, 'accounts.phone_move_objected'))->toBe(1)
        ->and(AccessFixtures::audits('phone_move.objected'))->toHaveCount(1);
})->with(['web', 'api']);

it('finds only the caller\'s own support request: another account\'s, a code move and an unknown id are 404', function (string $side): void {
    [$owner] = PeopleFixtures::patient();
    [$stranger] = PeopleFixtures::patient('Karima Khatun');
    $request = MoveFixtures::request($owner);
    $codes = PhoneChangeRequest::factory()->create(['user_id' => $stranger->id, 'status' => 'pending']);

    foreach ([$request->id, $codes->id, '01948f2e-0000-7000-8000-000000000001', 'not-a-uuid'] as $id) {
        objectSignedIn($side, $stranger, $id)->assertStatus(404);
    }

    expect($request->refresh()->status)->toBe('pending')
        ->and($codes->refresh()->status)->toBe('pending');
})->with(['web', 'api']);

it('refuses a guest, a staff login and a doctor', function (): void {
    [$owner] = PeopleFixtures::patient();
    $request = MoveFixtures::request($owner);
    $web = "/app/phone-moves/{$request->id}/object";
    $api = "/api/v1/me/phone-change-requests/{$request->id}/object";

    $this->post($web)->assertRedirect();
    PeopleFixtures::api('POST', $api)->assertStatus(401);
    $doctor = FlowsFixtures::login(['DOC']);
    [$token] = FlowsFixtures::appToken($doctor, Surface::DoctorApp);
    PeopleFixtures::api('POST', $api, [], ['Authorization' => 'Bearer '.$token])->assertStatus(403);
    app('auth')->forgetGuards();
    AccessFixtures::signIn(AccessFixtures::staff(['OPS']));
    $staff = $this->post($web);

    expect($staff->status())->not->toBe(303)
        ->and($request->refresh()->status)->toBe('pending');
});

it('says a completed move cannot be stopped any more', function (string $side): void {
    [$user] = PeopleFixtures::patient();
    $request = PhoneChangeRequest::factory()->support()->create(['user_id' => $user->id, 'status' => 'verified',
        'checked_by' => AccessFixtures::staff(['OPS'], 'Ops One')->id, 'approved_by' => AccessFixtures::staff(['OPS'], 'Ops Two')->id] + MoveFixtures::facts());
    $request->forceFill(['status' => 'completed', 'completed_at' => $this->clock->now()])->save();

    $answer = objectSignedIn($side, $user, $request->id);

    if ($side === 'api') {
        $answer->assertStatus(409)->assertJsonPath('code', 'phone_move_closed');
    } else {
        $answer->assertStatus(303);
        expect(PeopleFixtures::errors($answer))->toBe(['form' => __('accounts_errors.phone_move_closed')]);
    }
    expect($request->refresh()->status)->toBe('completed')
        ->and($request->objected_at)->toBeNull();
})->with(['web', 'api']);

it('stays open to an owner who has a new required text to accept', function (): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    AccountsFlowsFixtures::publishNewVersion();
    $user->forceFill(['consent_check_due' => true])->save();

    objectSignedIn('web', $user, $request->id)->assertStatus(303);

    expect($request->refresh()->status)->toBe('rejected');
});

it('asks on the link of the SMS, and stops the move only on the press of the button', function (): void {
    $ops = AccessFixtures::staff(['OPS'], 'Ops One');
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    $link = objectionLink((string) $user->phone_enc);

    // A message app that previews the link opens it: nothing may happen.
    $page = $this->get($link);
    expect(objectionState($page))->toBe('confirm')
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($request->refresh()->status)->toBe('pending');

    expect(objectionState($this->post($link)))->toBe('done')
        ->and($request->refresh()->status)->toBe('rejected')
        ->and($request->objected_at)->not->toBeNull()
        ->and($request->new_phone_enc)->toBeNull()
        ->and($user->refresh()->status)->toBe('active')
        ->and(AccessFixtures::notices($ops, 'accounts.phone_move_objected'))->toBe(1);

    // Opened or pressed again: the same words, nothing written twice.
    expect(objectionState($this->get($link)))->toBe('done')
        ->and(objectionState($this->post($link)))->toBe('done')
        ->and(AccessFixtures::audits('phone_move.objected'))->toHaveCount(1);
});

it('stops the move until the request closes: after 73 hours, and on the last minute of its 14 days (RW8D2, M-3)', function (string $after): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user, hoursAgo: 0);
    $link = objectionLink((string) $user->phone_enc);
    $this->clock->advance($after);

    expect(objectionState($this->get($link)))->toBe('confirm')
        ->and(objectionState($this->post($link)))->toBe('done')
        ->and($request->refresh()->status)->toBe('rejected');
})->with(['73 hours', '13 days 23 hours 59 minutes']);

it('takes no other token: a freeze link, a made-up one and a short one are invalid', function (): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    $freeze = app(IssueTicket::class)->handle(TicketKind::Freeze,
        Surface::PatientWeb, (string) $request->old_phone_hash, 'patient', $user->id)->ticket;

    foreach ([$freeze, str_repeat('a', 43), 'short'] as $token) {
        expect(objectionState($this->get('/phone-move/object/'.$token)))->toBe('invalid')
            ->and(objectionState($this->post('/phone-move/object/'.$token)))->toBe('invalid');
    }
    // And the objection link is no freeze link.
    $token = basename(objectionLink((string) $user->phone_enc));
    $this->post('/freeze/'.$token)->assertOk();

    expect($request->refresh()->status)->toBe('pending')
        ->and($user->refresh()->status)->toBe('active');
});

it('works for the owner of an account that staff locked after the warning was sent', function (): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    $link = objectionLink((string) $user->phone_enc);
    // A lock spends every ticket of the account; the one person it must not silence is the owner.
    app(LockAccount::class)->handle(AccessFixtures::staff(['ADM'], 'Admin One'), $user->id, 'Locked while support looks into it');

    expect(objectionState($this->get($link)))->toBe('confirm')
        ->and(objectionState($this->post($link)))->toBe('done')
        ->and($request->refresh()->status)->toBe('rejected')
        ->and($user->refresh()->status)->toBe('locked');
});

it('is no use once the move was refused by staff or completed', function (string $status): void {
    [$user] = PeopleFixtures::patient();
    $request = MoveFixtures::request($user);
    $link = objectionLink((string) $user->phone_enc);
    $request->forceFill(['status' => 'verified', 'checked_by' => AccessFixtures::staff(['OPS'], 'Ops One')->id, 'approved_by' => AccessFixtures::staff(['OPS'], 'Ops Two')->id] + MoveFixtures::facts())->save();
    $request->forceFill(['status' => $status, 'new_phone_enc' => null])->save();

    expect(objectionState($this->get($link)))->toBe($status === 'completed' ? 'moved' : 'invalid')
        ->and(objectionState($this->post($link)))->toBe($status === 'completed' ? 'moved' : 'invalid')
        ->and($request->refresh()->status)->toBe($status)
        ->and($request->objected_at)->toBeNull();
})->with(['rejected', 'completed']);

it('frees the account and the new number for another request after an objection', function (): void {
    [$user] = PeopleFixtures::patient();
    $new = FlowsFixtures::phone();
    $first = MoveFixtures::request($user, $new);
    $this->post(objectionLink((string) $user->phone_enc))->assertOk();

    $second = MoveFixtures::request($user, $new);

    expect($second->id)->not->toBe($first->id)
        ->and($second->status)->toBe('pending');
});
