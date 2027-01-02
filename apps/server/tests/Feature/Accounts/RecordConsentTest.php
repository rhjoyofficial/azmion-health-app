<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTarget;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\ActingFor;
use Tests\Support\ConsentFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decision 23: ONE consent writer for every module, `Consent\RecordConsent`. It takes only a published
 * patient text, lets only the person, a family manager of a dependant, or a caregiver with `consult_on_behalf` (for a
 * consult, by the caregiver method) give it, and writes one append-only row with the device and an audit row
 * `consent.given` / `consent.withdrawn`. WP-07's sign-up ticks go through it.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A family: the holder, a dependant, and what RecordConsent needs to write for the dependant. @return array{0: User, 1: Person, 2: Person} */
function rcFamily(): array
{
    [$holder, $own] = PeopleFixtures::patient();
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own));

    return [$holder->refresh(), $own, $child];
}

/** A consult of $person (its booking with it), for a consent row that names one. */
function rcConsult(Person $person): string
{
    $booking = Booking::factory()->create(['person_id' => $person->id]);

    return Consult::factory()->create(['booking_id' => $booking->id, 'person_id' => $person->id])->id;
}

/** What a refused call threw: 404, or the problem code of an AccountsProblem. */
function rcRefusal(Closure $call): string|int|null
{
    try {
        $call();
    } catch (NotFoundHttpException) {
        return 404;
    } catch (AccountsProblem $e) {
        return $e->problem;
    }

    return null;
}

it('writes one row for the person themself, with the text, the device and the time, and an audit row consent.given', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $device = FactorsFixtures::device($user);
    app(AuditContext::class)->setDeviceSessionId($device->id);
    $document = ConsentFixtures::document('family_membership');
    $before = DB::table('consent_records')->count();
    $this->clock->set('2027-01-15 06:00:01.123456');

    $record = app(RecordConsent::class)->handle($person->id, $document, 'given', 'in_app_tick', 'family', $user);

    $row = ConsentFixtures::last($person->id);
    expect(DB::table('consent_records')->count())->toBe($before + 1)
        ->and($row->id)->toBe($record->id)
        ->and([$row->person_id, $row->given_by_user_id, $row->method, $row->action, $row->context, $row->consent_document_id])
        ->toBe([$person->id, $user->id, 'in_app_tick', 'given', 'family', $document->id])
        ->and([$row->purpose, $row->consult_id, $row->target_type, $row->target_id, $row->proof_ref, $row->recording_offset_ms])
        ->toBe([null, null, null, null, null, null])
        ->and($row->device_session_id)->toBe($device->id)
        // The app's own clock, with its microseconds (the query builder would drop them).
        ->and((string) $row->recorded_at)->toStartWith('2027-01-15 06:00:01.123456');

    $audits = AccessFixtures::audits('consent.given');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->subject_id)->toBe($record->id)
        ->and($audits[0]->actor_user_id)->toBe($user->id)
        ->and($audits[0]->acting_for_person_id)->toBeNull()
        ->and(json_decode((string) $audits[0]->after, true))->toMatchArray(['version' => 1, 'action' => 'given'])
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([]);
});

it('writes a withdrawal with the audit row consent.withdrawn', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);

    app(RecordConsent::class)->handle($person->id, ConsentFixtures::document('signup_optional'), 'withdrawn', 'in_app_tick', 'settings', $user);

    expect(ConsentFixtures::last($person->id)->action)->toBe('withdrawn')
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1)
        ->and(AccessFixtures::audits('consent.given'))->toBe([]);
});

it('lets a family manager give it for a dependant, and the audit row says for whom', function (): void {
    [$holder, , $child] = rcFamily();
    ConsentFixtures::actor($holder);

    app(RecordConsent::class)->handle($child->id, ConsentFixtures::document('signup_required'), 'given', 'in_app_tick', 'reconsent', $holder);

    $row = ConsentFixtures::last($child->id);
    expect([$row->person_id, $row->given_by_user_id, $row->context])->toBe([$child->id, $holder->id, 'reconsent']);
    ActingFor::assertAuditedActingFor($child->id, 'consent.given');
});

