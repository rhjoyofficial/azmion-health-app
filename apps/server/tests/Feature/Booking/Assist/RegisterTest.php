<?php

declare(strict_types=1);

use App\Core\Audit\Models\AuditLog;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\OtpCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\MessageFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * A health worker registers the patient beside them (plan-WP-24 decision 27, FL-37 step 2b, RT-43). The worker types; everything that counts is
 * the patient's: the number, the code they read out, the two ticks, and later the PIN, which nobody else ever knows.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    $this->worker = Help::worker();
    AccessFixtures::signIn($this->worker, stepUp: false);
    $this->phone = FlowsFixtures::phone();
});

function registerLogin(string $phone): ?User
{
    return User::query()->where('account_kind', 'patient')->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->first();
}

/** @param  TestResponse<Response>  $answer */
function registerRefusal(TestResponse $answer): ?string
{
    return $answer->assertStatus(303)->getSession()->get('auth_problem.code');
}

/** The consents of a person: text => what was said, how, for what step, on which proof and device. @return array<string, list<mixed>> */
function registerConsents(string $personId): array
{
    return DB::table('consent_records as r')->join('consent_documents as d', 'd.id', '=', 'r.consent_document_id')->where('r.person_id', $personId)->orderBy('d.key')
        ->get(['d.key', 'd.locale', 'r.action', 'r.method', 'r.context', 'r.proof_ref', 'r.given_by_user_id', 'r.device_session_id'])
        ->mapWithKeys(fn (object $row): array => [$row->key => [$row->action, $row->method, $row->context, $row->proof_ref, $row->given_by_user_id, $row->device_session_id, $row->locale]])->all();
}

