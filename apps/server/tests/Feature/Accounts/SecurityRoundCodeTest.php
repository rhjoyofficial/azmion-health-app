<?php

declare(strict_types=1);

use App\Core\Notify\Sms\SmsSender;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AccessFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Security review RW8A-SEC, sending an invitation: what counts as one (L8), the code when the SMS fails (L9), and the page
 * that shows it (L15).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The invite form of a kind, adult or caregiver. @return array{0: string, 1: array<string, mixed>} the web address and the form */
function srcInvite(string $kind, Person $person, string $phone): array
{
    if ($kind === 'adult') {
        $group = DB::table('family_groups')->where('holder_user_id', $person->user_id)->value('id');

        return ["/app/family/{$group}/invitations", ['phone' => $phone, 'confirmed' => true, 'relationship' => 'spouse']];
    }

    return ["/app/people/{$person->id}/caregivers", ['phone' => $phone, 'confirmed' => true, 'scopes' => ['bookings'], 'end_preset_days' => null, 'versions' => ['caregiver_link' => 2]]];
}

/** @return array{0: User, 1: Person} a holder, two invitations an hour allowed */
function srcHolder(): array
{
    app(SettingsService::class)->asSystem()->set('rate_limits.invites', [2, 60], SettingScope::global(), 'Test');
    [$user, $person] = PeopleFixtures::patient('Karim Ali');
    PeopleFixtures::group($person);

    return [$user, $person];
}

it('a refused step-up spends no invitation, and no typo does', function (string $kind): void {
    [$user, $person] = srcHolder();
    [$url, $form] = srcInvite($kind, $person, '01711000321');

    PeopleFixtures::web($user);
    foreach ([1, 2, 3] as $try) {
        PeopleFixtures::form('post', $url, $form)->assertSessionHas(AuthProblem::FLASH.'.code', 'step_up_required');
    }
    PeopleFixtures::web($user, stepUp: true);
    foreach ([1, 2, 3] as $try) {
        PeopleFixtures::form('post', $url, ['phone' => '0171'] + $form)->assertSessionHasErrors('phone');
    }
    PeopleFixtures::form('post', $url, $form)->assertSessionHasNoErrors();

    expect(AccountInvitation::query()->count())->toBe(1);
})->with(['adult', 'caregiver']);

it('counts every guess at a number, also one that is refused, and then answers 429 (L8)', function (string $kind, string $side): void {
    [$user, $person] = srcHolder();
    // The own number: refused, and still a guess.
    [$url, $guess] = srcInvite($kind, $person, (string) $user->phone_enc);
    [, $good] = srcInvite($kind, $person, '01711000321');
    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        $send = fn (array $form) => PeopleFixtures::form('post', $url, $form);
    } else {
        $headers = PeopleFixtures::app($user, stepUp: true);
        $api = str_replace(['/app/family/', '/app/people/', '/caregivers'], ['/api/v1/families/', '/api/v1/profiles/', '/caregiver-links'], $url);
        $send = fn (array $form) => PeopleFixtures::api('POST', $api, $form, $headers);
    }

    $send($guess);
    $send($guess);
    $limited = $send($good);

    $limited->assertStatus(429)->assertHeader('Retry-After');
    expect(AccountInvitation::query()->count())->toBe(0)->and($limited->json('code'))->toBe('too_many_attempts');

    $this->clock->advance('61 minutes');
    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        $send($good)->assertSessionHasNoErrors();
        expect(AccountInvitation::query()->count())->toBe(1);
    }
})->with(['adult', 'caregiver'])->with(['web', 'app']);

it('shows the code when the SMS gateway fails', function (string $side): void {
    Exceptions::fake();
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function available(): bool
        {
            return true;
        }

        public function send(string $to, string $body, string $templateKey): void
        {
            throw new RuntimeException('gateway timeout');
        }
    });
    [$user, $person] = srcHolder();
    [$url, $form] = srcInvite('adult', $person, '01711000321');

    if ($side === 'web') {
        PeopleFixtures::web($user, stepUp: true);
        PeopleFixtures::form('post', $url, $form)->assertStatus(303)->assertSessionHasNoErrors();
        [, $props] = PeopleFixtures::page('/app/family/invite');
        $code = $props['issuedCode'];
    } else {
        $code = PeopleFixtures::api('POST', str_replace('/app/family/', '/api/v1/families/', $url), $form, PeopleFixtures::app($user, stepUp: true))->assertCreated()->json('code');
    }

    expect($code)->toMatch('/\A\d{6}\z/')->and(AccountInvitation::query()->sole()->sms_sent_at)->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'gateway timeout');
})->with(['web', 'app']);

it('shows the code only on the page of its own target', function (): void {
    [$user, $person] = srcHolder();
    $group = $person->familyMemberships()->firstOrFail()->family_group_id;
    $child = PeopleFixtures::dependant(FamilyGroup::query()->findOrFail($group));
    PeopleFixtures::web($user, stepUp: true);
    [$url, $form] = srcInvite('caregiver', $person, '01711000321');
    PeopleFixtures::form('post', $url, $form)->assertSessionHasNoErrors();

    [, $other] = PeopleFixtures::page("/app/people/{$child->id}/caregivers/new");
    [, $own] = PeopleFixtures::page("/app/people/{$person->id}/caregivers/new");
    [, $again] = PeopleFixtures::page("/app/people/{$person->id}/caregivers/new");

    expect($other['issuedCode'])->toBeNull()
        ->and($own['issuedCode'])->toMatch('/\A\d{6}\z/')
        ->and($again['issuedCode'])->toBeNull();
});
