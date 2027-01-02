<?php

declare(strict_types=1);

use App\Core\DataRights\PersonDataMap;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\Moves\OwnAccountRefusals;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Support\Models\ContactMessage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ConsentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\ErasureFixtures;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RightsFixtures;

/*
 * plan-WP-08 decision 38, the accept of an own-account move (part F3): the young person signs in with the number the family
 * typed, sees the invitation, gives their own consent ticks and accepts. The record is theirs from then on, the sign-up
 * profile becomes a tombstone, and every access of the family ends. Unless the login that answers is plainly the young
 * person's own and empty, nothing is changed at all (conditions (a) to (h)).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** The keys of the words the refused form shows, and the words themselves. */
function oamError(TestResponse $answer): string
{
    return implode(' ', PeopleFixtures::errors($answer->assertStatus(303)));
}

// The website speaks the language of the visit, so the words are asked by their key.
const OAM_REFUSED = 'accounts_errors.own_account_move_refused';
const OAM_ENDED = 'accounts_errors.invitation_ended';

/** The app call with which the holder removes an adult, or an adult leaves. */
function oamRemove(User $by, FamilyGroup $group, Person $adult): TestResponse
{
    $row = FamilyMember::query()->where('family_group_id', $group->id)->where('person_id', $adult->id)->whereNull('left_at')->sole();

    return PeopleFixtures::api('DELETE', "/api/v1/families/{$group->id}/members/{$row->id}", [], RightsFixtures::making($by));
}

describe('the card of the invitation', function (): void {
    it('shows the two sign-up texts and no code box, says from when it can be accepted, and names nobody', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        PeopleFixtures::web($young);

        [$component, $props] = PeopleFixtures::page('/app/invitations');

        $card = $props['invitations'][0];
        expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
            ->and([$card['invitationId'], $card['kind'], $card['codeLength'], $card['turnsOnTwoStep']])->toBe([$move->id, 'own_account', null, false])
            ->and(array_column($card['documents'], 'required', 'key'))->toBe(['signup_required' => true, 'signup_optional' => false])
            ->and($card['acceptFrom'])->toBe(PeopleLists::iso(CarbonImmutable::now()->addDays(3)))
            ->and((string) json_encode($card))->not->toContain('Farid')->not->toContain('Karim');
    });

    it('is shown to no other number, and the routes with a code know nothing of it', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        [$stranger] = OwnMoveFixtures::young();
        $before = OwnMoveFixtures::state();

        OwnMoveFixtures::accept($stranger, $move)->assertNotFound();
        PeopleFixtures::api('POST', "/api/v1/family-invitations/{$move->id}/accept", ['code' => '123456'], RightsFixtures::making($young))->assertNotFound();

        expect(OwnMoveFixtures::state())->toBe($before);
    });

    it('can be declined; the family hears it with the last digits only', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        PeopleFixtures::web($young);

        PeopleFixtures::form('post', "/app/invitations/{$move->id}/decline", [], '/app/invitations')->assertStatus(303)->assertSessionHasNoErrors();

        expect($move->refresh()->status)->toBe('declined')->and(AccessFixtures::notices($holder, 'accounts.invitation_declined'))->toBe(1);
        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toBe(__(OAM_ENDED));
    });
});

