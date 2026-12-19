<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Notify\Models\MessageLog;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Models\DeviceSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AccountsFlowsFixtures;
use Tests\Support\FlowsFixtures;

// plan-WP-07 decision 42, spec/05 1.3 (verifier round 2, N6): on /api/v1 the problem titles and the validation
// messages follow `Accept-Language`, among the enabled languages only (plan-WP-06 decisions 14 to 17), with q-values
// and region tags; no usable header means the patient-side default (Bangla). The stable `code` never changes with the
// language. The web keeps the page language (the `locale` cookie, else the surface default). Before: the API
// answered in Bangla whatever the header said.

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
});

const N6_CODE_INVALID = ['bn' => 'কোডটি ভুল বা মেয়াদ শেষ।', 'en' => 'This code is wrong or has expired.'];

/** @return array<string, string> */
function n6Headers(?string $acceptLanguage): array
{
    return $acceptLanguage === null ? [] : ['Accept-Language' => $acceptLanguage];
}

/** A wrong code on POST /api/v1/auth/otp/verify for a fresh number, with this Accept-Language (null: no header). */
function n6WrongCode(?string $acceptLanguage): TestResponse
{
    Cache::flush();
    app('auth')->forgetGuards();
    $phone = FlowsFixtures::phone();
    test()->postJson('/api/v1/auth/otp/request', ['phone' => $phone], n6Headers($acceptLanguage))->assertStatus(202);
    $right = (string) FlowsFixtures::code($phone);

    return test()->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => $right === '111111' ? '222222' : '111111'], n6Headers($acceptLanguage));
}

function n6Setting(string $key, mixed $value): void
{
    DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value)]);
    app(SettingsService::class)->forget([$key]);
}

/** The text of the newest SMS the message log holds for a phone. */
function n6Sms(string $phone): string
{
    return (string) MessageLog::query()->where('to_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))
        ->orderByDesc('created_at')->orderByDesc('id')->value('body_enc');
}

it('answers a wrong code in the language of Accept-Language, with the same code', function (?string $header, string $locale): void {
    $answer = n6WrongCode($header);

    $answer->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'code_invalid')
        ->assertJsonPath('title', N6_CODE_INVALID[$locale])
        ->assertJsonPath('detail', N6_CODE_INVALID[$locale]);
})->with([
    'en' => ['en', 'en'],
    'a browser header with a region and q-values (verifier)' => ['en-US,en;q=0.9', 'en'],
    'en-GB' => ['en-GB', 'en'],
    'upper case' => ['EN', 'en'],
    'an underscore region' => ['en_US', 'en'],
    'English preferred by q over Bangla' => ['bn;q=0.2, en;q=0.9', 'en'],
    'an unsupported first choice, English second' => ['fr-FR, en;q=0.5', 'en'],
    'English above the wildcard' => ['*;q=0.1, en;q=0.9', 'en'],
    'a long browser list' => ['de, fr;q=0.9, en;q=0.8, bn;q=0.7', 'en'],
    'Bangla refused (q=0), anything else welcome' => ['bn;q=0, *', 'en'],
    'bn' => ['bn', 'bn'],
    'bn-BD' => ['bn-BD', 'bn'],
    'mixed case region' => ['BN-bd', 'bn'],
    'a Bangla browser header' => ['bn-BD,bn;q=0.9,en;q=0.8', 'bn'],
    'Bangla preferred by q over English' => ['en;q=0.1, bn;q=0.9', 'bn'],
    'no header' => [null, 'bn'],
    'an empty header' => ['', 'bn'],
    'the wildcard alone' => ['*', 'bn'],
    'the wildcard above English: the server chooses' => ['*, en;q=0.5', 'bn'],
    'only unsupported languages' => ['fr-FR, de;q=0.8', 'bn'],
    'English marked not acceptable (q=0)' => ['en;q=0', 'bn'],
    'nothing acceptable' => ['en;q=0, bn;q=0', 'bn'],
    'a three letter code is not English' => ['eng', 'bn'],
    'a word that only starts with en' => ['english', 'bn'],
]);