it('names one purpose of the text, and refuses a purpose the text does not have', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $document = ConsentFixtures::document('signup_required');

    app(RecordConsent::class)->handle($person->id, $document, 'withdrawn', 'in_app_tick', 'settings', $user, purpose: 'ai_listening');
    expect(ConsentFixtures::last($person->id)->purpose)->toBe('ai_listening');

    $before = DB::table('consent_records')->count();
    expect(rcRefusal(fn () => app(RecordConsent::class)->handle($person->id, $document, 'withdrawn', 'in_app_tick', 'settings', $user, purpose: 'offers')))
        ->toBe('consent_document_refused')
        ->and(DB::table('consent_records')->count())->toBe($before);
});

it('keeps what the consent is for: the target and the consult', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $target = (string) Str::uuid7();
    $consult = rcConsult($person);

    app(RecordConsent::class)->handle($person->id, ConsentFixtures::document('caregiver_link'), 'given', 'in_app_tick', 'caregiver_link', $user,
        target: new ConsentTarget('account_invitation', $target));
    $row = ConsentFixtures::last($person->id);
    expect([$row->target_type, $row->target_id])->toBe(['account_invitation', $target]);

    $this->clock->advance('1 second');
    app(RecordConsent::class)->handle($person->id, ConsentFixtures::document('signup_required'), 'given', 'in_app_tick', 'consult', $user, consultId: $consult);
    expect(ConsentFixtures::last($person->id)->consult_id)->toBe($consult);
});

it('refuses a text that is not published, and a text that is not for patients', function (string $case, string $problem): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $document = match ($case) {
        'draft' => ConsentDocument::factory()->create(['key' => 'family_membership', 'version' => 2, 'signup_tick' => null, 'purposes' => ['sharing']]),
        'retired' => (function (): ConsentDocument {
            $old = ConsentFixtures::document('signup_required');
            AccountsFlowsFixtures::publishNewVersion('signup_required');

            return $old->refresh();
        })(),
        'doctor' => ConsentFixtures::document('doctor_onboarding'),
        'partner' => ConsentDocument::factory()->published()->create(['key' => 'partner_terms', 'audience' => 'partner', 'signup_tick' => null, 'purposes' => ['terms']]),
    };
    $before = DB::table('consent_records')->count();

    expect(rcRefusal(fn () => app(RecordConsent::class)->handle($person->id, $document, 'given', 'in_app_tick', 'settings', $user)))->toBe($problem)
        ->and(DB::table('consent_records')->count())->toBe($before)
        ->and(AccessFixtures::audits('consent.given'))->toBe([]);
})->with([
    'a draft' => ['draft', 'consent_text_changed'],
    'a retired version' => ['retired', 'consent_text_changed'],
    'a doctor text' => ['doctor', 'consent_document_refused'],
    'a partner text' => ['partner', 'consent_document_refused'],
]);

it('refuses a giver who is neither the person nor their family manager', function (string $who): void {
    [$holder, $own, $child] = rcFamily();
    $giver = match ($who) {
        'a stranger' => PeopleFixtures::patient('Stranger')[0],
        'an adult of the family who does not manage' => (function () use ($child): User {
            [$adult, $person] = PeopleFixtures::patient('Aunt');
            $group = DB::table('family_members')->where('person_id', $child->id)->value('family_group_id');
            PeopleFixtures::adult(FamilyGroup::query()->findOrFail($group), $person, manages: false);

            return $adult->refresh();
        })(),
        'a caregiver, by a tick' => ActingFor::asCaregiver($child, ['consults', 'consult_on_behalf']),
        'a staff account' => AccessFixtures::staff(['OPS']),
    };
    ConsentFixtures::actor($giver);
    $before = DB::table('consent_records')->count();

    expect(rcRefusal(fn () => app(RecordConsent::class)->handle($child->id, ConsentFixtures::document('signup_required'), 'given', 'in_app_tick', 'reconsent', $giver)))->toBe(404)
        ->and(DB::table('consent_records')->count())->toBe($before);
})->with(['a stranger', 'an adult of the family who does not manage', 'a caregiver, by a tick', 'a staff account']);