describe('a clean move', function (): void {
    it('gives the young person their record, row by row, and moves nothing from the sign-up profile', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        PersonAllergy::factory()->create(['person_id' => $child->id, 'recorded_by' => $holder->id]);
        [$young, $signUp] = OwnMoveFixtures::young();
        DB::table('persons')->where('id', $signUp->id)->update(['upazila_id' => AccountsFlowsFixtures::upazila(), 'blood_group' => 'A+']);
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $signUpConsents = ConsentFixtures::rows($signUp->id)->pluck('id')->all();
        $this->clock->advance('1 hour');
        $now = CarbonImmutable::now();

        OwnMoveFixtures::accept($young, $move)->assertStatus(303)->assertSessionHasNoErrors()->assertRedirect('/app/family/stay');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        // The record: the same person, now with a login; what the family wrote is still in it.
        $child->refresh();
        expect($child->user_id)->toBe($young->id)
            ->and($child->own_account_moved_at?->equalTo($now))->toBeTrue()
            ->and([$child->display_name, $child->deleted_at, $child->erased_at])->toBe(['Farid', null, null])
            ->and(PersonAllergy::query()->where('person_id', $child->id)->count())->toBe(1);
        // The sign-up profile: a tombstone without a login, its consent rows kept as they were.
        $signUp->refresh();
        expect([$signUp->user_id, $signUp->display_name, $signUp->birth_date, $signUp->upazila_id, $signUp->blood_group])->toBe([null, 'Merged profile', null, null, null])
            ->and($signUp->erased_at?->equalTo($now))->toBeTrue()
            ->and(ConsentFixtures::rows($signUp->id)->pluck('id')->all())->toBe($signUpConsents);
        // The family: the dependant row has ended, nobody else's.
        $row = FamilyMember::query()->where('person_id', $child->id)->sole();
        expect([$row->member_role, $row->left_at?->equalTo($now)])->toBe(['dependant', true])
            ->and(FamilyMember::query()->where('family_group_id', $group->id)->whereNull('left_at')->pluck('member_role')->all())->toBe(['holder']);
        // The consent of the young person, on the record that is theirs now.
        $given = ConsentFixtures::rows($child->id)->where('given_by_user_id', $young->id)->values();
        expect($given->map(fn (object $line): array => [$line->key, $line->action, $line->context, $line->locale])->sort()->values()->all())
            ->toBe([['signup_optional', 'withdrawn', 'signup', 'en'], ['signup_required', 'given', 'signup', 'en']])
            ->and(app(ConsentStatus::class)->allows($child->id, 'offers'))->toBeFalse()
            ->and(app(ConsentStatus::class)->isCurrent($young->refresh()))->toBeTrue();
        // The invitation, the log of the tombstone, the audit trail and the notice.
        expect([$move->refresh()->status, $move->accepted_user_id])->toBe(['accepted', $young->id]);
        $log = DB::table('deletion_logs')->sole();
        expect([$log->data_type, $log->record_id, $log->person_id, $log->method, $log->trigger, $log->rule_key, $log->rule_value, $log->files_deleted])
            ->toBe(['persons', $signUp->id, $signUp->id, 'tombstoned', 'data_rights', 'accounts.own_account_move', $move->id, 0])
            ->and(AccessFixtures::audits('own_account_move.done'))->toHaveCount(1)
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_move_done'))->toBe(1);
    });

    it('ends everything the family had on the record: access, shares, caregivers, waiting invitations, requests and copies', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma] = OwnMoveFixtures::manager($group);
        $nurse = RightsFixtures::caregiver($child);
        PeopleFixtures::share($child, $salma, ['bookings']);
        $care = AccountInvitation::factory()->caregiver()->create(['person_id' => $child->id, 'invited_by' => $salma->id]);
        $asked = DataRightsRequest::factory()->create(['person_id' => $child->id, 'requested_by' => $salma->id, 'type' => 'correction', 'status' => 'received']);
        [$export] = RightsFixtures::export($holder, $child);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $this->clock->advance('3 days');

        OwnMoveFixtures::accept($young, $move)->assertStatus(303)->assertSessionHasNoErrors();

        app()->forgetScopedInstances();
        foreach ([$holder, $salma, $nurse] as $was) {
            expect(app(PersonAccess::class)->anyBasis($was, $child->id))->toBeNull()
                ->and(app(PersonAccess::class)->basis($was, $child->id, Scope::RemovedRecord))->toBeNull();
        }
        expect(AccessGrant::query()->where('person_id', $child->id)->whereNull('revoked_at')->count())->toBe(0)
            ->and(CaregiverLink::query()->where('person_id', $child->id)->pluck('status')->all())->toBe(['revoked'])
            ->and(AccessFixtures::notices($nurse, 'accounts.caregiver_link_ended'))->toBe(1)
            ->and($care->refresh()->status)->toBe('cancelled')
            ->and($asked->refresh()->status)->toBe('cancelled')
            ->and(AccessFixtures::notices($salma, 'accounts.own_account_move_done'))->toBe(1);
        // The copy the parent asked for: no address of it opens any more.
        PeopleFixtures::web($holder->refresh(), stepUp: true);
        PeopleFixtures::visit("/app/data-requests/{$export->id}/download")->assertNotFound();
        expect(in_array(PeopleFixtures::visit("/app/people/{$child->id}")->status(), [403, 404], true))->toBeTrue();
        // The roles follow: Karim and Salma are still a family, the nurse cares for nobody.
        $holds = fn (User $user, string $code): bool => DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $user->id)->where('code', $code)->whereNull('revoked_at')->exists();
        expect([$holds($holder, 'FAD'), $holds($salma, 'FAD'), $holds($nurse, 'CG'), $holds($young, 'FAD')])->toBe([true, true, false, false]);
    });

    it('takes the family role from a parent who is alone now', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();

        OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young))->assertSessionHasNoErrors();

        expect(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $holder->id)->where('code', 'FAD')->whereNull('revoked_at')->exists())->toBeFalse();
    });

    it('keeps what a doctor was given for the child: only the family and its caregivers lose the record', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        $doctor = AccessGrant::factory()->create(['person_id' => $child->id, 'source' => 'doctor_share', 'grantee_type' => 'doctor', 'grantee_id' => (string) Str::uuid7(), 'scope' => 'consults', 'valid_until' => CarbonImmutable::now()->addDays(30), 'granted_by' => $holder->id]);
        [$young] = OwnMoveFixtures::young();

        OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young))->assertSessionHasNoErrors();

        expect($doctor->refresh()->revoked_at)->toBeNull();
    });

    it('opens the record for the young person at once, and only once', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();

        PeopleFixtures::web($young->refresh());
        [, $props] = PeopleFixtures::page('/app/account');
        expect($props['person']['personId'])->toBe($child->id);
        $after = OwnMoveFixtures::state();
        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toBe(__(OAM_ENDED))
            ->and(OwnMoveFixtures::state())->toBe($after);
    });
});

