<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\SignUpFixtures;

/*
 * The account of a new applicant (plan-WP-11 decision 6): login, PIN, second step and the draft in one piece, or none of it.
 */

beforeEach(function (): void {
    $this->clock = ApplyFixtures::boot();
});

/** What a sign-up writes, counted. @return array<string, int> */
function wp11RegisterWritten(): array
{
    return [
        'logins' => User::query()->where('account_kind', 'doctor')->count(),
        'applications' => Doctor::query()->count(),
        'factors' => UserTwoFactor::query()->count(),
        'open tickets' => DB::table('auth_tickets')->whereNull('consumed_at')->count(),
    ];
}

it('makes the login and the draft, signs in and opens the application', function (): void {
    $phone = SignUpFixtures::proven();

    SignUpFixtures::register()->assertSessionHasNoErrors()->assertStatus(303)->assertRedirect('/console/application');

    $user = User::query()->where('account_kind', 'doctor')->sole();
    $doctor = Doctor::query()->sole();
    expect($user->phone_enc)->toBe($phone)
        ->and($user->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, $phone))
        ->and([$user->status, $user->two_factor_required, $user->pin_hash === null])->toBe(['active', true, false])
        ->and(UserTwoFactor::query()->where('user_id', $user->id)->sole()->only('method', 'enabled'))->toBe(['method' => 'pin', 'enabled' => true])
        // No role before the approval (decision 4).
        ->and(DB::table('user_roles')->where('user_id', $user->id)->count())->toBe(0)
        ->and([$doctor->user_id, $doctor->status, $doctor->is_bookable, $doctor->is_sample])->toBe([$user->id, 'draft', false, false])
        ->and([$doctor->full_name, $doctor->sex, $doctor->languages, $doctor->bmdc_number])->toBe(['Sample Nasrin Akter', 'female', ['bn', 'en'], 'SAMPLE-90210'])
        ->and([$doctor->submitted_at, $doctor->approved_at, $doctor->contact_phone])->toBe([null, null, null])
        ->and(wp11RegisterWritten()['open tickets'])->toBe(0);
    $this->assertAuthenticatedAs($user);
    expect(ApplyFixtures::props('/console/application', 'console/application/form')['profile']['fullName'])->toBe('Sample Nasrin Akter')
        ->and(session('sign_in.ticket'))->toBeNull();
});

it('writes one line about the new doctor, without the number and the PIN', function (): void {
    $phone = SignUpFixtures::proven();
    SignUpFixtures::register();

    $line = AccessFixtures::audits('doctor.registered');
    $all = json_encode(DB::table('audit_logs')->selectRaw('audit_logs::text as line')->pluck('line')->all(), JSON_THROW_ON_ERROR);
    expect($line)->toHaveCount(1)
        ->and($line[0]->subject_id)->toBe(Doctor::query()->sole()->id)
        ->and($all)->not->toContain(substr($phone, 4))->not->toContain(FlowsFixtures::PIN);
});

it('lets the new applicant sign in again with the code and the PIN', function (): void {
    SignUpFixtures::proven();
    SignUpFixtures::register();
    $user = User::query()->where('account_kind', 'doctor')->sole();
    $this->post('/sign-out');
    $this->clock->advance('2 minutes');

    FlowsFixtures::webSignIn($user, 'console')->assertRedirect('/console');
    $this->assertAuthenticatedAs($user);
});

it('gives a patient with the same number an account of a doctor beside the own one, and changes nothing there', function (): void {
    $patient = FlowsFixtures::patient();
    $row = fn (): array => (array) DB::table('users')->where('id', $patient->id)->selectRaw('users::text as line')->first();
    $before = $row();

    SignUpFixtures::proven((string) $patient->phone_enc);
    SignUpFixtures::register()->assertRedirect('/console/application');

    expect($row())->toBe($before)->and(User::query()->where('phone_hash', Bytea::literal((string) $patient->phone_hash))->count())->toBe(2);
});

