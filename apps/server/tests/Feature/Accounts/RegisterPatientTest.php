<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\SignIn\WebSignIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decisions 35 and 36, R14: patient sign-up in ONE transaction (account, PIN, role, profile, consent).

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

function registerPatientUser(string $phone): ?User
{
    return User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->where('account_kind', 'patient')->first();
}

it('registers over the API in one go: account, PIN, PAT role, profile, consent rows, audits, a signed-in token (decision 36)', function (): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();

    $answer = $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['ticks' => ['signup_required' => true, 'signup_optional' => true]]))
        ->assertCreated()->assertJsonPath('next_step', 'signed_in');

    $user = registerPatientUser($phone);
    expect($user)->not->toBeNull()
        ->and($user->phone_enc)->toBe($phone)
        ->and($user->status)->toBe('active')
        ->and($user->consent_check_due)->toBeFalse()
        ->and($answer->json('user.id'))->toBe($user->id)
        ->and(fn () => app(VerifyPin::class)->handle($user, '927361'))->not->toThrow(Throwable::class)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_id', $user->id)->pluck('code')->all())->toBe(['PAT']);
    $person = DB::table('persons')->where('user_id', $user->id)->sole();
    expect($person->display_name)->toBe('Rahima Begum')
        ->and((string) $person->birth_date)->toStartWith('1990-04-12')
        ->and(DB::table('consent_records')->where('person_id', $person->id)->where('action', 'given')->count())->toBe(2)
        ->and(FactorsFixtures::audits($user->id))->toContain('account.registered')
        ->and(DB::table('device_sessions')->where('user_id', $user->id)->count())->toBe(1);
});

it('records a declined optional tick as withdrawn and the required one as given', function (): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertCreated();

    $person = DB::table('persons')->where('user_id', registerPatientUser($phone)?->id)->value('id');
    $actions = DB::table('consent_records')->join('consent_documents', 'consent_documents.id', '=', 'consent_records.consent_document_id')
        ->where('person_id', $person)->pluck('consent_records.action', 'consent_documents.key')->all();
    expect($actions['signup_required'])->toBe('given')
        // consent_records.action is given | withdrawn (spec/02): an unticked optional document is stored as withdrawn.
        ->and($actions['signup_optional'])->toBe('withdrawn');
});

it('refuses and writes nothing when a step fails, and the ticket stays usable (decision 36)', function (array $override, string $field): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();

    $answer = $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, $override))->assertStatus(422);

    expect(json_encode($answer->json()))->toContain($field)
        ->and(registerPatientUser($phone))->toBeNull()
        ->and(DB::table('persons')->count())->toBe(0);
    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertCreated();
})->with([
    'under the own-account age' => [['birth_date' => '2015-01-01'], 'birth_date'],
    'required tick missing' => [['ticks' => ['signup_required' => false, 'signup_optional' => true]], 'consent_required'],
    'old document version' => [['versions' => ['signup_required' => 99, 'signup_optional' => 1]], 'consent_required'],
    'PIN too easy' => [['pin' => '123456', 'pin_confirmation' => '123456'], 'pin_too_easy'],
    'PIN mismatch' => [['pin_confirmation' => '927362'], 'pin_mismatch'],
    'unknown upazila' => [['upazila_id' => '01900000-0000-7000-8000-000000000000'], 'upazila_id'],
    'bad sex' => [['sex' => 'x'], 'sex'],
]);

it('the under-age refusal names the own-account age, never the bare {years} placeholder (verifier round 1)', function (): void {
    [, $ticket] = AccountsFlowsFixtures::signUpTicket();
    app()->setLocale('en');

    $message = $this->withHeader('Accept-Language', 'en')
        ->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['birth_date' => '2015-01-01']))
        ->assertStatus(422)->json('errors.birth_date.0');

    expect($message)->toBeString()
        ->and($message)->not->toContain('{years}')
        ->and($message)->toMatch('/\b16\b|১৬/u');
});

it('the account gets the number the code proved, never a typed one (decision 36)', function (): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();
    $typed = FlowsFixtures::phone();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['phone' => $typed]))->assertCreated();

    expect(registerPatientUser($phone))->not->toBeNull()
        ->and(registerPatientUser($typed))->toBeNull();
});

