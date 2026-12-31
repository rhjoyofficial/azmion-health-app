<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Admin\Models\CmsEntry;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/*
 * The legal pages (WB-09, plan-WP-10 decision 23, lead decision T7): the legal texts of the CMS and the consent texts of
 * the Accounts module, each with its own draft mark. A visitor never takes a draft for final.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

/** A published consent text for patients. As in the app, one text of a key and one text of a tick is published at a time (plan-WP-08 decision 25). */
function siteLegalConsent(string $key, int $version, string $title, string $body = 'Final words.', string $locale = 'bn', bool $required = true): void
{
    ConsentDocument::query()->where(['key' => $key, 'locale' => $locale, 'status' => 'published'])->update(['status' => 'retired']);
    ConsentDocument::factory()->published()->create([
        'key' => $key, 'version' => $version, 'title' => $title, 'body' => $body, 'locale' => $locale, 'is_required' => $required,
        'signup_tick' => $key === 'optional' ? 2 : 1,
    ]);
}

/** A legal text that an admin has published as final. */
function siteLegalFinal(): CmsEntry
{
    SettingsFixtures::bootRoutes();
    config(['app.url' => SiteFixtures::PUBLIC_URL]);
    $entry = CmsFixtures::entry('legal', 'terms', 'en');
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    test()->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => CmsFixtures::newest($entry)->id, 'asFinal' => true])->assertStatus(303);

    return $entry;
}

/** @return list<bool|string> the title and the draft mark a visitor reads */
function siteLegalShown(): array
{
    $props = SiteFixturesCms::props('/en/legal/terms');

    return [$props['title'], $props['isDraft']];
}

// ----- the list -----

it('lists the live legal pages in the order of the editor, and the consent texts by title', function (): void {
    SiteFixturesCms::live('legal', 'refund', entry: ['sort' => 2], version: ['title' => 'Refund']);
    SiteFixturesCms::live('legal', 'privacy', entry: ['sort' => 1], version: ['title' => 'Privacy']);
    CmsFixtures::entry('legal', 'terms', 'bn');
    siteLegalConsent('optional', 1, 'Offers', required: false);
    siteLegalConsent('signup', 1, 'Old title');
    siteLegalConsent('signup', 2, 'Terms and privacy');

    $props = SiteFixturesCms::props('/bn/legal');

    expect($props['pages'])->toBe([['title' => 'Privacy', 'href' => '/bn/legal/privacy'], ['title' => 'Refund', 'href' => '/bn/legal/refund']])
        ->and($props['consent'])->toBe(['titles' => ['Terms and privacy', 'Offers'], 'href' => '/bn/legal/consent'])
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/legal', 'en' => '/en/legal'])
        ->and(json_encode($props))->not->toContain('Final words');
});

it('stands empty, and names no consent text that exists only in the other language', function (): void {
    siteLegalConsent('signup', 1, 'Bangla only');
    $props = SiteFixturesCms::props('/en/legal');

    expect([$props['pages'], $props['consent']])->toBe([[], null])->and($props['seo']['title'])->toBe('Legal information');
});

// ----- the consent texts -----

it('shows each consent text with its version, its paragraphs and its own draft mark', function (): void {
    siteLegalConsent('signup', 2, 'Terms', ConsentPages::DRAFT_MARK." Draft.\n\nSecond part.");
    siteLegalConsent('optional', 1, 'Offers', required: false);
    ConsentDocument::factory()->create(['key' => 'signup', 'version' => 3, 'title' => 'Coming']);

    $props = SiteFixturesCms::props('/bn/legal/consent');

    expect($props['texts'])->toBe([
        ['title' => 'Terms', 'version' => 2, 'paragraphs' => [ConsentPages::DRAFT_MARK.' Draft.', 'Second part.'], 'isDraft' => true],
        ['title' => 'Offers', 'version' => 1, 'paragraphs' => ['Final words.'], 'isDraft' => false],
    ])->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn/legal/consent');
});

it('shows the texts of the sign-up page as that page does', function (): void {
    siteLegalConsent('signup_required', 1, 'Terms', "One.\n\nTwo.");
    $signUp = ConsentPages::documents(ConsentDocument::query()->get()->keyBy('key'))[0];
    $shown = SiteFixturesCms::props('/bn/legal/consent')['texts'][0];

    expect([$shown['title'], $shown['version'], $shown['paragraphs'], $shown['isDraft']])
        ->toBe([$signUp['title'], $signUp['version'], $signUp['body'], $signUp['isDraft']]);
});