describe('the consent of the young person', function (): void {
    it('is needed for the required text, in the versions the page showed, both of them', function (array $change, string $words): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $before = OwnMoveFixtures::state();

        $answer = OwnMoveFixtures::accept($young, $move, $change);

        expect(oamError($answer))->toBe(__($words))->and(OwnMoveFixtures::state())->toBe($before);
    })->with([
        'no tick' => [['ticks' => ['signup_optional' => true]], 'accounts_errors.consent_tick_required'],
        'an old version' => [['versions' => ['signup_required' => 0, 'signup_optional' => 1]], 'accounts_errors.consent_text_changed'],
        // Without it the parent's yes to offers would live on as the young person's.
        'the optional text left out' => [['versions' => ['signup_required' => 1]], 'accounts_errors.consent_text_changed'],
    ]);

    it('goes on when somebody wrote to the contact page with the number of the young person, and leaves that message as it is', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $message = ContactMessage::factory()->create(['phone_enc' => $young->phone_enc]);
        $row = fn (): string => (string) DB::scalar('SELECT to_jsonb(m)::text FROM contact_messages m WHERE id = ?', [$message->id]);
        $before = $row();

        OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young))->assertSessionHasNoErrors();

        expect($child->refresh()->user_id)->toBe($young->id)->and($row())->toBe($before)->toContain($message->id);
    });

    it('carries the own yes to offers when it is ticked', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();

        OwnMoveFixtures::accept($young, OwnMoveFixtures::started($holder, $child, $young), ['ticks' => ['signup_required' => true, 'signup_optional' => true]])->assertSessionHasNoErrors();

        expect(app(ConsentStatus::class)->allows($child->id, 'offers'))->toBeTrue();
    });
});

/** The map of the person data with these rows in place of those of the later work packages. @param array<string, array<string, mixed>> $rows */
function oamMap(array $rows): void
{
    $map = require database_path('data/person-data-map.php');
    $map['rows'] = [...array_filter($map['rows'], fn (array $row): bool => $row['owner_wp'] === 'WP-08'), ...$rows];
    $path = (string) tempnam(sys_get_temp_dir(), 'oam');
    file_put_contents($path, '<?php return '.var_export($map, true).';');
    $planted = new PersonDataMap($path);
    $planted->rows();
    unlink($path);
    app()->bind(PersonDataMap::class, fn (): PersonDataMap => $planted);
}