it('a sign-up ticket works once (409 ticket_used) and a tampered one never (422 ticket_invalid)', function (): void {
    [, $ticket] = AccountsFlowsFixtures::signUpTicket();
    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertCreated();
    app('auth')->forgetGuards();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertStatus(409)->assertJsonPath('code', 'ticket_used');
    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody(strrev($ticket)))->assertStatus(422)->assertJsonPath('code', 'ticket_invalid');
});

it('a number registered by someone else between code and register answers 409 number_taken and writes nothing more', function (): void {
    [$phone, $ticket] = AccountsFlowsFixtures::signUpTicket();
    User::factory()->withPhone($phone)->create();

    $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket))->assertStatus(409)->assertJsonPath('code', 'number_taken');

    expect(User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->count())->toBe(1);
});

it('a number moved away from an account in the last accounts.number_reuse_block_days cannot sign up again (R13)', function (): void {
    $owner = FlowsFixtures::patient();
    $old = FlowsFixtures::phone();
    DB::table('phone_change_requests')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $owner->id, 'old_phone_hash' => Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $old)),
        'new_phone_hash' => Bytea::literal(BlindIndex::of(BlindIndex::PHONE, (string) $owner->phone_enc)), 'method' => 'old_and_new_codes',
        'status' => 'completed', 'completed_at' => $this->clock->now()->subDays(89)->format('Y-m-d H:i:s.uP'),
    ]);

    $this->postJson('/api/v1/auth/otp/request', ['phone' => $old])->assertStatus(202);
    $this->postJson('/api/v1/auth/otp/verify', ['phone' => $old, 'code' => FlowsFixtures::code($old)])
        ->assertStatus(409)->assertJsonPath('code', 'number_reuse_blocked');

    $this->clock->advance('P2D'); // past the 90 days (message_logs partitions exist only around the test clock)
    expect(AccountsFlowsFixtures::signUpTicket($old)[1])->toBeString();
});

it('the web sign-up walks consent, then details, then signs in; no step can be skipped (decision 35)', function (): void {
    $phone = FlowsFixtures::phone();
    $this->post('/app/sign-in/code', ['phone' => $phone]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)])->assertRedirect('/app/sign-up/consent');

    $this->get('/app/sign-up/details')->assertRedirect('/app/sign-up/consent');
    $this->get('/app/sign-up/consent')->assertOk()->assertInertia(fn ($page) => $page->component('patient/auth/sign-up-consent'));
    $this->post('/app/sign-up/consent', ['ticks' => ['signup_required' => true], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'])
        ->assertRedirect('/app/sign-up/details');
    $this->get('/app/sign-up/details')->assertOk()->assertInertia(fn ($page) => $page->component('patient/auth/sign-up-details'));
    $body = collect(AccountsFlowsFixtures::registerBody('x', ['birth_date' => '12/04/1990']))->except(['ticket', 'ticks', 'versions', 'shownLocale'])->all();
    $this->post('/app/sign-up/details', $body)->assertRedirect('/app');

    $user = registerPatientUser($phone);
    $this->assertAuthenticatedAs($user);
    foreach (WebSignIn::PROGRESS_KEYS as $key) {
        expect(session()->has($key))->toBeFalse($key);
    }
});

it('the web consent step refuses without the required tick (consent_required)', function (): void {
    $phone = FlowsFixtures::phone();
    $this->post('/app/sign-in/code', ['phone' => $phone]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($phone)]);

    $this->postJson('/app/sign-up/consent', ['ticks' => ['signup_required' => false], 'versions' => AccountsFlowsFixtures::versions(), 'shownLocale' => 'bn'])
        ->assertStatus(422)->assertJsonPath('code', 'consent_required');
    $this->get('/app/sign-up/details')->assertRedirect('/app/sign-up/consent');
});

it('the current sign-up texts are public and carry the draft mark until the lawyer signs them off (R14)', function (): void {
    $answer = $this->getJson('/api/v1/consent-texts/current')->assertOk();

    expect(collect($answer->json('data'))->pluck('key')->sort()->values()->all())->toBe(['signup_optional', 'signup_required'])
        ->and(collect($answer->json('data'))->every(fn ($doc) => $doc['isDraft'] === true))->toBeTrue();
});
