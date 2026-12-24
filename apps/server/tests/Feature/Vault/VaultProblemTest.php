<?php

declare(strict_types=1);

use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\Route;

/* The refusals of the vault: one code, words in both languages, the same answer to a page and to an app. */

beforeEach(function (): void {
    Route::middleware('web')->post('/vault-problem-test/{case}', function (string $case): never {
        throw match ($case) {
            'field' => new VaultProblem('too_many_items', field: 'items', values: ['max' => 20]),
            'busy' => new VaultProblem('busy_try_again', 503, retryAfter: 5),
            'reason' => new VaultProblem('pdf_not_kept', reason: 'size', values: ['mb' => 10]),
            default => new VaultProblem('pdf_not_kept', reason: 'something_new'),
        };
    });
});

it('has the same codes in Bangla and in English, each with its own words and the same placeholders', function (): void {
    [$bn, $en] = array_map(fn (string $locale): array => json_decode((string) file_get_contents(lang_path("json/vault_errors/{$locale}.json")), true), ['bn', 'en']);
    $holes = fn (string $text): array => preg_match_all('/\{(\w+)\}/', $text, $found) > 0 ? $found[1] : [];

    expect(array_keys($bn))->toBe(array_keys($en));
    foreach ($en as $key => $text) {
        expect($bn[$key])->not->toBe($text)
            ->and($holes($bn[$key]))->toBe($holes($text));
    }
});

it('answers a JSON call with the code, the words and what the words name', function (): void {
    $this->postJson('/vault-problem-test/field')->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'too_many_items')->assertJsonPath('max', 20)
        ->assertJsonPath('errors.items.0', 'একবারে সর্বোচ্চ 20টি কাগজ শেয়ার করুন।');
});

it('says when to try again', function (): void {
    $this->postJson('/vault-problem-test/busy')->assertStatus(503)->assertHeader('Retry-After', '5')
        ->assertJsonPath('code', 'busy_try_again')->assertJsonMissingPath('errors');
});

it('names the finer reason, and has words for one it does not know', function (): void {
    $size = $this->postJson('/vault-problem-test/reason')->assertStatus(422)->assertJsonPath('reason', 'size')->json('title');
    $new = $this->postJson('/vault-problem-test/other')->assertStatus(422)->assertJsonPath('reason', 'something_new')->json('title');

    expect($size)->toBe('মূল PDF রাখা হয়নি, কারণ এটি 10 MB-এর চেয়ে বড়। পাতাগুলো সেভ হয়েছে।')
        ->and($new)->toBe('মূল PDF রাখা হয়নি। পাতাগুলো সেভ হয়েছে।');
});

it('sends an Inertia form back with the words on the field', function (): void {
    $this->from('/app/account')->post('/vault-problem-test/field', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)->assertRedirect('/app/account')->assertSessionHasErrors('items');
});
