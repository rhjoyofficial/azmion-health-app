<?php

declare(strict_types=1);

use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotifyChannel;
use App\Core\Notify\TemplateRenderer;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;

/*
 * What our texts may say (plan-WP-15 decision 10): every published text, in both languages, in every channel. An SMS can be read by
 * whoever holds the phone, so it says that there is something, never what.
 */

beforeEach(function (): void {
    MessageFixtures::boot();
});

/** @return list<object> the published texts that leave the app */
function sentTexts(): array
{
    return DB::table('notification_templates')->where('status', 'published')->where('channel', '<>', 'in_app')->orderBy('key')->get()->all();
}

it('names no value but the ones that a stranger may read', function (): void {
    $wrong = [];
    foreach (sentTexts() as $text) {
        $allowed = NoticeRules::valuesFor(NotifyChannel::from($text->channel), $text->key) ?? [];
        foreach (array_diff(app(TemplateRenderer::class)->placeholders($text->title.' '.$text->body), $allowed) as $value) {
            $wrong[] = "{$text->key} {$text->channel} {$text->locale}: {$value}";
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps names, sums and counts out of the way where they do not belong', function (NotifyChannel $channel, string $key, string $value, bool $may): void {
    $values = NoticeRules::valuesFor($channel, $key);

    expect($values === null || in_array($value, $values, true))->toBe($may);
})->with([
    [NotifyChannel::Sms, 'booking.confirmed', 'doctor', false], [NotifyChannel::Email, 'booking.doctor_new', 'doctor', false], [NotifyChannel::Push, 'booking.confirmed', 'doctor', false],
    [NotifyChannel::InApp, 'booking.confirmed', 'doctor', true], [NotifyChannel::Sms, 'accounts.deletion_kept', 'name', false],
    [NotifyChannel::Sms, 'payment.news', 'sum', false], [NotifyChannel::Email, 'payment.news', 'sum', true],
    [NotifyChannel::Email, 'staff.late', 'count', true], [NotifyChannel::Email, 'support.news', 'count', false], [NotifyChannel::Sms, 'staff.late', 'count', false],
    // How many wait, on the phones that are woken at night, and nothing else (plan-WP-15 decision 34).
    [NotifyChannel::Sms, 'staff.danger_words', 'count', true], [NotifyChannel::Sms, 'staff.danger_words', 'sum', false],
]);

// The notice centre shows the title alone when the reader may no longer see the person or the consult (decision 16).
it('holds no value but our name in a title of the app and in the subject of a mail', function (): void {
    $titles = DB::table('notification_templates')->where('status', 'published')->whereNotNull('title')->orderBy('key')->get();
    $wrong = $titles->filter(fn (object $text): bool => array_diff(app(TemplateRenderer::class)->placeholders($text->title), NoticeRules::valuesInTitle()) !== [])
        ->map(fn (object $text): string => "{$text->key} {$text->channel} {$text->locale}: {$text->title}")->values()->all();

    expect(NoticeRules::valuesInTitle())->toBe(['brand'])->and($titles->count())->toBeGreaterThan(100)->and($wrong)->toBe([]);
});

// kit/i18n/one-word.test.ts holds the pages to it (decided 25 Dec 2026); a notice and an SMS speak the same way.
it('calls a consult by the one word of the pages in Bangla', function (): void {
    $other = DB::table('notification_templates')->where('status', 'published')->where('locale', 'bn')->orderBy('key')->get()
        ->filter(fn (object $text): bool => str_contains($text->title.' '.$text->body, 'কনসাল'))->map(fn (object $text): string => "{$text->key} {$text->channel}")->values()->all();

    expect($other)->toBe([]);
});

it('says nothing about health, a complaint or a paper', function (): void {
    $words = '/test|result|pregnan|medicine|prescription|report|disease|doctor\b(?! cannot come)|speciali|complain|'
        .'পরীক্ষা|রিপোর্ট|গর্ভ|ওষুধ|প্রেসক্রিপশন|রোগ(?!ী)|বিশেষজ্ঞ|অভিযোগ/iu';
    $found = array_map(fn (object $text): string => "{$text->key} {$text->channel} {$text->locale}: {$text->body}",
        array_values(array_filter(sentTexts(), fn (object $text): bool => preg_match($words, $text->title.' '.$text->body) === 1)));

    expect($found)->toBe([]);
});

it('has every text that leaves the app in both languages, and every mail with a subject', function (): void {
    $languages = [];
    foreach (sentTexts() as $text) {
        $languages["{$text->key} {$text->channel}"][] = $text->locale;
        expect($text->channel !== 'email' || trim((string) $text->title) !== '')->toBeTrue($text->key);
    }

    expect(array_filter($languages, fn (array $has): bool => count(array_unique($has)) !== 2))->toBe([]);
});

it('has a rule or a sender of its own for every SMS, and no advertising', function (): void {
    $keys = DB::table('notification_templates')->distinct()->pluck('key')->all();
    $withoutRule = DB::table('notification_templates')->where('channel', 'sms')->where('status', 'published')->distinct()->pluck('key')
        ->reject(fn (string $key): bool => NoticeRules::of($key) !== null || preg_match('/\A(security|staff|accounts|otp)\./', $key) === 1)->values()->all();

    expect($withoutRule)->toBe([])->and(array_filter($keys, fn (string $key): bool => str_starts_with($key, 'offer.')))->toBe([]);
});

it('links only to a page behind the login, but for the two that need none', function (): void {
    $withLink = array_values(array_unique(array_map(fn (object $text): string => $text->key,
        array_filter(sentTexts(), fn (object $text): bool => preg_match('/\{\{link\}\}|https?:/', $text->body) === 1))));

    expect($withLink)->toEqualCanonicalizing([
        'security.phone_change_not_me', 'accounts.phone_move_old_number', 'accounts.phone_move_requested', 'accounts.phone_return_requested',
        // To the sign-in page of the staff.
        'staff.invite', 'staff.phone_changed_new',
    ]);
});