it('refuses a form that is not right, says which field, and keeps the ticket and nothing that was typed', function (array $change, string ...$fields): void {
    SignUpFixtures::proven();
    $before = wp11RegisterWritten();

    SignUpFixtures::register($change)->assertStatus(303)->assertRedirect('/console/sign-up/account');

    expect(array_keys(ApplyFixtures::errors()))->toBe($fields)
        ->and(wp11RegisterWritten())->toBe($before)
        ->and(session('_old_input'))->toBeNull()
        ->and(json_encode(session()->all()))->not->toContain('Sample Nasrin')->not->toContain(FlowsFixtures::PIN);
})->with([
    'one letter' => [['name' => 'N'], 'name'],
    'a name of 121 letters' => [['name' => str_repeat('n', 121)], 'name'],
    'two lines in the name' => [['name' => "Sample\nNasrin"], 'name'],
    'no sex' => [['sex' => null], 'sex'],
    'another word for sex' => [['sex' => 'f'], 'sex'],
    'no language' => [['languages' => []], 'languages'],
    'a language twice' => [['languages' => ['bn', 'bn']], 'languages.0', 'languages.1'],
    'an unknown language' => [['languages' => ['xx']], 'languages.0'],
    'no number' => [['bmdc_number' => ''], 'bmdc_number'],
    'signs in the number' => [['bmdc_number' => 'A/12 345'], 'bmdc_number'],
    'a real number on a trial site' => [['bmdc_number' => 'A-12345'], 'bmdc_number'],
]);

it('refuses a PIN that is not right with the words of the sign-in, and keeps the ticket', function (array $change, string $problem): void {
    SignUpFixtures::proven();
    $before = wp11RegisterWritten();

    SignUpFixtures::register($change)->assertStatus(303)->assertRedirect('/console/sign-up/account');

    expect(session('auth_problem')['code'])->toBe($problem)->and(wp11RegisterWritten())->toBe($before);
})->with([
    'two different ones' => [['pin_confirmation' => '918273'], 'pin_mismatch'],
    'five digits' => [['pin' => '40719', 'pin_confirmation' => '40719'], 'pin_format'],
    'an easy one' => [['pin' => '123456', 'pin_confirmation' => '123456'], 'pin_too_easy'],
]);

it('takes a clash of the registration number: the reviewer sees it, the applicant is not told', function (): void {
    ApplyFixtures::doctor(values: ['bmdc_number' => 'SAMPLE-90210']);
    SignUpFixtures::proven();

    SignUpFixtures::register()->assertRedirect('/console/application');

    expect(Doctor::query()->where('bmdc_number', 'SAMPLE-90210')->count())->toBe(2);
});

it('uses a ticket once: 409 for the second form, and one account', function (): void {
    SignUpFixtures::proven();
    $session = session()->all();
    SignUpFixtures::register();
    auth()->logout();

    $this->withSession($session)->withHeaders(['Accept' => 'application/json'])
        ->post('/console/sign-up/account', SignUpFixtures::form())->assertStatus(409)->assertJsonPath('code', 'ticket_used');

    expect(User::query()->where('account_kind', 'doctor')->count())->toBe(1);
});

it('answers 409 when a doctor account took the number meanwhile, and writes nothing', function (): void {
    $phone = SignUpFixtures::proven();
    User::factory()->kind('doctor')->withPhone($phone)->create();
    $before = wp11RegisterWritten();

    $this->withHeaders(['Accept' => 'application/json'])->post('/console/sign-up/account', SignUpFixtures::form())
        ->assertStatus(409)->assertJsonPath('code', 'number_taken');

    expect(wp11RegisterWritten())->toBe($before);
});

it('takes no ticket of a patient sign-up, and no old one', function (): void {
    $patient = FlowsFixtures::phone();
    $this->post('/app/sign-in/code', ['phone' => $patient]);
    $this->post('/app/sign-in/verify', ['code' => FlowsFixtures::code($patient)]);
    SignUpFixtures::register()->assertRedirect('/console/sign-up');
    expect(Doctor::query()->count())->toBe(0);

    session()->flush();
    SignUpFixtures::proven();
    $this->clock->advance('2 hours');
    SignUpFixtures::register()->assertStatus(303);
    expect(Doctor::query()->count())->toBe(0);
});

it('leaves nothing behind when the last step fails', function (): void {
    SignUpFixtures::proven();
    $before = wp11RegisterWritten();
    DB::unprepared("CREATE FUNCTION wp11signup_never() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''no device today''; END';
        CREATE TRIGGER wp11signup_never BEFORE INSERT ON device_sessions FOR EACH ROW EXECUTE FUNCTION wp11signup_never();");

    SignUpFixtures::register()->assertStatus(500);

    expect(wp11RegisterWritten())->toBe($before);
    $this->assertGuest();
});

it('counts the finished form too in the limit of the address', function (): void {
    SignUpFixtures::setting('rate_limits.doctor_registration', [1, 1440]);
    SignUpFixtures::proven();

    SignUpFixtures::register()->assertStatus(429);

    expect(User::query()->where('account_kind', 'doctor')->count())->toBe(0)
        ->and(FactorsFixtures::PIN)->toBe(FlowsFixtures::PIN);
});
