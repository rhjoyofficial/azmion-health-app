<?php

declare(strict_types=1);

use App\Modules\Accounts\Actions\PublishedConsentTexts;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentPages;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiteFixtures;

/*
 * The consent texts anybody may read on the website (plan-WP-10 decision 23): the newest PUBLISHED patient text of each
 * key in the asked language, with the draft mark of the sign-up page. Nothing about who agreed, and nothing unpublished.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
});

/**
 * As in the app, one text of a key is published at a time, and one text of a tick (plan-WP-08 decision 25): the older one of
 * the key is retired first, and no text here stands at a tick of the sign-up page.
 *
 * @param  array<string, mixed>  $over
 */
function consentTextsPublished(string $key, int $version, array $over = []): ConsentDocument
{
    $row = ['key' => $key, 'version' => $version, 'locale' => 'en', 'title' => "{$key} {$version}", 'signup_tick' => null, ...$over];
    ConsentDocument::query()->where(['key' => $key, 'locale' => $row['locale'], 'status' => 'published'])->update(['status' => 'retired']);

    return ConsentDocument::factory()->published()->create($row);
}

it('gives the newest published version of each patient text in this language, the required one first', function (): void {
    consentTextsPublished('a-optional', 1, ['is_required' => false]);
    consentTextsPublished('signup', 1);
    consentTextsPublished('signup', 2);
    consentTextsPublished('signup', 3, ['body' => "First part.\n\nSecond part.\r\n\r\n  Third part.  "]);
    consentTextsPublished('signup', 4, ['locale' => 'bn', 'title' => 'Bangla only']);

    expect(app(PublishedConsentTexts::class)->handle('en'))->toBe([
        ['title' => 'signup 3', 'version' => 3, 'paragraphs' => ['First part.', 'Second part.', 'Third part.'], 'isDraft' => false],
        ['title' => 'a-optional 1', 'version' => 1, 'paragraphs' => ['Sample consent text.'], 'isDraft' => false],
    ])->and(array_column(app(PublishedConsentTexts::class)->handle('bn'), 'title'))->toBe(['Bangla only']);
});

it('never gives a draft, a retired text or a text for somebody else', function (): void {
    consentTextsPublished('signup', 1);
    ConsentDocument::factory()->create(['key' => 'signup', 'version' => 2, 'locale' => 'en', 'title' => 'Not published', 'signup_tick' => null]);
    ConsentDocument::factory()->create(['key' => 'coming', 'version' => 1, 'locale' => 'en', 'title' => 'Not published']);
    $retired = consentTextsPublished('old', 1);
    DB::table('consent_documents')->where('id', $retired->id)->update(['status' => 'retired']);
    foreach (['doctor', 'invitee', 'partner'] as $audience) {
        consentTextsPublished("for-{$audience}", 1, ['audience' => $audience]);
    }

    expect(array_column(app(PublishedConsentTexts::class)->handle('en'), 'title'))->toBe(['signup 1']);
});

it('marks a draft by the rule of the sign-up page: the mark anywhere in the text', function (): void {
    consentTextsPublished('start', 1, ['body' => ConsentPages::DRAFT_MARK.' Not final.']);
    consentTextsPublished('middle', 1, ['body' => 'Text. '.ConsentPages::DRAFT_MARK]);
    consentTextsPublished('final', 1);

    expect(array_column(app(PublishedConsentTexts::class)->handle('en'), 'isDraft', 'title'))
        ->toEqual(['final 1' => false, 'middle 1' => true, 'start 1' => true]);
});

it('is one query, and an empty list when nothing is published', function (): void {
    expect(app(PublishedConsentTexts::class)->handle('en'))->toBe([])
        ->and(SiteFixtures::queries(fn () => app(PublishedConsentTexts::class)->handle('en')))->toHaveCount(1);
});