it('never errors on a hostile or oversized Accept-Language', function (string $header): void {
    $answer = n6WrongCode($header);

    $answer->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'code_invalid');
    expect(array_values(N6_CODE_INVALID))->toContain($answer->json('title'));
})->with([
    'separators only' => [';;;,,,==='],
    'a comma' => [','],
    'a quote' => ['"'],
    'an open quote' => ['en;q="0.5'],
    'q without a value' => ['en;q='],
    'q that is not a number' => ['en;q=abc'],
    'q that overflows' => ['en;q=1e999'],
    'a negative q' => ['en;q=-1'],
    'q repeated' => ['bn;q=0.5;q=0.9;;'],
    'a null byte' => ["en\0"],
    'a line break' => ["en\r\nX-Injected: 1"],
    'bytes that are not UTF-8' => ["\xff\xfe\xfd"],
    'markup' => ['<script>alert(1)</script>'],
    'a path' => ['../../etc/passwd'],
    '100,000 letters' => [str_repeat('a', 100000)],
    '20,000 times en' => [str_repeat('en,', 20000)],
    '5,000 unknown ranges, then en' => [str_repeat('xx-YY;q=0.1,', 5000).'en'],
    '300 unknown ranges inside the size limit' => [str_repeat('xx,', 300).'en'],
]);

it('ignores an oversized header instead of reading it: the default language answers', function (): void {
    n6WrongCode(str_repeat('xx-YY;q=0.1,', 5000).'en')->assertJsonPath('title', N6_CODE_INVALID['bn']);
    n6WrongCode(str_repeat('xx,', 300).'en')->assertJsonPath('title', N6_CODE_INVALID['en']);
});

it('answers validation messages and the validation title in the language of Accept-Language', function (?string $header, string $title, string $message): void {
    Cache::flush();

    $answer = $this->postJson('/api/v1/auth/otp/request', [], n6Headers($header));

    $answer->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('title', $title)
        ->assertJsonPath('errors', ['phone' => [$message]]);
})->with([
    'en' => ['en', 'Some details are not right. Check them and try again.', 'The phone field is required.'],
    'en-US with q-values' => ['en-US,en;q=0.9', 'Some details are not right. Check them and try again.', 'The phone field is required.'],
    'bn' => ['bn', 'কিছু তথ্য ঠিক নেই। দেখে আবার চেষ্টা করুন।', 'ফোন নম্বর দিন।'],
    'no header' => [null, 'কিছু তথ্য ঠিক নেই। দেখে আবার চেষ্টা করুন।', 'ফোন নম্বর দিন।'],
]);

it('answers the under-16 sign-up refusal on the API in the language of Accept-Language', function (?string $header, string $message): void {
    Cache::flush();
    [, $ticket] = AccountsFlowsFixtures::signUpTicket();
    $young = $this->clock->now()->subYears(15)->format('Y-m-d');

    $answer = $this->postJson('/api/v1/auth/register', AccountsFlowsFixtures::registerBody($ticket, ['birth_date' => $young]), n6Headers($header));

    $answer->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.birth_date.0', $message);
})->with([
    'en' => ['en', 'You must be at least 16 years old. A parent or guardian can add you as a family member.'],
    'bn' => ['bn', 'আপনার বয়স অন্তত 16 বছর হতে হবে। বাবা-মা বা অভিভাবক আপনাকে পরিবারের সদস্য হিসেবে যোগ করতে পারেন।'],
    'no header' => [null, 'আপনার বয়স অন্তত 16 বছর হতে হবে। বাবা-মা বা অভিভাবক আপনাকে পরিবারের সদস্য হিসেবে যোগ করতে পারেন।'],
]);

