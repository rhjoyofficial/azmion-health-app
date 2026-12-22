<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\Moves\ApproveSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\ObjectToNumberMove;
use App\Modules\Accounts\Actions\Moves\RefuseSupportNumberMove;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * CR-28: the job that erases an account after its 60 switched-off days asks the newest auth_events row `phone_changed`
 * whether the number changed after the last text was sent. So every way a patient's number changes writes that row, once,
 * for that login and in the transaction that changes the number; a move that does not happen writes none.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->checker = AccessFixtures::staff(['OPS'], 'Ops Checker');
    $this->approver = AccessFixtures::staff(['OPS'], 'Ops Approver');
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** An open support move of $user that one person has checked. */
function eventCheckedMove(User $user, string $new): PhoneChangeRequest
{
    $request = MoveFixtures::request($user, $new);
    app(CheckSupportNumberMove::class)->handle(test()->checker, $request->id, 'Video call at noon', 'Checked');

    return $request;
}

/** @return list<string> the login of every phone_changed row in the table */
function eventPhoneChanged(): array
{
    return DB::table('auth_events')->where('event', 'phone_changed')->orderBy('id')->pluck('user_id')->map(fn (mixed $id): string => (string) $id)->all();
}

it('writes one phone_changed row for the login when a support move is applied', function (): void {
    [$user] = PeopleFixtures::patient();
    PeopleFixtures::patient('Karima Khatun');
    $new = FlowsFixtures::phone();
    $request = eventCheckedMove($user, $new);
    expect(eventPhoneChanged())->toBe([]);

    $this->clock->advance('10 minutes');
    AccessFixtures::signIn($this->approver);
    app(ApproveSupportNumberMove::class)->handle($this->approver, $request->id, 'All in order');

    expect($user->refresh()->phone_enc)->toBe($new)
        ->and(eventPhoneChanged())->toBe([$user->id]);
});

it('writes one phone_changed row for the login when the person changes the number with both codes', function (): void {
    [$user] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'en');
    $codes = [AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new)];
    $confirm = fn () => app(ConfirmPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'], $codes[0], $codes[1], null);
    expect(eventPhoneChanged())->toBe([]);

    $confirm();
    // The same confirm again (a double tap) moves nothing and writes nothing.
    $confirm();

    expect($user->refresh()->phone_enc)->toBe($new)
        ->and(eventPhoneChanged())->toBe([$user->id]);
});

it('writes no phone_changed row for a support move that is refused, stopped by the owner, or not approvable', function (string $end): void {
    [$user] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $request = eventCheckedMove($user, FlowsFixtures::phone());
    AccessFixtures::signIn($this->approver);

    match ($end) {
        'refused' => app(RefuseSupportNumberMove::class)->handle($this->approver, $request->id, 'Not the owner'),
        'objected' => app(ObjectToNumberMove::class)->bySignedIn($user, $request),
        'same person' => AccessFixtures::problem(fn () => app(ApproveSupportNumberMove::class)->handle($this->checker, $request->id, 'My own check')),
    };

    expect($user->refresh()->phone_enc)->toBe($old)
        ->and(eventPhoneChanged())->toBe([]);
})->with(['refused', 'objected', 'same person']);

it('changes no number when the write stops at the phone_changed row: one transaction, on both ways', function (string $way): void {
    [$user] = PeopleFixtures::patient();
    $old = (string) $user->phone_enc;
    $new = FlowsFixtures::phone();
    $request = $way === 'support' ? eventCheckedMove($user, $new) : null;
    $started = $way === 'own' ? app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'en') : null;
    AccessFixtures::signIn($this->approver);
    // Everything stops at the moment that row is written.
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'INSERT INTO auth_events') && in_array('phone_changed', $query->bindings, true)) {
            throw new RuntimeException('stopped at the phone_changed row');
        }
    });

    expect(function () use ($request, $started, $user, $old, $new): void {
        $request !== null
            ? app(ApproveSupportNumberMove::class)->handle($this->approver, $request->id, 'All in order')
            : app(ConfirmPhoneChange::class)->handle($user->refresh(), Surface::PatientApp, $started['ticket'], $started['requestId'],
                AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), null);
    })->toThrow(RuntimeException::class, 'stopped at the phone_changed row');

    expect($user->refresh()->phone_enc)->toBe($old)
        ->and(eventPhoneChanged())->toBe([])
        ->and(PhoneChangeRequest::query()->where('status', 'completed')->count())->toBe(0);
})->with(['support', 'own']);