describe('a number without an account', function (): void {
    it('becomes the account of the patient, who holds the number, and is helped from then on', function (): void {
        $code = Help::registerCode($this->phone, ['name' => 'Rahima  Begum']);
        expect(registerLogin($this->phone))->toBeNull();

        Help::send('patients/verify', Help::agreed($code))->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');

        $login = registerLogin($this->phone);
        $person = Person::query()->where('user_id', $login->id)->sole();
        expect([$login->phone_enc, $login->status, $login->locale, $login->pin_hash])->toBe([$this->phone, 'active', 'bn', null])
            ->and($login->is($this->worker))->toBeFalse()->and($this->worker->fresh()->phone_enc)->not->toBe($this->phone)
            ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $login->id)->pluck('code')->all())->toBe(['PAT'])
            ->and([$person->display_name, $person->birth_date->format('Y-m-d'), $person->sex, $person->upazila_id, $person->preferred_language, $person->created_by])
            ->toBe(['Rahima Begum', '1990-04-12', 'female', AccountsFlowsFixtures::upazila(), 'bn', $login->id])
            // No device of the worker becomes a device of the patient.
            ->and(DeviceSession::query()->where('user_id', $login->id)->count())->toBe(0);
        $session = AssistSession::query()->sole();
        expect([$session->person_id, $session->health_worker_user_id, $session->opened_by, $session->status, $session->code_id])
            ->toBe([$person->id, $this->worker->id, 'registered_here', 'open', OtpCode::query()->sole()->id])
            ->and(Help::basis($this->worker, $person))->toBe(PersonBasis::Assisted)
            ->and(Help::page()['sessions'][0]['name'])->toBe('Rahima Begum');
    });

    it('keeps both consents as the words of the patient, proved by the code, each as it was ticked', function (bool $optional, string $said): void {
        $code = Help::registerCode($this->phone);
        Help::send('patients/verify', Help::agreed($code, ['ticks' => ['signup_required' => true, 'signup_optional' => $optional]]))->assertSessionHasNoErrors();

        $login = registerLogin($this->phone);
        $proof = [OtpCode::query()->sole()->id, $login->id, DeviceSession::query()->where('user_id', $this->worker->id)->latest('created_at')->value('id'), 'bn'];
        expect(registerConsents(Person::query()->where('user_id', $login->id)->sole()->id))->toBe([
            'signup_optional' => [$said, 'patient_otp', 'signup', ...$proof],
            'signup_required' => ['given', 'patient_otp', 'signup', ...$proof],
        ])->and($login->consent_check_due)->toBeFalse();
    })->with(['with the optional one' => [true, 'given'], 'without it' => [false, 'withdrawn']]);

    it('names the worker in the audit, for this person, and holds neither the number nor the code', function (): void {
        $code = Help::registerCode($this->phone);
        Help::send('patients/verify', Help::agreed($code));

        $person = Person::query()->where('user_id', registerLogin($this->phone)->id)->sole();
        $rows = AuditLog::query()->whereIn('action', ['account.registered', 'person.created', 'consent.given', 'assist.opened'])->get();
        expect($rows->pluck('action')->unique()->sort()->values()->all())->toBe(['account.registered', 'assist.opened', 'consent.given', 'person.created'])
            ->and($rows->pluck('actor_user_id')->unique()->all())->toBe([$this->worker->id])
            ->and($rows->pluck('acting_for_person_id')->unique()->all())->toBe([$person->id]);
        $said = (string) DB::scalar('SELECT string_agg(a::text, chr(10)) FROM audit_logs a');
        expect($said)->not->toContain(substr($this->phone, 4))->not->toContain($code);
    });

    it('lets the patient in for the first time with the code of their phone and a PIN of their own', function (): void {
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone), ['pin' => '927361', 'pin_confirmation' => '927361']));
        $login = registerLogin($this->phone);
        auth()->logout();
        $this->flushSession();

        // Nothing that anybody could know opens it: there is no PIN.
        expect($login->pin_hash)->toBeNull()->and(fn () => app(VerifyPin::class)->handle($login, '927361'))->toThrow(Exception::class);
        FlowsFixtures::webSignIn($login, 'app', null)->assertRedirect(url('/app/pin/forgot'));
        $this->assertGuest();
        $this->post('/app/pin/forgot/code', ['phone' => $this->phone])->assertRedirect();
        $this->post('/app/pin/forgot/verify', ['code' => (string) FlowsFixtures::code($this->phone)])->assertRedirect();
        $this->post('/app/pin/forgot/pin', ['pin' => '481953', 'pin_confirmation' => '481953'])->assertRedirect();

        expect(fn () => app(VerifyPin::class)->handle($login->fresh(), '481953'))->not->toThrow(Exception::class);
        FlowsFixtures::webSignIn($login->fresh(), 'app', '481953')->assertRedirect(url('/app'));
        $this->assertAuthenticatedAs($login);

        // From here it is their profile, as after a sign-up of one's own: what the worker typed wrongly is put right.
        $person = Person::query()->where('user_id', $login->id)->sole();
        PeopleFixtures::form('put', "/app/people/{$person->id}/profile", ['name' => 'Rahima Akter', 'birth_date' => '13/05/1991', 'sex' => 'other', 'version' => PeopleFixtures::version($person)])
            ->assertSessionHasNoErrors();
        $person->refresh();
        expect([$person->display_name, $person->birth_date->format('Y-m-d'), $person->sex])->toBe(['Rahima Akter', '1991-05-13', 'other']);
    });

    it('lets the patient put right what the worker typed wrongly', function (): void {
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Rohima', 'birth_date' => '01/01/1980', 'sex' => 'male'])));
        $login = registerLogin($this->phone);
        $person = Person::query()->where('user_id', $login->id)->sole();
        $this->flushSession();
        PeopleFixtures::web($login);

        PeopleFixtures::form('put', "/app/people/{$person->id}/profile", ['name' => 'Rahima Begum', 'birth_date' => '12/04/1990', 'sex' => 'female', 'version' => PeopleFixtures::version($person)])
            ->assertSessionHasNoErrors();

        $person->refresh();
        expect([$person->display_name, $person->birth_date->format('Y-m-d'), $person->sex])->toBe(['Rahima Begum', '1990-04-12', 'female']);
    });

    it('gives a child no account of its own', function (): void {
        $code = Help::registerCode($this->phone, ['birth_date' => '01/05/2020']);

        Help::send('patients/verify', Help::agreed($code))->assertRedirect()->assertSessionHasErrors('birth_date');

        expect(registerLogin($this->phone))->toBeNull()->and(AssistSession::query()->count())->toBe(0);
    });

    it('is made once, however often it is sent', function (): void {
        $code = Help::registerCode($this->phone);
        $kept = session()->all();
        Help::send('patients/verify', Help::agreed($code));

        // The second click began before the first one had ended: it still has the step of before.
        session($kept);
        Help::send('patients/verify', Help::agreed($code))->assertStatus(303);

        expect(User::query()->where('account_kind', 'patient')->count())->toBe(1)->and(Person::query()->count())->toBe(1)->and(AssistSession::query()->count())->toBe(1);
    });

    it('is not made by a second worker with the code of the first', function (): void {
        $code = Help::registerCode($this->phone);
        $this->flushSession();
        AccessFixtures::signIn($second = Help::worker(), stepUp: false);
        $theirs = Help::registerCode($this->phone);

        // The newer code has ended the older one, and each opens for its own worker alone.
        if ($theirs !== $code) {
            expect(registerRefusal(Help::send('patients/verify', Help::agreed($code))))->toBe('code_invalid');
        }
        Help::send('patients/verify', Help::agreed($theirs))->assertSessionMissing('auth_problem');
        expect(User::query()->where('account_kind', 'patient')->count())->toBe(1)->and(AssistSession::query()->sole()->health_worker_user_id)->toBe($second->id);
    });

    it('is not made a second time when somebody else was quicker', function (): void {
        $code = Help::registerCode($this->phone, ['name' => 'Tuni', 'birth_date' => '01/05/2020']);
        PeopleFixtures::patient('Somebody Else')[0]->forceFill(['phone_enc' => $this->phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $this->phone)])->save();

        // The code said "wants to register you". That is no yes to a person in one's family.
        expect(registerRefusal(Help::send('patients/verify', Help::agreed($code))))->toBe('help_new_code')
            ->and(Person::query()->count())->toBe(1)->and(Help::page()['step'])->toBe('agree')
            ->and(registerRefusal(Help::send('patients/verify', Help::agreed($code))))->toBe('code_invalid');

        $this->clock->advance('1 minute');
        Help::send('patients/code')->assertSessionMissing('auth_problem');
        expect((string) MessageLog::query()->where('template_key', 'otp.sign_up')->latest('id')->first()->body_enc)->toContain('পরিবারে');
        Help::send('patients/verify', Help::agreed((string) FlowsFixtures::code($this->phone)))->assertSessionMissing('auth_problem');
        Help::send('patients/family', ['relationship' => 'daughter'])->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');
        expect(Person::query()->where('display_name', 'Tuni')->sole()->user_id)->toBeNull()->and(User::query()->where('account_kind', 'patient')->count())->toBe(1);
    });
});

