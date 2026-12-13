<?php

declare(strict_types=1);

use App\Http\Dev\UiKitValidateRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

// Server validation messages in Bangla and English (plan-WP-06 decision 16): the dev FormRequest
// behind the gallery's live form, with translated field names and the same format hints the
// browser fields show.

function uiValidateLocks(bool $open): void
{
    app()->detectEnvironment(fn (): string => $open ? 'local' : 'testing');
    config(['app.debug' => $open, 'app.dev_ui_kit' => $open]);
}

/**
 * @param  array<string, mixed>  $data
 */
function uiValidatePost(string $locale, array $data): TestResponse
{
    // The dev locks make the app "local", where the CSRF check runs even in tests: send a token.
    // JSON requests carry cookies only with withCredentials().
    return test()->withSession(['_token' => 'ui-validate'])
        ->withHeader('X-CSRF-TOKEN', 'ui-validate')
        ->withCredentials()
        ->withUnencryptedCookie('locale', $locale)
        ->postJson('/_ui-test/validate', $data);
}

beforeEach(function (): void {
    Route::middleware('web')
        ->post('/_ui-test/validate', fn (UiKitValidateRequest $request) => response()->noContent())
        ->defaults('surface', 'admin');
    uiValidateLocks(true);
});

/** @return array<string, mixed> */
function uiValidateBadInput(): array
{
    return [
        'phone' => '01712345678',
        'amount' => '12.5',
        'date_of_birth' => '31/02/2027',
        'appointment_time' => '7:30 pm',
        'visit_type' => 'home',
        'notes' => str_repeat('a', 501),
        'report' => UploadedFile::fake()->create('notes.docx', 10, 'application/msword'),
    ];
}

it('answers in Bangla with Bangla field names', function (): void {
    uiValidatePost('bn', uiValidateBadInput())
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'name' => 'পুরো নাম দিন।',
            'phone' => '+880 এর পরে 1 দিয়ে শুরু করে 10টি সংখ্যা লিখুন।',
            'amount' => 'শুধু পূর্ণ টাকা লিখুন, পয়সা ছাড়া। যেমন 1250।',
            'date_of_birth' => 'দিন/মাস/বছর এভাবে লিখুন, যেমন 12/03/1968।',
            'appointment_time' => 'সময় লিখুন এভাবে: 7:30 pm বা 19:30।',
            'visit_type' => 'বেছে নেওয়া দেখানোর ধরন ঠিক নেই। তালিকা থেকে একটি বেছে নিন।',
            'notes' => 'নোট 500 অক্ষরের বেশি লেখা যাবে না।',
            'consent' => 'শর্তাবলি মেনে নিন।',
            'report' => 'রিপোর্ট এর ধরন এগুলোর একটি হতে হবে: pdf, jpg, png।',
        ]);
});

it('answers in English with English field names', function (): void {
    uiValidatePost('en', uiValidateBadInput())
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'name' => 'The full name field is required.',
            'phone' => 'Enter 10 digits after +880, starting with 1.',
            'amount' => 'Use whole taka only, without paisa. For example 1250.',
            'date_of_birth' => 'Use DD/MM/YYYY, for example 12/03/1968.',
            'appointment_time' => 'Use a time like 7:30 pm or 19:30.',
            'visit_type' => 'The selected visit type is invalid.',
            'notes' => 'The notes field must not be greater than 500 characters.',
            'consent' => 'The terms field must be accepted.',
            'report' => 'The report field must be a file of type: pdf, jpg, png.',
        ]);
});

it('refuses a future date of birth and a too large amount in both languages', function (): void {
    $data = ['date_of_birth' => '2999-01-01', 'amount' => 1000001];

    uiValidatePost('bn', $data)->assertJsonValidationErrors([
        'date_of_birth' => 'আজ বা তার আগের তারিখ বেছে নিন।',
        'amount' => 'টাকার পরিমাণ 1000000 এর বেশি হতে পারবে না।',
    ]);
    uiValidatePost('en', $data)->assertJsonValidationErrors([
        'date_of_birth' => 'Choose today or an earlier date.',
        'amount' => 'The amount field must not be greater than 1000000.',
    ]);
});

it('accepts what the group F fields send', function (): void {
    uiValidatePost('bn', [
        'name' => 'রহিমা বেগম',
        'phone' => '+8801712345678',
        'amount' => 1250,
        'date_of_birth' => '1968-03-12',
        'appointment_time' => '19:30',
        'visit_type' => 'video',
        'consent' => '1',
        'report' => UploadedFile::fake()->create('cbc.pdf', 100, 'application/pdf'),
    ])->assertNoContent();
});

it('is closed unless the dev locks are open', function (): void {
    uiValidateLocks(false);

    uiValidatePost('en', ['name' => 'x'])->assertNotFound(); // like every dev route (R10)
});

it('has a Bangla line for every rule of the English file', function (): void {
    $en = require lang_path('en/validation.php');
    $bn = require lang_path('bn/validation.php');

    $flatten = function (array $lines, string $prefix = '') use (&$flatten): array {
        $keys = [];
        foreach ($lines as $key => $line) {
            if (in_array($key, ['custom', 'attributes'], true)) {
                continue;
            }
            $keys = is_array($line) ? [...$keys, ...$flatten($line, "{$prefix}{$key}.")] : [...$keys, $prefix.$key];
        }

        return $keys;
    };

    expect($flatten($bn))->toEqualCanonicalizing($flatten($en));

    foreach ($flatten($bn) as $key) {
        expect(data_get($bn, $key))->toBeString()->not->toBe('')->not->toContain("\u{2014}");
    }
});