it('answers the 429 title in the language of Accept-Language', function (?string $header, string $locale): void {
    Cache::flush();
    n6Setting('rate_limits.public', [1, 1]);
    $this->getJson('/api/v1/consent-texts/current', n6Headers($header))->assertOk();

    $answer = $this->getJson('/api/v1/consent-texts/current', n6Headers($header));

    $answer->assertStatus(429)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'too_many_attempts')
        ->assertJsonPath('title', str_replace('{m}', '1', (string) trans('auth_errors.too_many_attempts', [], $locale)));
    expect(trans('auth_errors.too_many_attempts', [], 'en'))->not->toBe(trans('auth_errors.too_many_attempts', [], 'bn'));
})->with([
    'en' => ['en-US,en;q=0.9', 'en'],
    'bn' => ['bn-BD', 'bn'],
    'no header' => [null, 'bn'],
]);

it('answers the refusals of signed-in routes and of the framework in the language of Accept-Language', function (?string $header, string $locale): void {
    $patient = FlowsFixtures::patient();
    [$token] = FlowsFixtures::appToken($patient);
    $other = DeviceSession::factory()->create(['user_id' => FlowsFixtures::patient()->id]);
    $call = function (string $method, string $uri, ?string $bearer) use ($header): TestResponse {
        app('auth')->forgetGuards();

        return test()->json($method, $uri, [], n6Headers($header) + ($bearer === null ? [] : ['Authorization' => "Bearer {$bearer}"]));
    };
    $title = fn (string $code): string => (string) trans("auth_errors.{$code}", [], $locale);

    // 401 from the guard, 403 from the ability check, 404 from the action, 404 outside every route, 405.
    $call('GET', '/api/v1/me/devices', null)->assertStatus(401)->assertJsonPath('code', 'token_revoked')->assertJsonPath('title', $title('token_revoked'));
    $call('POST', '/api/v1/me/two-factor/recovery-codes', $token)->assertStatus(403)->assertJsonPath('code', 'forbidden')->assertJsonPath('title', $title('forbidden'));
    $call('DELETE', "/api/v1/me/devices/{$other->getKey()}", $token)->assertStatus(404)->assertJsonPath('code', 'not_found')->assertJsonPath('title', $title('not_found'));
    $call('GET', '/api/v1/no-such-thing', $token)->assertStatus(404)->assertJsonPath('code', 'not_found')->assertJsonPath('title', $title('not_found'));
    $call('DELETE', '/api/v1/auth/otp/request', null)->assertStatus(405)->assertJsonPath('code', 'method_not_allowed')->assertJsonPath('title', $title('method_not_allowed'));

    // 423 from the token check (EnsureTokenFresh answers by itself).
    $patient->forceFill(['status' => 'locked'])->save();
    $call('GET', '/api/v1/me/devices', $token)->assertStatus(423)->assertJsonPath('code', 'account_locked')->assertJsonPath('title', $title('account_locked'));

    foreach (['token_revoked', 'forbidden', 'not_found', 'method_not_allowed', 'account_locked'] as $code) {
        expect(trans("auth_errors.{$code}", [], 'en'))->not->toBe(trans("auth_errors.{$code}", [], 'bn'))->not->toBe("auth_errors.{$code}");
    }
})->with([
    'en' => ['en-US,en;q=0.9', 'en'],
    'bn' => ['bn-BD', 'bn'],
    'no header' => [null, 'bn'],
]);

it('answers an unexpected error in the language of Accept-Language, also when the settings cannot be read', function (): void {
    DB::statement('ALTER TABLE setting_definitions RENAME TO setting_definitions_gone');
    app(SettingsService::class)->forget(['lang.enabled', 'lang.patient_default']);
    Cache::flush();

    foreach (['en' => 'en', 'bn-BD' => 'bn', '' => 'bn'] as $header => $locale) {
        $this->getJson('/api/v1/no-such-thing', n6Headers($header === '' ? null : $header))->assertStatus(404)
            ->assertJsonPath('code', 'not_found')->assertJsonPath('title', trans('auth_errors.not_found', [], $locale));
    }
});