/** Puts one thing in the way of the move. */
function oamObstacle(string $what, User $holder, Person $child, User $young, Person $signUp): void
{
    $stranger = fn (): array => PeopleFixtures::patient('Stranger');
    match ($what) {
        'identity' => PersonIdentity::factory()->create(['person_id' => $signUp->id]),
        'allergy' => PersonAllergy::factory()->create(['person_id' => $signUp->id, 'recorded_by' => $young->id]),
        'condition' => PersonCondition::factory()->create(['person_id' => $signUp->id, 'recorded_by' => $young->id]),
        'hidden item' => PrivacyRule::factory()->create(['person_id' => $signUp->id]),
        'hidden from them' => PrivacyRule::factory()->create(['person_id' => $stranger()[1]->id, 'hidden_from_user_id' => $young->id]),
        'has a caregiver' => CaregiverLink::factory()->active()->create(['person_id' => $signUp->id, 'caregiver_user_id' => $stranger()[0]->id, 'invited_by' => $young->id]),
        'is a caregiver' => CaregiverLink::factory()->active()->create(['person_id' => $stranger()[1]->id, 'caregiver_user_id' => $young->id, 'invited_by' => $holder->id]),
        'an ended caregiver link' => DB::table('caregiver_links')->where('id', CaregiverLink::factory()->active()->create(['person_id' => $stranger()[1]->id, 'caregiver_user_id' => $young->id, 'invited_by' => $holder->id])->id)
            ->update(['status' => 'revoked', 'revoked_at' => now(), 'ended_by' => $young->id]),
        'shares something' => PeopleFixtures::share($signUp, $stranger()[0], ['bookings']),
        'was given something' => PeopleFixtures::share($stranger()[1], $young, ['bookings']),
        'an old request' => DataRightsRequest::factory()->create(['person_id' => $signUp->id, 'requested_by' => $young->id, 'type' => 'correction', 'status' => 'cancelled']),
        'an export' => ErasureFixtures::exportJob($signUp, $young, 'expired'),
        'invited a caregiver' => AccountInvitation::factory()->caregiver()->create(['person_id' => $signUp->id, 'invited_by' => $young->id, 'status' => 'cancelled']),
        'a file' => ErasureFixtures::file($signUp, 'vault'),
        'a perk' => DB::table('invite_codes')->insert(['id' => (string) Str::uuid7(), 'user_id' => $young->id, 'code' => 'FARID123']),
        'a booking' => Booking::factory()->create(['person_id' => $signUp->id, 'status' => 'completed']),
        'a booking with words' => Booking::factory()->create(['person_id' => $signUp->id, 'status' => 'cancelled', 'cancel_reason' => 'They rang us']),
        'cancelled a booking' => Booking::factory()->create(['person_id' => $stranger()[1]->id, 'status' => 'cancelled', 'cancelled_by' => $young->id]),
        // On the basket of somebody else: only the request names them.
        'asked for money back' => RefundRequest::factory()->create(['checkout_id' => Checkout::factory(), 'asked_by' => $young->id, 'for_user_id' => $stranger()[0]->id]),
        'paid for somebody, with a note of the office' => Payment::factory()->create(['checkout_id' => Checkout::factory()->create(['person_id' => $stranger()[1]->id, 'payer_user_id' => $young->id])->id, 'hold_note' => 'They rang us']),
        'a decision about their money' => MoneyApproval::factory()->create(['beneficiary_user_id' => $young->id]),
        'another birth date' => DB::table('persons')->where('id', $signUp->id)->update(['birth_date' => '2010-05-02']),
        'a hold on the child' => LegalHold::factory()->create(['person_id' => $child->id]),
        'a hold on the login' => LegalHold::factory()->create(['person_id' => $signUp->id]),
        'child asked' => DeletionFixtures::asked($child, $holder),
        'starter asked' => DeletionFixtures::asked(Person::query()->where('user_id', $holder->id)->sole(), $holder),
        'login asked' => DeletionFixtures::asked($signUp, $young),
        'both too young' => DB::table('persons')->whereIn('id', [$child->id, $signUp->id])->update(['birth_date' => '2011-01-16']),
    };
}

