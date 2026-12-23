<?php

declare(strict_types=1);

use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/* The questions page (WB-06, plan-WP-10 decision 21): one topic for each live entry that holds a question. */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

it('shows a topic for each live entry with a question, in the order of the editor, and only its questions', function (): void {
    SiteFixturesCms::live('faq', 'pay', entry: ['sort' => 2], version: ['title' => 'Paying', 'blocks' => [SiteFixturesCms::faq('How?')]]);
    SiteFixturesCms::live('faq', 'book', entry: ['sort' => 1], version: ['title' => 'Booking', 'blocks' => [
        CmsFixtures::paragraph('Words between.'), SiteFixturesCms::faq('When?'),
        ['type' => 'faq', 'question' => 'Where?', 'answer' => [['text' => 'Here', 'marks' => ['bold'], 'href' => '/bn/doctors'], ['text' => ' or there', 'href' => '/admin']]],
    ]]);
    SiteFixturesCms::live('faq', 'empty', version: ['title' => 'No question']);
    CmsFixtures::entry('faq', 'draft', 'bn');
    SiteFixturesCms::live('faq', 'pay', 'en');

    $props = SiteFixturesCms::props('/bn/faq');

    expect($props['topics'])->toBe([
        ['title' => 'Booking', 'questions' => [
            ['question' => 'When?', 'answer' => [['text' => 'An answer.']]],
            ['question' => 'Where?', 'answer' => [['text' => 'Here', 'marks' => ['bold'], 'href' => '/bn/doctors'], ['text' => ' or there']]],
        ]],
        ['title' => 'Paying', 'questions' => [['question' => 'How?', 'answer' => [['text' => 'An answer.']]]]],
    ])->and(array_keys(array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']))))->toEqualCanonicalizing(['site', 'seo', 'topics'])
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn/faq')
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/faq', 'en' => '/en/faq']);
});

it('stands empty with a built-in title', function (): void {
    $props = SiteFixturesCms::props('/en/faq');

    expect($props['topics'])->toBe([])->and($props['seo']['title'])->toBe('Questions and answers');
});

it('reads at most four times, however many topics there are', function (): void {
    for ($number = 1; $number <= 5; $number++) {
        SiteFixturesCms::live('faq', "topic-{$number}", version: ['blocks' => [SiteFixturesCms::faq('Why?')]]);
    }

    expect(count(SiteFixturesCms::pageReads('/bn/faq')))->toBeLessThanOrEqual(4);
});