it('the SMS language of a code request stays the `locale` field, else the language of the request', function (array $body, ?string $header, bool $bangla): void {
    Cache::flush();
    $phone = FlowsFixtures::phone();

    $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone] + $body, n6Headers($header))->assertStatus(202);

    $sms = n6Sms($phone);
    expect($sms)->toContain((string) FlowsFixtures::code($phone))
        ->and(preg_match('/\p{Bengali}/u', $sms) === 1)->toBe($bangla);
})->with([
    'no field, no header: Bangla' => [[], null, true],
    'no field, Accept-Language en: English' => [[], 'en-US,en;q=0.9', false],
    'no field, Accept-Language bn: Bangla' => [[], 'bn-BD', true],
    'field en, no header: English' => [['locale' => 'en'], null, false],
    'field en beats Accept-Language bn' => [['locale' => 'en'], 'bn', false],
    'field bn beats Accept-Language en' => [['locale' => 'bn'], 'en', true],
]);

it('the language of one request never carries over to the next', function (): void {
    n6WrongCode('en')->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode(null)->assertJsonPath('title', N6_CODE_INVALID['bn']);
    n6WrongCode('bn')->assertJsonPath('title', N6_CODE_INVALID['bn']);
    n6WrongCode('en-GB')->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode('fr')->assertJsonPath('title', N6_CODE_INVALID['bn']);
});

it('offers only the enabled languages (lang.enabled)', function (): void {
    n6Setting('lang.enabled', ['bn']);
    n6WrongCode('en')->assertJsonPath('title', N6_CODE_INVALID['bn']);
    n6WrongCode('en-US,en;q=0.9')->assertJsonPath('title', N6_CODE_INVALID['bn']);

    n6Setting('lang.enabled', ['en']);
    n6WrongCode('bn')->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode(null)->assertJsonPath('title', N6_CODE_INVALID['en']);
});

it('without a usable header the API answers in the patient-side default language (lang.patient_default)', function (): void {
    n6WrongCode(null)->assertJsonPath('title', N6_CODE_INVALID['bn']);

    n6Setting('lang.patient_default', 'en');
    n6WrongCode(null)->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode('fr-FR')->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode('*')->assertJsonPath('title', N6_CODE_INVALID['en']);
    n6WrongCode('bn')->assertJsonPath('title', N6_CODE_INVALID['bn']);
});

it('the API never reads the page language cookie', function (): void {
    Cache::flush();

    $this->withCredentials()->withUnencryptedCookie('locale', 'en')->postJson('/api/v1/auth/otp/request', [])->assertStatus(422)
        ->assertJsonPath('errors.phone.0', 'ফোন নম্বর দিন।');
});

// The web keeps the page language: the `locale` cookie, else the surface default; Accept-Language is not read.

it('leaves the web alone: a page follows the cookie or the surface default, never Accept-Language', function (): void {
    $this->withoutVite();

    $this->get('/app/sign-in', ['Accept-Language' => 'en-US,en;q=0.9'])->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('prefs.locale', 'bn'));
    $this->get('/admin/sign-in', ['Accept-Language' => 'bn-BD'])->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('prefs.locale', 'en'));
    $this->withUnencryptedCookie('locale', 'en')->get('/app/sign-in', ['Accept-Language' => 'bn'])->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('prefs.locale', 'en'));
});

it('leaves the web alone: a web form refused as JSON answers in the page language', function (): void {
    Cache::flush();
    $bangla = $this->postJson('/app/sign-in/code', [], ['Accept-Language' => 'en'])->assertStatus(422)->json('errors.phone.0');

    Cache::flush();
    $english = $this->withCredentials()->withUnencryptedCookie('locale', 'en')->postJson('/app/sign-in/code', [], ['Accept-Language' => 'bn'])
        ->assertStatus(422)->json('errors.phone.0');

    expect($bangla)->toBeString()->toMatch('/\p{Bengali}/u')
        ->and($english)->toBeString()->not->toBe('')->not->toMatch('/\p{Bengali}/u');
});

it('leaves the web alone: a web request after an API request is not answered in the API caller\'s language', function (): void {
    n6WrongCode('en')->assertStatus(422);

    Cache::flush();
    $message = $this->postJson('/app/sign-in/code', [])->assertStatus(422)->json('errors.phone.0');

    expect($message)->toBeString()->toMatch('/\p{Bengali}/u');
});