describe('before the code is right', function (): void {
    it('answers a number with an account as one without, also a locked one', function (Closure $number): void {
        $phone = $number();
        Help::send('lookup', ['phone' => $phone]);
        Help::send('patients', Help::typed())->assertStatus(303)->assertSessionMissing('auth_problem');
        $page = Help::page();
        $wrong = Help::send('patients/verify', Help::agreed(FlowsFixtures::code($phone) === '111111' ? '222222' : '111111'));

        expect($page['step'])->toBe('agree')->and($page['family'])->toBeNull()
            ->and($page['register']['person'])->toMatchArray(['name' => 'Rahima Begum', 'birthDate' => '1990-04-12', 'sex' => 'female'])
            ->and(array_column($page['register']['documents'], 'key'))->toBe(['signup_required', 'signup_optional'])
            ->and(registerRefusal($wrong))->toBe('code_invalid')
            ->and(json_encode(Help::page(), JSON_THROW_ON_ERROR))->not->toContain(substr($phone, 4));
        expect(AssistSession::query()->count())->toBe(0);
    })->with([
        'without an account' => [fn (): string => test()->phone],
        'with an account' => [fn (): string => (string) PeopleFixtures::patient('Karim Uddin')[0]->phone_enc],
        'with a locked account' => [function (): string {
            [$login] = PeopleFixtures::patient('Karim Uddin');
            User::query()->whereKey($login->id)->update(['status' => 'locked']);

            return (string) $login->phone_enc;
        }],
    ]);

    it('sends no code that could work to the number of a locked account', function (): void {
        [$login] = PeopleFixtures::patient('Karim Uddin');
        User::query()->whereKey($login->id)->update(['status' => 'locked']);
        Help::send('lookup', ['phone' => $login->phone_enc]);
        Help::send('patients', Help::typed())->assertSessionMissing('auth_problem');

        expect(OtpCode::query()->count())->toBe(1)->and(MessageLog::query()->where('template_key', 'otp.sign_up')->count())->toBe(0);
    });

    it('says in the language of the patient who asks and what for', function (string $language, bool $hasAccount, string $words): void {
        $phone = $hasAccount ? (string) PeopleFixtures::patient('Karim Uddin')[0]->phone_enc : $this->phone;
        Help::registerCode($phone, ['preferred_language' => $language]);

        $row = MessageLog::query()->where('template_key', 'otp.sign_up')->sole();
        expect((string) $row->body_enc)->toContain('Rina Helper')->toContain($words)
            // Whose number has a login pays from the pot of those, so a flood of new numbers stops nobody who is known.
            ->and($row->pot)->toBe($hasAccount ? 'code_known' : 'code_new');
    })->with([
        'a new number, English' => ['en', false, 'register'], 'a new number, Bangla' => ['bn', false, 'নিবন্ধন'],
        'a number with an account, English' => ['en', true, 'family'], 'a number with an account, Bangla' => ['bn', true, 'পরিবারে'],
    ]);

    it('shows both texts in the language of the patient, with nothing ticked', function (): void {
        Help::registerCode($this->phone, ['preferred_language' => 'en']);

        $documents = Help::page()['register']['documents'];
        expect(array_column($documents, 'locale'))->toBe(['en', 'en'])->and(json_encode($documents, JSON_THROW_ON_ERROR))->not->toContain('ticked')->not->toContain('checked');
    });

    it('needs the required tick on the text of today, and burns no code for it', function (array $change, string $field): void {
        $code = Help::registerCode($this->phone);

        Help::send('patients/verify', Help::agreed($code, $change))->assertRedirect()->assertSessionHasErrors($field);
        expect(registerLogin($this->phone))->toBeNull()->and(OtpCode::query()->sole()->attempts)->toBe(0);
        Help::send('patients/verify', Help::agreed($code))->assertSessionHasNoErrors();
        expect(registerLogin($this->phone))->not->toBeNull();
    })->with([
        'no tick' => [['ticks' => ['signup_required' => false, 'signup_optional' => true]], 'ticks'],
        'an older text' => [['versions' => ['signup_required' => 99, 'signup_optional' => 1]], 'versions'],
        'no language' => [['shownLocale' => 'fr'], 'shownLocale'],
    ]);

    it('checks what is typed as every other form of a patient does', function (string $field, mixed $value): void {
        Help::send('lookup', ['phone' => $this->phone]);

        Help::send('patients', Help::typed([$field => $value]))->assertSessionHasErrors($field);
        expect(OtpCode::query()->count())->toBe(0);
    })->with([['name', '<b>'], ['birth_date', '31/02/1990'], ['sex', 'x'], ['upazila_id', '0190aaaa-0000-7000-8000-000000000000'], ['preferred_language', 'fr']]);

    it('starts with a look-up, whose number is the one that counts', function (): void {
        expect(registerRefusal(Help::send('patients', Help::typed(['phone' => $this->phone]))))->toBe('look_up_first')
            ->and(registerRefusal(Help::send('patients/verify', Help::agreed('111111'))))->toBe('look_up_first')
            ->and(registerRefusal(Help::send('patients/family', ['relationship' => 'daughter'])))->toBe('look_up_first')
            ->and(OtpCode::query()->count())->toBe(0);
    });
});

