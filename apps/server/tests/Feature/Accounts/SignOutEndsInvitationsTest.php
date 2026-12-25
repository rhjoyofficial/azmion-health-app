<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 37, "Sent invitations": who signs out the other devices has seen one they do not know, so what was
 * sent from the account ends with it. A number the person moves by themself, with a code to both numbers, ends nothing.
 * And a send whose own session was signed out while it waited writes nothing.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** @param 'caregiver'|'family_adult' $kind @param array<string, string>|null $headers */
function soiSend(User $user, Person|FamilyGroup $for, User $to, string $kind, ?array $headers = null): TestResponse
{
    [$url, $form] = $kind === 'caregiver'
        ? ["/api/v1/profiles/{$for->id}/caregiver-links", ['scopes' => ['bookings'], 'end_preset_days' => 30, 'versions' => ['caregiver_link' => 2]]]
        : ["/api/v1/families/{$for->id}/invitations", ['relationship' => 'spouse']];

    return PeopleFixtures::api('POST', $url, ['phone' => $to->phone_enc, 'confirmed' => true, ...$form], $headers ?? PeopleFixtures::app($user->refresh(), stepUp: true));
}

/** A sender with one waiting invitation of each kind. @return array{0: User, 1: list<string>} the ids of the two rows */
function soiWaiting(): array
{
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Nasrin');
    $group = PeopleFixtures::group($person);

    return [$user, [
        (string) soiSend($user, $person, $invitee, 'caregiver')->assertCreated()->json('id'),
        (string) soiSend($user, $group, $invitee, 'family_adult')->assertCreated()->json('id'),
    ]];
}

/** @param list<string> $ids @return list<string> */
function soiStatuses(array $ids): array
{
    return array_map(fn (string $id): string => AccountInvitation::query()->findOrFail($id)->status, $ids);
}

it('"sign out my other devices" ends the invitations the account has sent, with its reason', function (): void {
    [$user, $ids] = soiWaiting();
    PeopleFixtures::web($user);

    PeopleFixtures::form('post', '/app/settings/devices/sign-out-others')->assertRedirect();

    $audits = AccessFixtures::audits('invitation.cancelled');
    expect(soiStatuses($ids))->toBe(['cancelled', 'cancelled'])
        ->and(array_column($audits, 'subject_id'))->toEqualCanonicalizing($ids)
        ->and(array_column($audits, 'reason'))->toBe(['signed_out_everywhere', 'signed_out_everywhere'])
        ->and(DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->count())->toBe(1);
});

it('a number the person moves with a code to both numbers ends no invitation', function (): void {
    [$user, $ids] = soiWaiting();
    [$old, $new] = [(string) $user->refresh()->phone_enc, FlowsFixtures::phone()];
    [, $device] = FlowsFixtures::appToken($user);
    $started = app(StartPhoneChange::class)->handle($user, Surface::PatientApp, $new, 'bn');

    app(ConfirmPhoneChange::class)->handle($user, Surface::PatientApp, $started['ticket'], $started['requestId'],
        AccountsFlowsFixtures::codeFor($old), AccountsFlowsFixtures::codeFor($new), $device);

    expect($user->refresh()->phone_enc)->toBe($new)
        ->and(DeviceSession::query()->where('user_id', $user->id)->whereNull('revoked_at')->pluck('id')->all())->toBe([$device])
        ->and(soiStatuses($ids))->toBe(['pending', 'pending']);
});

it('a send whose own session is signed out before it writes answers 401 and writes nothing', function (string $kind, string $what): void {
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    [$invitee] = PeopleFixtures::patient('Nasrin');
    $for = $kind === 'caregiver' ? $person : PeopleFixtures::group($person);
    $headers = PeopleFixtures::app($user, stepUp: true);
    $done = false;
    // At the first row lock of the Action, after the doors of the request have let it in.
    DB::listen(function (QueryExecuted $query) use (&$done, $user, $what): void {
        if ($done || ! preg_match('/^(select .* from "persons".* for |UPDATE family_groups)/s', $query->sql)) {
            return;
        }
        $done = true;
        match ($what) {
            'device signed out from elsewhere' => DB::table('device_sessions')->where('user_id', $user->id)->update(['revoked_at' => now()]),
            'signed out here' => DB::table('device_sessions')->where('user_id', $user->id)->update(['ended_at' => now()]),
            'account locked' => DB::table('users')->where('id', $user->id)->update(['status' => 'locked']),
        };
    });

    $answer = soiSend($user, $for, $invitee, $kind, $headers);

    expect($done)->toBeTrue();
    $answer->assertUnauthorized();
    expect(AccountInvitation::query()->count())->toBe(0);
})->with(['caregiver', 'family_adult'])->with(['device signed out from elsewhere', 'signed out here', 'account locked']);
