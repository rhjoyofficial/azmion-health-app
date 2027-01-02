<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentDocument;
use Database\Seeders\Accounts\ConsentDocumentSeeder;

/*
 * Every consent text of the app has a name in words: in the history of the patient and in the consent log of staff. Without it both
 * pages show the key of the text, and a patient reads "consult_consent".
 */

it('has words for every consent text that exists', function (): void {
    $this->seed(ConsentDocumentSeeder::class);
    $keys = ConsentDocument::query()->distinct()->orderBy('key')->pluck('key')->all();
    $known = (string) file_get_contents(resource_path('js/kit/accounts/consent-words.ts'));
    $missing = [];
    foreach ($keys as $key) {
        foreach (['en', 'bn'] as $locale) {
            $words = json_decode((string) file_get_contents(lang_path("json/accounts/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            foreach (["accounts.consent.document.{$key}", "accounts.admin.text_key.{$key}"] as $name) {
                if (! isset($words[$name])) {
                    $missing[] = "{$locale}: {$name}";
                }
            }
        }
        if (! str_contains($known, "'{$key}',")) {
            $missing[] = "consent-words.ts: {$key}";
        }
    }

    expect(count($keys))->toBeGreaterThan(9)->and($missing)->toBe([]);
});