describe('a number that has an account', function (): void {
    beforeEach(function (): void {
        [$this->holder, $this->own] = PeopleFixtures::patient('Karim Uddin');
        $this->phone = (string) $this->holder->phone_enc;
    });

    it('gets the person into the family of its holder, whose code it was, and no second login', function (): void {
        $code = Help::registerCode($this->phone, ['name' => 'Tuni', 'birth_date' => '01/05/2020']);
        Help::send('patients/verify', Help::agreed($code))->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');
        $page = Help::page();
        expect(Person::query()->count())->toBe(1)->and($page['step'])->toBe('family')->and($page['family']['holder'])->toBe('Karim Uddin')->and($page['family']['declaration'])->toBeNull();

        Help::send('patients/family', ['relationship' => 'daughter'])->assertStatus(303)->assertSessionHasNoErrors()->assertSessionMissing('auth_problem');

        $child = Person::query()->where('display_name', 'Tuni')->sole();
        expect($child->user_id)->toBeNull()->and($child->created_by)->toBe($this->holder->id)->and(User::query()->where('account_kind', 'patient')->count())->toBe(1)
            ->and(DB::table('family_members')->where('person_id', $child->id)->value('relationship'))->toBe('daughter')
            ->and(Help::basis($this->holder, $child, Scope::Manage))->toBe(PersonBasis::FamilyManager)
            ->and(Help::basis($this->worker, $child))->toBe(PersonBasis::Assisted)
            // The record of the holder stays closed to the worker.
            ->and(Help::basis($this->worker, $this->own))->toBeNull()
            ->and(AssistSession::query()->sole()->opened_by)->toBe('registered_here');
        $proof = [OtpCode::query()->sole()->id, $this->holder->id];
        foreach (registerConsents($child->id) as $row) {
            expect([$row[1], $row[2], $row[3], $row[4]])->toBe(['patient_otp', 'dependant', ...$proof]);
        }
        expect(registerConsents($child->id))->toHaveCount(2);
    });

    it('joins the family that the holder has', function (): void {
        $group = PeopleFixtures::group($this->own);
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Tuni', 'birth_date' => '01/05/2020'])));
        Help::send('patients/family', ['relationship' => 'daughter'])->assertSessionHasNoErrors();

        expect(DB::table('family_members')->where('person_id', Person::query()->where('display_name', 'Tuni')->sole()->id)->value('family_group_id'))->toBe($group->id);
    });

    it('asks for the word that a grown-up agreed', function (): void {
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Amena Khatun', 'birth_date' => '01/05/1950'])));
        $declaration = Help::page()['family']['declaration'];
        expect($declaration['key'])->toBe('dependant_permission')->and($declaration['locale'])->toBe('bn');

        Help::send('patients/family', ['relationship' => 'mother'])->assertSessionHasErrors('declaration');
        expect(Person::query()->count())->toBe(1);
        Help::send('patients/family', ['relationship' => 'mother', 'declaration' => true, 'versions' => ['dependant_permission' => $declaration['version']], 'shownLocale' => 'bn'])->assertSessionHasNoErrors();

        $mother = Person::query()->where('display_name', 'Amena Khatun')->sole();
        expect(registerConsents($mother->id))->toHaveCount(3)->and(registerConsents($mother->id)['dependant_permission'][1])->toBe('patient_otp');
    });

    it('offers and takes only what the two ages allow', function (string $born, array $offered, string $refused, string $taken): void {
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Tuni', 'birth_date' => $born])));
        $family = Help::page()['family'];
        expect($family['relationships'])->toBe($offered)
            // The worker reads what is possible, never how old the holder is.
            ->and((string) json_encode($family))->not->toContain((string) DB::table('persons')->where('id', $this->own->id)->value('birth_date'));

        $word = ['declaration' => true, 'versions' => ['dependant_permission' => $family['declaration']['version'] ?? 1]];
        Help::send('patients/family', ['relationship' => $refused, ...$word])->assertSessionHasErrors(['relationship' => __('accounts_errors.relationship_age')]);
        expect(Person::query()->count())->toBe(1);
        Help::send('patients/family', ['relationship' => $taken, ...$word])->assertSessionHasNoErrors();
        expect(DB::table('family_members')->where('relationship', $taken)->count())->toBe(1);
    })->with([
        'a child of seven' => ['01/05/2019', ['son', 'daughter', 'grandchild', 'sibling', 'other'], 'father', 'daughter'],
        'an old woman' => ['01/05/1950', ['father', 'mother', 'grandparent', 'spouse', 'sibling', 'other'], 'son', 'mother'],
        'somebody younger, grown up' => ['01/05/2005', ['son', 'daughter', 'grandchild', 'spouse', 'sibling', 'other'], 'grandparent', 'spouse'],
    ]);

    it('offers the same for every day of the birth year of the holder, so that nobody finds the day by trying', function (string $day): void {
        DB::table('persons')->where('id', $this->own->id)->update(['birth_date' => '1990-04-12']);
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Amena Khatun', 'birth_date' => "{$day}/1990"])));
        $family = Help::page()['family'];

        expect($family['relationships'])->toBe(['son', 'daughter', 'father', 'mother', 'grandparent', 'grandchild', 'spouse', 'sibling', 'other']);
        Help::send('patients/family', ['relationship' => $day === '01/01' ? 'daughter' : 'mother', 'declaration' => true, 'versions' => ['dependant_permission' => $family['declaration']['version']]])
            ->assertSessionHasNoErrors();
    })->with(['01/01', '12/04', '31/12']);

    it('answers one birth date for each code: another date takes another code from the phone of the holder', function (): void {
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Amena Khatun', 'birth_date' => '01/05/1991'])));
        $code = (string) FlowsFixtures::code($this->phone);
        expect(Help::page()['family']['relationships'])->not->toContain('mother');

        Help::send('patients', Help::typed(['name' => 'Amena Khatun', 'birth_date' => '01/05/1989']));
        expect(Help::page()['family'])->toBeNull();
        Help::send('patients/family', ['relationship' => 'mother', 'declaration' => true]);
        Help::send('patients/verify', Help::agreed($code));

        expect(Help::page()['family'])->toBeNull()->and(Person::query()->where('display_name', 'Amena Khatun')->exists())->toBeFalse();
    });

    it('names the other adults of that family before the word of a grown-up', function (): void {
        $wife = PeopleFixtures::adult(PeopleFixtures::group($this->own), PeopleFixtures::patient('Salma Uddin')[1]);
        Help::send('patients/verify', Help::agreed(Help::registerCode($this->phone, ['name' => 'Amena Khatun', 'birth_date' => '01/05/1950'])));
        $family = Help::page()['family'];
        expect($family['seenBy'])->toBe([['id' => $wife->id, 'name' => 'Salma Uddin']]);

        $sent = ['relationship' => 'mother', 'declaration' => true, 'versions' => ['dependant_permission' => $family['declaration']['version']]];
        Help::send('patients/family', $sent)->assertSessionHasErrors('declaration');
        expect(Person::query()->where('display_name', 'Amena Khatun')->exists())->toBeFalse();
        Help::send('patients/family', [...$sent, 'seen_by' => [$wife->id]])->assertSessionHasNoErrors();
        expect(Person::query()->where('display_name', 'Amena Khatun')->exists())->toBeTrue();
    });

    it('makes no login of its own from a code that spoke of a family', function (bool $afterTheCode): void {
        $code = Help::registerCode($this->phone);
        $leave = fn () => $this->holder->forceFill(['phone_enc' => '+8801911000009', 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, '+8801911000009')])->save();
        if ($afterTheCode) {
            Help::send('patients/verify', Help::agreed($code))->assertSessionMissing('auth_problem');
            $leave();
            $answer = Help::send('patients/family', ['relationship' => 'mother']);
        } else {
            $leave();
            $answer = Help::send('patients/verify', Help::agreed($code));
        }

        expect(registerRefusal($answer))->toBe('help_new_code')->and(registerLogin($this->phone))->toBeNull()->and(Person::query()->count())->toBe(1)
            ->and(AssistSession::query()->count())->toBe(0)->and(Help::page()['step'])->toBe('agree');
    })->with(['before the code is read out' => [false], 'at the family step' => [true]]);

    it('opens nothing for a family step that comes too late or twice', function (): void {
        $code = Help::registerCode($this->phone, ['name' => 'Tuni', 'birth_date' => '01/05/2020']);
        Help::send('patients/verify', Help::agreed($code));
        $kept = session()->all();
        Help::send('patients/family', ['relationship' => 'daughter']);
        session($kept);
        Help::send('patients/family', ['relationship' => 'daughter'])->assertStatus(303);
        expect(Person::query()->where('display_name', 'Tuni')->count())->toBe(1)->and(AssistSession::query()->count())->toBe(1);

        $code = Help::registerCode($this->phone, ['name' => 'Mina', 'birth_date' => '01/05/2021']);
        Help::send('patients/verify', Help::agreed($code));
        $this->clock->advance('6 minutes');
        expect(registerRefusal(Help::send('patients/family', ['relationship' => 'daughter'])))->toBe('look_up_first')
            ->and(Person::query()->where('display_name', 'Mina')->count())->toBe(0);
    });
});