it('lets a caregiver give the consult consent only by the caregiver method, with a live consult_on_behalf grant, for a consult', function (): void {
    [$patient, $person] = PeopleFixtures::patient();
    $consult = rcConsult($person);
    $document = ConsentFixtures::document('signup_required');
    $withScope = ActingFor::asCaregiver($person, ['consults', 'consult_on_behalf']);
    $without = ActingFor::asCaregiver($person, ['consults', 'bookings']);
    $write = fn (User $giver, string $method, string $context) => rcRefusal(function () use ($giver, $method, $context, $person, $document, $consult): void {
        ConsentFixtures::actor($giver);
        app(RecordConsent::class)->handle($person->id, $document, 'given', $method, $context, $giver, consultId: $context === 'consult' ? $consult : null);
    });
    $before = DB::table('consent_records')->count();

    expect($write($without, 'caregiver_on_behalf', 'consult'))->toBe(404)
        ->and($write($withScope, 'caregiver_on_behalf', 'settings'))->toBe(404)
        ->and($write($withScope, 'in_app_tick', 'consult'))->toBe(404)
        // The person themself never writes by the caregiver method.
        ->and($write($patient, 'caregiver_on_behalf', 'consult'))->toBe(404)
        ->and(DB::table('consent_records')->count())->toBe($before);

    expect($write($withScope, 'caregiver_on_behalf', 'consult'))->toBeNull();
    $row = ConsentFixtures::last($person->id);
    expect([$row->method, $row->context, $row->given_by_user_id, $row->consult_id])->toBe(['caregiver_on_behalf', 'consult', $withScope->id, $consult]);
    ActingFor::assertAuditedActingFor($person->id, 'consent.given');
});

it('stops the caregiver method at once when the grant is revoked', function (): void {
    [, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['consults', 'consult_on_behalf']);
    DB::table('access_grants')->where('person_id', $person->id)->where('scope', 'consult_on_behalf')->update(['revoked_at' => $this->clock->now()]);
    ConsentFixtures::actor($caregiver);

    expect(rcRefusal(fn () => app(RecordConsent::class)->handle($person->id, ConsentFixtures::document('signup_required'), 'given', 'caregiver_on_behalf', 'consult', $caregiver,
        consultId: rcConsult($person))))->toBe(404);
});

it('needs the proof for a code consent, and the consult and the place in the recording for a spoken one', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    ConsentFixtures::actor($user);
    $document = ConsentFixtures::document('signup_required');
    $consult = rcConsult($person);
    $record = app(RecordConsent::class);
    $before = DB::table('consent_records')->count();

    expect(fn () => $record->handle($person->id, $document, 'given', 'patient_otp', 'consult', $user, consultId: $consult))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $record->handle($person->id, $document, 'given', 'doctor_verbal', 'consult', $user, consultId: $consult))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $record->handle($person->id, $document, 'given', 'doctor_verbal', 'settings', $user, recordingOffsetMs: 1500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $record->handle($person->id, $document, 'given', 'by_post', 'consult', $user))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $record->handle($person->id, $document, 'agreed', 'in_app_tick', 'consult', $user))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('consent_records')->count())->toBe($before);

    $record->handle($person->id, $document, 'given', 'patient_otp', 'consult', $user, consultId: $consult, proofRef: 'proof-of-the-code-7f3a');
    expect(ConsentFixtures::last($person->id)->proof_ref)->toBe('proof-of-the-code-7f3a');
    $this->clock->advance('1 second');
    // plan-WP-16 decision 24: a spoken yes also names the doctor who heard it, and no other one does.
    $doctorId = Doctor::factory()->create()->id;
    expect(fn () => $record->handle($person->id, $document, 'given', 'doctor_verbal', 'consult', $user, consultId: $consult, recordingOffsetMs: 1500))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $record->handle($person->id, $document, 'given', 'in_app_tick', 'consult', $user, consultId: $consult, heardByDoctorId: $doctorId))->toThrow(InvalidArgumentException::class);
    $record->handle($person->id, $document, 'given', 'doctor_verbal', 'consult', $user, consultId: $consult, recordingOffsetMs: 1500, heardByDoctorId: $doctorId);
    expect(ConsentFixtures::last($person->id)->recording_offset_ms)->toBe(1500)
        ->and(ConsentFixtures::last($person->id)->heard_by_doctor_id)->toBe($doctorId);

    // The proof is evidence in the row; it is never copied into the audit trail.
    expect(DB::table('audit_logs')->whereRaw("coalesce(before::text, '') || coalesce(after::text, '') || coalesce(reason, '') LIKE '%proof-of-the-code%'")->count())->toBe(0);
});