describe('the accept is refused, and changes nothing', function (): void {
    it('unless the login that answers is empty and nothing stands against either person', function (string $what, string $reason): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young, $signUp] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        oamObstacle($what, $holder, $child, $young, $signUp);
        app()->forgetScopedInstances();
        $before = OwnMoveFixtures::state();

        $answer = OwnMoveFixtures::accept($young, $move);

        // One sentence for all of them: the reason is for operations. The invitation stays, and the family hears that it failed.
        expect(oamError($answer))->toBe(__(OAM_REFUSED))
            ->and(OwnMoveFixtures::state())->toBe($before)
            ->and(OwnMoveFixtures::refusedFor())->toBe($reason)
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_move_refused'))->toBe(1);
    })->with([
        ['another birth date', 'birth_date_differs'],
        ['identity', 'login_not_empty'], ['allergy', 'login_not_empty'], ['condition', 'login_not_empty'], ['hidden item', 'login_not_empty'], ['hidden from them', 'login_not_empty'],
        ['has a caregiver', 'login_not_empty'], ['is a caregiver', 'login_not_empty'], ['an ended caregiver link', 'login_not_empty'],
        ['shares something', 'login_not_empty'], ['was given something', 'login_not_empty'],
        ['an old request', 'login_not_empty'], ['an export', 'login_not_empty'], ['invited a caregiver', 'login_not_empty'], ['login asked', 'login_not_empty'],
        ['a file', 'login_used_elsewhere'], ['a perk', 'login_used_elsewhere'],
        ['a booking', 'login_used_elsewhere'], ['a booking with words', 'login_used_elsewhere'], ['cancelled a booking', 'login_used_elsewhere'], ['asked for money back', 'login_used_elsewhere'],
        ['paid for somebody, with a note of the office', 'login_used_elsewhere'], ['a decision about their money', 'login_used_elsewhere'],
        ['a hold on the child', 'legal_hold'], ['a hold on the login', 'legal_hold'],
        ['child asked', 'deletion_open'], ['starter asked', 'deletion_open'],
        ['both too young', 'not_at_the_age'],
    ]);

    it('passes over a column of words only beside a key to the person or the login that every row has and that is asked; every doubt is a no', function (array $columns, bool $isTheirs, ?string $reason): void {
        // Before anybody is made: PostgreSQL makes no key to a table with checks still open.
        DB::statement('CREATE UNIQUE INDEX oam_pair ON users (id, account_kind)');
        DB::statement('CREATE TABLE oam_planted (id uuid PRIMARY KEY, person_id uuid NOT NULL REFERENCES persons (id), some_user_id uuid, booking_id uuid, words text,
            login_id uuid NOT NULL REFERENCES users (id), maybe_id uuid REFERENCES users (id), loose_id uuid NOT NULL, first_id uuid NOT NULL REFERENCES oam_planted (id),
            half_id uuid NOT NULL, half_kind text, FOREIGN KEY (half_id, half_kind) REFERENCES users (id, account_kind))');
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young, $signUp] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $id = (string) Str::uuid7();
        DB::table('oam_planted')->insert(['id' => $id, 'first_id' => $id, 'person_id' => $child->id, 'some_user_id' => $isTheirs ? $young->id : $holder->id, 'words' => 'x',
            'login_id' => $isTheirs ? $young->id : $holder->id, 'maybe_id' => $holder->id, 'loose_id' => $holder->id, 'half_id' => $holder->id]);
        $rows = [];
        foreach ($columns as $column => $row) {
            $rows["oam_planted.{$column}"] = ['subject' => 'person', 'export' => 'none: planted', 'erase' => 'delete', 'owner_wp' => 'WP-99', 'implemented' => false, ...$row];
        }
        oamMap($rows);

        OwnMoveFixtures::accept($young, $move);

        expect(OwnMoveFixtures::refusedFor())->toBe($reason)
            ->and($child->refresh()->user_id)->toBe($reason === null ? $young->id : null);
    })->with([
        'words beside the person' => [['person_id' => [], 'words' => ['erase' => 'anonymise:words']], false, null],
        // Asked like every id, not passed over: only this column names the login.
        'an id that a deletion empties' => [['person_id' => [], 'some_user_id' => ['erase' => 'anonymise:some_user_id']], true, 'login_used_elsewhere'],
        'words with another rule' => [['person_id' => [], 'words' => []], false, 'login_used_elsewhere'],
        'words with more in the rule' => [['person_id' => [], 'words' => ['erase' => 'anonymise:words,note']], false, 'login_used_elsewhere'],
        'a column the database does not have' => [['person_id' => [], 'gone' => ['erase' => 'anonymise:gone']], false, 'login_used_elsewhere'],
        'words beside a booking only' => [['booking_id' => [], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside a person who is not asked: WP-08' => [['person_id' => ['owner_wp' => 'WP-08'], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside a person who is not asked: a login' => [['person_id' => ['subject' => 'user'], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside a login that every row has' => [['login_id' => [], 'words' => ['erase' => 'anonymise:words']], false, null],
        'words beside their own login' => [['login_id' => [], 'words' => ['erase' => 'anonymise:words']], true, 'login_used_elsewhere'],
        'words beside a login that a row may lack' => [['maybe_id' => [], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside an id that is no key to a login' => [['loose_id' => [], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside a key that every row has, but to another table' => [['first_id' => [], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside half of a key, which holds nothing while the other half is empty' => [['half_id' => [], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words beside a login that is not asked: WP-08' => [['login_id' => ['owner_wp' => 'WP-08'], 'words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        'words alone' => [['words' => ['erase' => 'anonymise:words']], false, 'login_used_elsewhere'],
        // Kept with its row until its years are over: the row is found by whoever it is about.
        'a kept column beside the person' => [['person_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, null],
        'a kept column beside a login that every row has' => [['login_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, null],
        'a kept column beside their own login' => [['login_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], true, 'login_used_elsewhere'],
        'a kept column alone' => [['words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
        'a kept column beside a booking only' => [['booking_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
        'a kept column beside a login that a row may lack' => [['maybe_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
        'a kept column beside an id that is no key to a login' => [['loose_id' => [], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
        'a kept column beside a person who is not asked: WP-08' => [['person_id' => ['owner_wp' => 'WP-08'], 'words' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
        'a kept column the database does not have' => [['person_id' => [], 'gone' => ['erase' => 'keep_until_retention:retention.operations.years']], false, 'login_used_elsewhere'],
    ]);

    it('does not see a login in a column without a row in the map, and the test of the map names that column', function (): void {
        // Before anybody is made: PostgreSQL makes no key to a table with checks still open.
        DB::statement('CREATE TABLE oam_planted (id uuid PRIMARY KEY, login_id uuid NOT NULL REFERENCES users (id), second_id uuid NOT NULL REFERENCES users (id), words text)');
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        DB::table('oam_planted')->insert(['id' => (string) Str::uuid7(), 'login_id' => $holder->id, 'second_id' => $young->id, 'words' => 'x']);
        $row = ['subject' => 'person', 'export' => 'none: planted', 'erase' => 'delete', 'owner_wp' => 'WP-99', 'implemented' => false];
        oamMap(['oam_planted.login_id' => $row, 'oam_planted.words' => ['erase' => 'anonymise:words'] + $row]);

        OwnMoveFixtures::accept($young, $move);

        // The same question PersonDataMapTest asks of the real map, where the answer has to be none.
        expect(OwnMoveFixtures::refusedFor())->toBeNull()
            ->and(app(PersonDataMap::class)->unmappedForeignKeys())->toContain('oam_planted.second_id')->not->toContain('oam_planted.login_id');
    });

    it('passes over the words of the office about a payer only when the column that finds the payer is asked', function (array $columns, ?string $reason): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $real = (new PersonDataMap)->rows();
        $rows = [];
        foreach ($columns as $column => $row) {
            $rows[$column] = [...$real[$column], ...$row];
        }
        oamMap($rows);

        OwnMoveFixtures::accept($young, $move);

        expect(OwnMoveFixtures::refusedFor())->toBe($reason);
    })->with([
        // What somebody typed on the public contact page: no row of it is known to be of anybody.
        'a message of the contact page' => [array_fill_keys(['contact_messages.name_enc', 'contact_messages.phone_enc', 'contact_messages.phone_hash', 'contact_messages.email_enc', 'contact_messages.body_enc'], []), null],
        'a message of the contact page beside words alone' => [['contact_messages.body_enc' => [], 'payments.hold_note' => []], 'login_used_elsewhere'],
        'a payment beside its basket' => [['payments.hold_note' => [], 'checkouts.payer_user_id' => []], null],
        'a payment alone' => [['payments.hold_note' => []], 'login_used_elsewhere'],
        'a payment beside its basket, which is not asked' => [['payments.hold_note' => [], 'checkouts.payer_user_id' => ['owner_wp' => 'WP-08']], 'login_used_elsewhere'],
        'a refund beside the one it was for only' => [['refunds.rule_snapshot' => [], 'checkouts.person_id' => []], 'login_used_elsewhere'],
        'a decision beside whom it is about' => [['money_approvals.reason' => [], 'money_approvals.beneficiary_user_id' => []], null],
        // What the map finds through other tables is passed over only when a deletion empties it, never when it is kept.
        'a kept note of a payment beside its basket' => [['payments.hold_note' => ['erase' => 'keep_until_retention:retention.operations.years'], 'checkouts.payer_user_id' => []], 'login_used_elsewhere'],
        'a kept decision beside whom it is about, who may be nobody' => [['money_approvals.reason' => ['erase' => 'keep_until_retention:retention.operations.years'], 'money_approvals.beneficiary_user_id' => []], 'login_used_elsewhere'],
        'a decision alone' => [['money_approvals.reason' => []], 'login_used_elsewhere'],
        'a difference beside the basket and the account of a wallet' => [['money_differences.note' => [], 'checkouts.payer_user_id' => [], 'ledger_accounts.owner_id' => []], null],
        'a line of the bank beside the basket and the wallet money' => [['settlement_rows.resolution_note' => [], 'checkouts.payer_user_id' => [], 'wallet_payouts.user_id' => []], null],
        'a difference beside the basket only' => [['money_differences.note' => [], 'checkouts.payer_user_id' => []], 'login_used_elsewhere'],
        // The number stays with the login through the move, and with it what waits for that number.
        'an invitation into a call beside its consult' => [['call_invites.phone_hash' => [], 'call_invites.phone_last3' => [], 'consults.person_id' => []], null],
        'an invitation into a call alone' => [['call_invites.phone_hash' => []], 'login_used_elsewhere'],
        'a difference with another rule' => [['money_differences.note' => ['erase' => 'delete'], 'checkouts.payer_user_id' => [], 'ledger_accounts.owner_id' => []], 'login_used_elsewhere'],
    ]);

    it('asks the database about all tables at once, however many of them hold words', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young, $signUp] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $asked = [];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            if (preg_match('/information_schema|pg_constraint|AS used/', $query->sql) === 1) {
                $asked[] = $query->sql;
            }
        });

        $reason = app(OwnAccountRefusals::class)->ofAccept($move, $child->refresh(), $signUp->refresh(), $young, Person::query()->where('user_id', $holder->id)->sole());

        // What the columns are, at most one more for the keys, and the question itself. bookings and refund_requests hold words.
        expect($reason)->toBeNull()->and(count($asked))->toBeGreaterThan(1)->toBeLessThanOrEqual(3);
    });

    it('when a parent typed their own number: neither profile changes', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma] = OwnMoveFixtures::manager($group);
        // Karim types the number of Salma, on the phone the family shares.
        $move = OwnMoveFixtures::started($holder, $child, $salma);
        $this->clock->advance('3 days');
        $before = OwnMoveFixtures::state();

        expect(oamError(OwnMoveFixtures::accept($salma, $move)))->toBe(__(OAM_REFUSED))
            ->and(OwnMoveFixtures::state())->toBe($before)->and(OwnMoveFixtures::refusedFor())->toBe('login_has_family');
    });

    it('when the login was in a family once, and when it holds one now', function (string $row): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young, $signUp] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        if ($row === 'holds') {
            PeopleFixtures::group($signUp);
        } else {
            [, , $other] = RightsFixtures::family('Rahim');
            PeopleFixtures::adult($other, $signUp)->forceFill(['left_at' => now()])->save();
        }

        expect(oamError(OwnMoveFixtures::accept($young->refresh(), $move)))->toBe(__(OAM_REFUSED))->and(OwnMoveFixtures::refusedFor())->toBe('login_has_family');
    })->with(['holds', 'left']);

    it('tells the managers once an invitation, and works again once the reason is gone', function (): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young, $signUp] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $allergy = PersonAllergy::factory()->create(['person_id' => $signUp->id, 'recorded_by' => $young->id]);

        OwnMoveFixtures::accept($young, $move);
        $this->clock->advance('5 minutes');
        OwnMoveFixtures::accept($young, $move);
        expect(AccessFixtures::notices($holder, 'accounts.own_account_move_refused'))->toBe(1)
            ->and(AccessFixtures::audits('own_account_move.refused'))->toHaveCount(2)
            ->and(PeopleFixtures::notice('accounts.own_account_move_refused')->body_enc)->toContain('Farid')->not->toContain('allerg');

        $allergy->delete();
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();
        expect($child->refresh()->user_id)->toBe($young->id);
    });

    it('when the one who started may not start it any more', function (string $why): void {
        [$holder, $own, $group, $child] = OwnMoveFixtures::family();
        [$salma, $person] = OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($salma, $child, $young);
        $this->clock->advance('3 days');
        match ($why) {
            'left' => DB::table('family_members')->where('person_id', $person->id)->update(['left_at' => now()]),
            'no right' => DB::table('family_members')->where('person_id', $person->id)->update(['can_manage_dependants' => false]),
            'locked' => DB::table('users')->where('id', $salma->id)->update(['status' => 'locked']),
            'switched off' => DeletionFixtures::off($person, $salma),
            'child removed' => RightsFixtures::remove($holder, $group, $child),
            'child off' => DeletionFixtures::off($child, $holder),
        };
        $before = OwnMoveFixtures::state();

        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toBe(__(OAM_ENDED))
            ->and(OwnMoveFixtures::state())->toBe($before);
    })->with(['left', 'no right', 'locked', 'switched off', 'child removed', 'child off']);

    it('after its days, and after a cancel', function (string $why): void {
        [$holder, , , $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        if ($why === 'late') {
            $this->clock->advance('7 days');
        } else {
            PeopleFixtures::form('delete', "/app/people/{$child->id}/own-account/{$move->id}")->assertStatus(303)->assertSessionHasNoErrors();
        }

        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toBe(__(OAM_ENDED))->and($child->refresh()->user_id)->toBeNull();
    })->with(['late', 'cancelled']);
});

describe('the waiting time', function (): void {
    it('lets the young person accept from the third day on, to the second', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $this->clock->advance('259199 seconds');
        $before = OwnMoveFixtures::state();

        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toContain('18/01/2027')->and(OwnMoveFixtures::state())->toBe($before)
            // Waiting is no refusal: nobody is told of it.
            ->and(AccessFixtures::notices($holder, 'accounts.own_account_move_refused'))->toBe(0);

        $this->clock->advance('1 second');
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();
        expect($child->refresh()->user_id)->toBe($young->id);
    });

    it('starts anew for a manager who came in meanwhile: the notice, the full wait, and the days to accept after it', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $this->clock->advance('2 days');
        [$salma, $person] = OwnMoveFixtures::manager($group);

        // The first look at it tells them, whatever let them in.
        expect(oamError(OwnMoveFixtures::accept($young, $move)))->toContain('20/01/2027')
            ->and(AccessFixtures::notices($salma, 'accounts.own_account_move_started'))->toBe(1)
            ->and($move->refresh()->expires_at->equalTo(CarbonImmutable::now()->addDays(10)))->toBeTrue()
            ->and($child->refresh()->user_id)->toBeNull();
        $this->clock->advance('2 days');
        OwnMoveFixtures::accept($young, $move);
        expect($child->refresh()->user_id)->toBeNull()->and(AccessFixtures::notices($salma, 'accounts.own_account_move_started'))->toBe(1);
        $this->clock->advance('1 day');
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();
        expect($child->refresh()->user_id)->toBe($young->id);
    });

    it('keeps the holder from removing a manager who can still object, until their days are over', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [, $person] = OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        $this->clock->advance('259199 seconds');

        // Until when, and what the holder can do instead: the page says both.
        $answer = oamRemove($holder, $group, $person)->assertStatus(409)->assertJsonPath('code', 'own_account_move_waiting');
        expect((string) $answer->json('detail'))->toContain('18/01/2027')->toContain('Cancel')
            ->and(FamilyMember::query()->where('person_id', $person->id)->whereNull('left_at')->exists())->toBeTrue();
        OwnMoveFixtures::accept($young, $move);
        expect($child->refresh()->user_id)->toBeNull();

        $this->clock->advance('1 second');
        oamRemove($holder, $group, $person)->assertNoContent();
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();
        expect($child->refresh()->user_id)->toBe($young->id);
    });

    it('lets go of an adult who leaves by themself, who started the move, who manages nobody, or whose move is over', function (string $why): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$salma, $person] = OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($why === 'started it' ? $salma : $holder, $child, $young);
        match ($why) {
            'manages nobody' => DB::table('family_members')->where('person_id', $person->id)->update(['can_manage_dependants' => false]),
            'cancelled' => $move->forceFill(['status' => 'cancelled'])->save(),
            'expired' => $move->forceFill(['expires_at' => CarbonImmutable::now()])->save(),
            default => null,
        };

        oamRemove($why === 'leaves' ? $salma : $holder, $group, $person)->assertNoContent();

        expect(FamilyMember::query()->where('person_id', $person->id)->whereNull('left_at')->exists())->toBeFalse();
        if ($why === 'started it') {
            expect(oamError(OwnMoveFixtures::accept($young, $move)))->toBe(__(OAM_ENDED))->and($child->refresh()->user_id)->toBeNull();
        }
    })->with(['leaves', 'started it', 'manages nobody', 'cancelled', 'expired']);

    it('keeps a manager who was not told yet, and also after the family was handed over', function (): void {
        [$holder, $own, $group, $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        OwnMoveFixtures::started($holder, $child, $young);
        // Came in without a word: nobody has told them, so their days have not begun.
        [$salma, $person] = OwnMoveFixtures::manager($group);

        oamRemove($holder, $group, $person)->assertStatus(409)->assertJsonPath('code', 'own_account_move_waiting');

        // Whoever holds the family now is held to the same; who started the move may be removed.
        PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/holder", ['member_id' => FamilyMember::query()->where('person_id', $person->id)->value('id')], RightsFixtures::making($holder, stepUp: true))->assertOk();
        [, $karim] = OwnMoveFixtures::manager($group, 'Karim Bhai');
        oamRemove($salma, $group, $karim)->assertStatus(409)->assertJsonPath('code', 'own_account_move_waiting');
        oamRemove($salma, $group, $own)->assertNoContent();
    });

    it('tells a new adult the moment they accept to join, so the wait runs from that day', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        [$salma] = PeopleFixtures::patient('Salma Ali');
        $sent = PeopleFixtures::api('POST', "/api/v1/families/{$group->id}/invitations", ['phone' => $salma->phone_enc, 'confirmed' => true, 'relationship' => 'spouse',
            'agreed' => true, 'dependants' => [(string) DB::table('family_members')->where('person_id', $child->id)->value('id')]], RightsFixtures::making($holder, stepUp: true))->assertCreated()->json();
        $this->clock->advance('1 day');

        PeopleFixtures::api('POST', "/api/v1/family-invitations/{$sent['id']}/accept", ['code' => $sent['code'], 'ticks' => ['family_membership' => true], 'versions' => ['family_membership' => 1]], RightsFixtures::making($salma))->assertOk();

        expect(AccessFixtures::notices($salma, 'accounts.own_account_move_started'))->toBe(1)
            ->and($move->refresh()->expires_at->equalTo(CarbonImmutable::now()->addDays(10)))->toBeTrue();
        PeopleFixtures::web($young);
        expect(PeopleFixtures::page('/app/invitations')[1]['invitations'][0]['acceptFrom'])->toBe(PeopleLists::iso(CarbonImmutable::now()->addDays(3)));
        $this->clock->advance('3 days');
        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();
        expect($child->refresh()->user_id)->toBe($young->id);
    });

    it('ends with the last other manager: then nobody is left who could object', function (): void {
        [$holder, , $group, $child] = OwnMoveFixtures::family();
        [, $person] = OwnMoveFixtures::manager($group);
        [$young] = OwnMoveFixtures::young();
        $move = OwnMoveFixtures::started($holder, $child, $young);
        DB::table('family_members')->where('person_id', $person->id)->update(['left_at' => now()]);

        OwnMoveFixtures::accept($young, $move)->assertSessionHasNoErrors();

        expect($child->refresh()->user_id)->toBe($young->id);
    });
});
