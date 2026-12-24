<?php

declare(strict_types=1);

use App\Modules\Vault\Support\VaultProblem;

/* The words for a search word that is too short, too long or cannot be decoded (contract of the vault pages, `errors.search`). */

it('says how long a search word may be, in both languages, and never repeats the word', function (string $locale, string $words): void {
    app()->setLocale($locale);
    $problem = new VaultProblem('search_length', field: 'search', values: ['min' => 2, 'max' => 60]);

    expect($problem->words())->toBe($words)
        ->and($problem->status)->toBe(422);
})->with([
    'bangla' => ['bn', '2 থেকে 60টি অক্ষর লিখুন।'],
    'english' => ['en', 'Type 2 to 60 characters.'],
]);
