<?php

declare(strict_types=1);

use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Actions\Moves\RefuseSupportNumberMove;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Review RW8D2, M-1 (plan-WP-08 decision 37): a thief who was stopped files again in the same minute, until the owner sleeps.
 * The page and the list say what happened to earlier requests for the account, and after an objection an admin decides. No
 * time ban: the holder of a stolen old SIM objects too, and must not keep the honest owner out.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
    $this->admin = AccessFixtures::staff(['ADM'], 'Admin One');
    [$this->user] = PeopleFixtures::patient();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function historyObject(PhoneChangeRequest $move): void
{
    app(ObjectToNumberMove::class)->bySignedIn(User::query()->findOrFail($move->user_id), $move);
}

/** @return array<string, mixed> the props of an admin page, held to the contract */
function historyPage(string $url, string $component): array
{
    $answer = test()->withHeaders(SettingsFixtures::inertia())->get($url)->assertOk();
    test()->flushHeaders();
    $props = array_intersect_key($answer->json('props'), array_flip(['moves', 'move', 'viewerIsChecker', 'actions']));
    expect(AdminPagesContract::mismatches($component, $props))->toBe([]);

    return $props;
}

function historyApprove(User $approver, PhoneChangeRequest $move): ?string
{
    AccessFixtures::signIn($approver);

    return AccessFixtures::problem(fn () => MoveFixtures::approve($approver, $move->id));
}

it('counts the objections and refusals of 90 days on the page and in the list, and no closing of another kind', function (): void {
    $clean = ['objected' => 0, 'refused' => 0, 'lastObjectedAt' => null];
    [$other] = PeopleFixtures::patient('Karima Khatun');
    $theirs = MoveFixtures::request($other);
    // Too old to count.
    $old = MoveFixtures::request($this->user);
    historyObject($old);
    DB::update("UPDATE phone_change_requests SET objected_at = objected_at - interval '88 days' WHERE id = ?", [$old->id]);
    $this->clock->advance('2 days');
    historyObject(MoveFixtures::request($this->user));
    $objected = $this->clock->now();
    $this->clock->advance('1 hour');
    app(RefuseSupportNumberMove::class)->handle($this->checker, MoveFixtures::request($this->user)->id, 'The face did not match');
    // Closed by the owner's own number change: nobody stopped it and nobody refused it.
    MoveFixtures::request($this->user);
    app(StartPhoneChange::class)->handle($this->user->refresh(), Surface::PatientWeb, FlowsFixtures::phone(), 'en');
    $this->clock->advance('1 hour');
    $now = MoveFixtures::request($this->user);
    AccessFixtures::signIn($this->checker);

    $earlier = ['objected' => 1, 'refused' => 1, 'lastObjectedAt' => DhakaTime::toDhaka($objected)->toIso8601String()];
    expect(historyPage("/admin/phone-moves/{$now->id}", 'admin/accounts/phone-move')['move']['earlier'])->toBe($earlier);
    $theirsNow = MoveFixtures::request(PeopleFixtures::patient('Clean Person')[0]);
    $rows = collect(historyPage('/admin/phone-moves', 'admin/accounts/phone-moves')['moves']['data'])->keyBy('requestId');
    expect($rows[$now->id]['earlier'])->toBe($earlier)
        ->and($rows[$theirsNow->id]['earlier'])->toBe($clean)
        ->and($theirs->refresh()->refused_at)->toBeNull();
});

it('needs an admin for the approval when the owner stopped a request in the last 30 days', function (): void {
    historyObject(MoveFixtures::request($this->user));
    $this->clock->advance('29 days 23 hours 59 minutes');
    $move = MoveFixtures::request($this->user);
    MoveFixtures::check($this->checker, $move->id);

    expect(historyApprove($this->approver, $move))->toBe('phone_move_needs_admin')
        ->and($move->refresh()->status)->toBe('verified');
    $url = "/admin/phone-moves/{$move->id}";
    $this->postJson("{$url}/approve", MoveFixtures::approval($move))->assertStatus(403)->assertJsonPath('title', __('accounts_errors.phone_move_needs_admin'));
    $page = historyPage($url, 'admin/accounts/phone-move');
    expect($page['move']['needsAdmin'])->toBeTrue()
        ->and($page['move']['viewerMayApprove'])->toBeFalse()
        ->and($page['actions']['approve'])->toBeNull();

    AccessFixtures::signIn($this->admin);
    $page = historyPage($url, 'admin/accounts/phone-move');
    expect($page['actions']['approve'])->not->toBeNull()
        ->and($page['move']['viewerMayApprove'])->toBeTrue()
        ->and(historyApprove($this->admin, $move))->toBeNull()
        ->and($move->refresh()->status)->toBe('completed');
});

it('lets any second person approve once 30 days have passed, and after a refusal', function (): void {
    historyObject(MoveFixtures::request($this->user));
    $this->clock->advance('30 days');
    app(RefuseSupportNumberMove::class)->handle($this->checker, MoveFixtures::request($this->user)->id, 'The photo was not readable');
    $move = MoveFixtures::request($this->user);
    MoveFixtures::check($this->checker, $move->id);
    AccessFixtures::signIn($this->approver);
    expect(historyPage("/admin/phone-moves/{$move->id}", 'admin/accounts/phone-move')['move']['needsAdmin'])->toBeFalse()
        ->and(historyApprove($this->approver, $move))->toBeNull();
});

it('writes the time of a refusal, and of a refusal only', function (): void {
    $move = MoveFixtures::request($this->user);

    app(RefuseSupportNumberMove::class)->handle($this->checker, $move->id, 'The face did not match');

    expect($move->refresh()->refused_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($move->objected_at)->toBeNull();
});
