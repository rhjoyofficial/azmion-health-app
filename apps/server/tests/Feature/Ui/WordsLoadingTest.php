<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use Tests\Support\SiteFixtures;

/*
 * NFR-03: a request reads the word files its texts come from (lang/json/<name>/<language>.json) and no others. With all of
 * them, more than thirty, a page of the website spent more time on words than on anything else. Nothing is kept from one
 * request to the next, so there is nothing to clear: a changed file counts from the next request on.
 */

/** @return list<string> the word files read so far in a language, by their names */
function wordsLoadingNames(string $locale): array
{
    /** @var array<string, array<string, array<string, array<string, string>>>> $loaded */
    $loaded = (fn (): array => $this->loaded)->call(app('translator'));
    $names = array_unique(array_map(fn (string $key): string => explode('.', $key)[0], array_keys($loaded['*']['*'][$locale] ?? [])));
    sort($names);

    return $names;
}

it('reads only the file a text comes from, in the language asked for', function (): void {
    app()->setLocale('bn');

    expect(Words::get('nav.website.find_doctor'))->not->toBe('nav.website.find_doctor')
        ->and(wordsLoadingNames('bn'))->toBe(['nav'])
        ->and(wordsLoadingNames('en'))->toBe([])
        ->and(__('site.doctors.heading', [], 'en'))->not->toBe('site.doctors.heading')
        ->and(wordsLoadingNames('en'))->toBe(['site'])
        ->and(wordsLoadingNames('bn'))->toBe(['nav']);
});

it('answers in the language of the moment when one process changes it again and again, as a worker of the queue does', function (): void {
    $text = fn (string $locale): string => json_decode((string) file_get_contents(lang_path("json/auth_errors/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR)['auth_errors.too_many_attempts'];
    $filled = fn (string $locale): string => str_replace('{m}', '5', $text($locale));

    expect($text('bn'))->not->toBe($text('en'));
    foreach (['bn', 'en', 'bn', 'bn', 'en'] as $locale) {
        app()->setLocale($locale);
        expect(Words::get('auth_errors.too_many_attempts', ['m' => 5]))->toBe($filled($locale))
            // The texts of Laravel follow too, and a text named with its language does not change the language.
            ->and(__('validation.required'))->toBe((require lang_path("{$locale}/validation.php"))['required'])
            ->and(__('auth_errors.too_many_attempts', [], $locale === 'bn' ? 'en' : 'bn'))->toBe($text($locale === 'bn' ? 'en' : 'bn'));
    }
});

it('finds every text of every word file in both languages', function (string $locale): void {
    $wrong = [];
    $count = 0;
    foreach (glob(lang_path("json/*/{$locale}.json")) ?: [] as $file) {
        foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) as $key => $value) {
            $count++;
            // A key that does not begin with the name of its folder would never be found.
            if (! str_starts_with($key, basename(dirname($file)).'.') || __($key, [], $locale) !== $value) {
                $wrong[] = $key;
            }
        }
    }

    expect($wrong)->toBe([])->and($count)->toBeGreaterThan(5_000);
})->with(['bn', 'en']);

it('answers as before for a text that is not there, and for the texts of the framework', function (): void {
    app()->setLocale('bn');

    expect(__('site.no_such_text'))->toBe('site.no_such_text')
        ->and(__('no_such_file.text'))->toBe('no_such_file.text')
        ->and(__('../site/bn.x'))->toBe('../site/bn.x')
        ->and(__('One plain sentence.'))->toBe('One plain sentence.')
        ->and(Lang::has('site.doctors.heading'))->toBeTrue()
        ->and(Lang::has('site.no_such_text'))->toBeFalse()
        ->and(Lang::hasForLocale('site.doctors.heading', 'en'))->toBeTrue()
        ->and(__('validation.required', ['attribute' => 'x']))->not->toBe('validation.required');
});

it('reads for a page of the website only the words of the website', function (string $address): void {
    SiteFixtures::boot();
    SiteFixtures::content();
    app()->forgetInstance('translator');
    Lang::clearResolvedInstances();

    $this->get($address)->assertOk();

    $site = json_decode((string) file_get_contents(resource_path('js/kit/i18n/site-words.json')), true, flags: JSON_THROW_ON_ERROR);
    expect(wordsLoadingNames('bn'))->not->toBe([])
        ->and(array_values(array_diff(wordsLoadingNames('bn'), $site)))->toBe([])
        ->and(wordsLoadingNames('en'))->toBe([]);
})->with(['/bn', '/bn/doctors', '/bn/faq']);