describe('nobody helps themselves', function (): void {
    it('sends no code to the number of the worker', function (): void {
        Help::send('lookup', ['phone' => $this->worker->phone_enc]);

        expect(registerRefusal(Help::send('patients', Help::typed())))->toBe('help_own_family')->and(OtpCode::query()->count())->toBe(0);
    });

    it('opens nothing on the number of their own family', function (): void {
        [$login, $own] = PeopleFixtures::patient('Husband');
        [$theirs, $mine] = PeopleFixtures::patient('Rina Begum');
        $theirs->forceFill(['phone_enc' => $this->worker->phone_enc, 'phone_hash' => $this->worker->phone_hash])->save();
        PeopleFixtures::adult(PeopleFixtures::group($own), $mine);
        $code = Help::registerCode((string) $login->phone_enc, ['name' => 'Tuni', 'birth_date' => '01/05/2020']);

        expect(registerRefusal(Help::send('patients/verify', Help::agreed($code))))->toBe('help_own_family')
            ->and(Person::query()->where('display_name', 'Tuni')->count())->toBe(0)->and(AssistSession::query()->count())->toBe(0);
    });
});

it('asks for the right to register at every door', function (): void {
    AccessFixtures::signIn(AccessFixtures::staff(['ADM']), stepUp: false);

    foreach (['patients', 'patients/code', 'patients/verify', 'patients/family'] as $door) {
        Help::send($door, Help::typed())->assertForbidden();
    }
});