it('says of every seeded text when a patient is asked for it, in both languages', function (string $locale, array $moments): void {
    $this->seed(ConsentDocumentSeeder::class);
    $texts = ConsentDocument::query()->where(['audience' => 'patient', 'status' => 'published', 'locale' => $locale])->pluck('title', 'key')->all();

    // A new kind of patient text needs its moment in the sentence, and here.
    expect(array_keys($texts))->toEqualCanonicalizing(array_keys($moments))
        ->and(SiteFixturesCms::props("/{$locale}/legal")['consent']['titles'])->toEqualCanonicalizing(array_values($texts));

    $sentence = __('site.legal.consent_intro', locale: $locale);
    foreach ($moments as $moment) {
        expect($sentence)->toContain($moment);
    }
    expect(SiteFixturesCms::props("/{$locale}/legal/consent")['seo']['description'])->toBe($sentence);
})->with([
    'bn' => ['bn', [
        'consult_consent' => 'পরামর্শ বুক করা', 'invitee_call' => 'অন্যের কলে যোগ দেওয়া', 'referral_share' => 'আরেকজন ডাক্তারের কাছে যাওয়া', 'pharmacy_send' => 'ফার্মেসিতে প্রেসক্রিপশন পাঠানো',
        'signup_required' => 'অ্যাকাউন্ট খোলা', 'signup_optional' => 'অ্যাকাউন্ট খোলা', 'family_membership' => 'পরিবারে যোগ দেওয়া',
        'caregiver_link' => 'দেখাশোনাকারী যুক্ত করা', 'dependant_permission' => 'প্রাপ্তবয়স্ক নির্ভরশীল',
    ]],
    'en' => ['en', [
        'consult_consent' => 'book a consult', 'invitee_call' => 'join the call of somebody else', 'referral_share' => 'go to another doctor', 'pharmacy_send' => 'send a prescription to a pharmacy',
        'signup_required' => 'open an account', 'signup_optional' => 'open an account', 'family_membership' => 'join a family',
        'caregiver_link' => 'add a caregiver', 'dependant_permission' => 'adult dependant',
    ]],
]);

// ----- a legal text -----

it('shows a legal text with exactly its props and the draft mark', function (): void {
    SiteFixturesCms::live('legal', 'privacy', version: ['title' => 'Privacy', 'blocks' => [CmsFixtures::paragraph('Words.')]]);
    SiteFixturesCms::live('legal', 'privacy', 'en');

    $props = SiteFixturesCms::props('/bn/legal/privacy');

    expect(array_keys(array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']))))
        ->toEqualCanonicalizing(['site', 'seo', 'title', 'isDraft', 'blocks'])
        ->and([$props['title'], $props['isDraft'], $props['blocks']])->toBe(['Privacy', true, [CmsFixtures::paragraph('Words.')]])
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn/legal/privacy')
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/legal/privacy', 'en' => '/en/legal/privacy']);
});

it('keeps a final text final while a newer version is only saved, or scheduled as final', function (): void {
    $entry = siteLegalFinal();
    expect(siteLegalShown())->toBe(['Title en 1', false]);

    $newer = CmsFixtures::version($entry, ['title' => 'Coming words']);
    expect(siteLegalShown())->toBe(['Title en 1', false]);

    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $newer->id, 'scheduledFor' => '2027-01-20 10:00', 'asFinal' => true])->assertStatus(303);
    expect(siteLegalShown())->toBe(['Title en 1', false]);
});

it('marks the text a draft at once when a content editor schedules a newer one: the known, safe case', function (): void {
    $entry = siteLegalFinal();
    SettingsFixtures::adminLogin(['CE']);
    $this->post("/admin/cms/entries/{$entry->id}/publish", ['versionId' => CmsFixtures::version($entry)->id, 'scheduledFor' => '2027-01-21 10:00'])->assertStatus(303);

    expect(siteLegalShown())->toBe(['Title en 1', true]);
});

it('stays under the ceiling: five reads (decision 35)', function (string $address): void {
    SiteFixturesCms::live('legal', 'privacy');
    siteLegalConsent('signup', 1, 'Terms');
    siteLegalConsent('optional', 1, 'Offers');

    expect(count(SiteFixturesCms::pageReads($address)))->toBeLessThanOrEqual(5);
})->with(['/bn/legal', '/bn/legal/consent', '/bn/legal/privacy']);