it('writes for a giver who is not the one signed in without marking the request as acting for that person', function (): void {
    // The consent of an invitation is written again for the link when the caregiver accepts (decision 21): the giver is
    // the manager who gave it, the request is the caregiver's.
    [$holder, , $child] = rcFamily();
    $caregiver = PeopleFixtures::patient('Caregiver')[0];
    ConsentFixtures::actor($caregiver);
    $link = (string) Str::uuid7();

    app(RecordConsent::class)->handle($child->id, ConsentFixtures::document('caregiver_link'), 'given', 'in_app_tick', 'caregiver_link', $holder,
        target: new ConsentTarget('caregiver_link', $link));

    $row = ConsentFixtures::last($child->id);
    $audit = AccessFixtures::audits('consent.given')[0];
    expect([$row->given_by_user_id, $row->target_id])->toBe([$holder->id, $link])
        ->and($audit->actor_user_id)->toBe($caregiver->id)
        ->and($audit->acting_for_person_id)->toBeNull()
        ->and(app(AuditContext::class)->actingForPersonId())->toBeNull();
});

it('writes the withdrawal of a link for the caregiver who gives it up, and for nobody else', function (): void {
    [, $person] = PeopleFixtures::patient();
    $caregiver = ActingFor::asCaregiver($person, ['bookings']);
    $link = CaregiverLink::query()->where('caregiver_user_id', $caregiver->id)->sole();
    $document = ConsentFixtures::document('caregiver_link');
    $other = PeopleFixtures::patient('Other')[0];
    $before = DB::table('consent_records')->count();

    ConsentFixtures::actor($other);
    expect(rcRefusal(fn () => app(RecordConsent::class)->endOfLink($other, $link, $document)))->toBe(404)
        ->and(DB::table('consent_records')->count())->toBe($before);

    ConsentFixtures::actor($caregiver);
    app(RecordConsent::class)->endOfLink($caregiver, $link, $document);

    $row = ConsentFixtures::last($person->id);
    expect([$row->action, $row->method, $row->context, $row->given_by_user_id, $row->target_type, $row->target_id])
        ->toBe(['withdrawn', 'in_app_tick', 'caregiver_link', $caregiver->id, 'caregiver_link', $link->id])
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1);
});

it('is the writer of the sign-up ticks too: one row a text, the audit rows consent.given and consent.withdrawn', function (): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertCreated();

    $person = (string) DB::table('persons')->value('id');
    $rows = ConsentFixtures::rows($person)->keyBy('key');
    expect($rows->keys()->sort()->values()->all())->toBe(['signup_optional', 'signup_required'])
        ->and([$rows['signup_required']->action, $rows['signup_required']->context, $rows['signup_required']->method])->toBe(['given', 'signup', 'in_app_tick'])
        ->and($rows['signup_optional']->action)->toBe('withdrawn')
        ->and($rows['signup_required']->device_session_id)->toBe(DB::table('device_sessions')->value('id'))
        ->and(AccessFixtures::audits('consent.given'))->toHaveCount(1)
        ->and(AccessFixtures::audits('consent.withdrawn'))->toHaveCount(1)
        ->and(AccessFixtures::audits('consent.recorded'))->toBe([]);
});

it('keeps a consent row as it was written: the database refuses an UPDATE and a DELETE', function (): void {
    [$user, $person] = PeopleFixtures::patient();
    $id = ConsentFixtures::last($person->id)->id;

    foreach (["UPDATE consent_records SET action = 'withdrawn' WHERE id = ?", 'DELETE FROM consent_records WHERE id = ?'] as $sql) {
        DB::statement('SAVEPOINT rc_refused');
        expect(fn () => DB::statement($sql, [$id]))->toThrow(QueryException::class);
        DB::statement('ROLLBACK TO SAVEPOINT rc_refused');
    }
    expect(DB::table('consent_records')->where('id', $id)->value('action'))->toBe('given')
        ->and($user->id)->not->toBe('');
});

it('keeps a published text as it was published: the database refuses an edit', function (): void {
    $document = ConsentFixtures::document('signup_required');

    foreach (['title' => 'Other', 'body' => 'Other words', 'purposes' => '{terms}', 'is_required' => false] as $column => $value) {
        DB::statement('SAVEPOINT rc_refused');
        expect(fn () => DB::table('consent_documents')->where('id', $document->id)->update([$column => $value]))->toThrow(QueryException::class);
        DB::statement('ROLLBACK TO SAVEPOINT rc_refused');
    }
    expect($document->refresh()->title)->not->toBe('Other');
});