it('counts a code to register against the number, as every other code', function (): void {
    MessageFixtures::setting('rate_limits.otp_send', ['per_device' => [10, 60], 'per_ip' => [60, 60], 'per_phone' => [1, 60]]);
    Help::registerCode($this->phone);

    expect(registerRefusal(Help::send('patients/code')))->toBe('too_many_attempts')->and(MessageLog::query()->where('template_key', 'otp.sign_up')->count())->toBe(1);
});

describe('the own sessions', function (): void {
    it('shows an ended one with its day, how it ended and the first letters alone', function (string $status, string $by): void {
        [, $person] = PeopleFixtures::patient('Karim Uddin');
        Help::session($this->worker, $person, ['status' => $status, 'closed_at' => $this->clock->now(), 'closed_by' => $by]);
        Help::session(Help::worker(), PeopleFixtures::patient('Somebody Else')[1], ['status' => 'closed', 'closed_at' => $this->clock->now(), 'closed_by' => 'worker']);

        $page = Help::page();
        expect($page['sessions'])->toBe([])->and($page['ended']['rows'])->toHaveCount(1)
            ->and($page['ended']['rows'][0])->toMatchArray(['initials' => 'K. U.', 'how' => $by])
            ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain('Karim')->not->toContain($person->id);
    })->with([['closed', 'worker'], ['closed', 'patient'], ['closed', 'consult'], ['closed', 'newer'], ['expired', 'time']]);

    it('shows them page by page, the newest first', function (): void {
        [, $person] = PeopleFixtures::patient('Karim Uddin');
        foreach (range(1, 21) as $day) {
            Help::session($this->worker, $person, ['status' => 'closed', 'created_at' => $this->clock->now()->subDays($day), 'expires_at' => $this->clock->now()->subDays($day)->addHours(4),
                'closed_at' => $this->clock->now()->subDays($day)->addHour(), 'closed_by' => 'worker']);
        }

        $first = Help::page()['ended'];
        expect($first['rows'])->toHaveCount(20)->and($first['newerUrl'])->toBeNull()->and($first['olderUrl'])->toEndWith('/hw?page=2')
            ->and($first['rows'][0]['startedAt'])->toBeGreaterThan($first['rows'][19]['startedAt']);
        $second = test()->withHeaders(SettingsFixtures::inertia())->get('/hw?page=2')->assertOk()->json('props.ended');
        expect($second['rows'])->toHaveCount(1)->and($second['olderUrl'])->toBeNull()->and($second['newerUrl'])->toEndWith('/hw');
    });
});
