<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\ConsentTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 21 and 23: the consent given with a caregiver invitation is written once more for the link that
 * came of it, by the one writer. What was agreed to is what the invitation showed: a new version of the text published
 * before the caregiver accepts changes nothing about it (decision 25: a new version applies to new links).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

it('repeats the consent of the invitation for the link: the same text, giver and device, also when a new version was published since', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $invitation = AccountInvitation::factory()->caregiver()->create(['person_id' => $person->id, 'invited_by' => $user->id]);
    $document = ConsentFixtures::document('caregiver_link');
    $device = AccessFixtures::signIn($user)->id;
    app(RecordConsent::class)->handle($person->id, $document, 'given', 'in_app_tick', 'caregiver_link', $user,
        target: new ConsentTarget('account_invitation', $invitation->id), deviceSessionId: $device);
    $this->clock->advance('1 hour');
    AccountsFlowsFixtures::publishNewVersion('caregiver_link');

    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    ConsentFixtures::actor($caregiver);
    $written = app(RecordConsent::class)->carryToLink($invitation->id, $link);

    $row = ConsentFixtures::last($person->id);
    expect($written?->id)->toBe($row->id)
        ->and([$row->consent_document_id, $row->action, $row->method, $row->context, $row->given_by_user_id, $row->target_type, $row->target_id, $row->device_session_id])
        ->toBe([$document->id, 'given', 'in_app_tick', 'caregiver_link', $user->id, 'caregiver_link', $link->id, $device])
        ->and($row->recorded_at)->toStartWith('2027-01-15 07:00:00')
        // The caregiver pressed the button; the consent stays the inviter's.
        ->and(AccessFixtures::audits('consent.given'))->toHaveCount(2)
        ->and(AccessFixtures::audits('consent.given')[1]->actor_user_id)->toBe($caregiver->id);
});

it('writes nothing for an invitation without a consent, or for a link of another person', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    [$other, $stranger] = PeopleFixtures::patient('Stranger');
    $invitation = AccountInvitation::factory()->caregiver()->create(['person_id' => $person->id, 'invited_by' => $user->id]);
    ConsentFixtures::actor($user);
    app(RecordConsent::class)->handle($person->id, ConsentFixtures::document('caregiver_link'), 'given', 'in_app_tick', 'caregiver_link', $user,
        target: new ConsentTarget('account_invitation', $invitation->id));
    $caregiver = ActingFor::asCaregiver($stranger, ['bookings']);
    $foreign = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    $before = DB::table('consent_records')->count();

    expect(app(RecordConsent::class)->carryToLink($invitation->id, $foreign))->toBeNull()
        ->and(app(RecordConsent::class)->carryToLink((string) Str::uuid7(), $foreign))->toBeNull()
        ->and(DB::table('consent_records')->count())->toBe($before);
});
