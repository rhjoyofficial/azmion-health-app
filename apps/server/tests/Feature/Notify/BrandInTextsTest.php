<?php

declare(strict_types=1);

use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\Pot;
use App\Core\Notify\SmsLength;
use App\Core\Notify\SmsTexts;
use App\Core\Notify\TemplateRenderer;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\MessageFixtures;

/*
 * Our name in the texts (plan-WP-15 decision 5): always `{{brand}}`, never letters, so a new name is in every message at once; and
 * how many SMS each text costs.
 */

beforeEach(function (): void {
    MessageFixtures::boot();
});

it('holds our name as letters in no published text of any channel', function (): void {
    $found = DB::table('notification_templates')->where('status', 'published')->get()
        ->filter(fn (object $text): bool => preg_match('/Dorodi|দরদী/iu', $text->title.' '.$text->body) === 1)
        ->map(fn (object $text): string => "{$text->key} {$text->channel} {$text->locale}")->values()->all();

    expect($found)->toBe([]);
});

it('keeps the first version of an old text as retired, publishes one with the same words, and does it once', function (): void {
    $this->seed(NotificationTemplateSeeder::class);
    $versions = DB::table('notification_templates')->where('key', 'staff.invite')->where('channel', 'sms')->where('locale', 'en')->orderBy('version')->get();

    expect($versions->pluck('status')->all())->toBe(['retired', 'published'])
        ->and(str_replace('{{brand}}', 'Dorodi', $versions[1]->body))->toBe($versions[0]->body);
});

it('leaves a text alone that somebody has changed since', function (): void {
    DB::table('notification_templates')->where('key', 'staff.invite')->where('channel', 'sms')->where('locale', 'en')->where('status', 'published')->update(['status' => 'retired']);
    DB::table('notification_templates')->insert(['key' => 'staff.invite', 'channel' => 'sms', 'locale' => 'en', 'version' => 3, 'status' => 'published', 'body' => 'Welcome to Dorodi.', 'edited_by' => MessageFixtures::login()->id]);
    $this->seed(NotificationTemplateSeeder::class);

    expect(DB::table('notification_templates')->where('key', 'staff.invite')->where('channel', 'sms')->where('locale', 'en')->where('status', 'published')->value('body'))->toBe('Welcome to Dorodi.');
});

it('leaves a published text also where somebody has a newer draft, and does not touch the draft', function (): void {
    $text = ['key' => 'test.old_text', 'channel' => 'sms', 'locale' => 'en'];
    DB::table('notification_templates')->insert([...$text, 'version' => 1, 'status' => 'published', 'body' => 'Dorodi: hello.', 'edited_by' => NotificationTemplate::SEEDED_BY]);
    DB::table('notification_templates')->insert([...$text, 'version' => 2, 'status' => 'draft', 'body' => 'Good morning.', 'edited_by' => MessageFixtures::login()->id]);
    $this->seed(NotificationTemplateSeeder::class);
    $this->seed(NotificationTemplateSeeder::class);

    expect(DB::table('notification_templates')->where($text)->orderBy('version')->get()->map(fn (object $one): string => "{$one->version} {$one->status} {$one->body}")->all())
        ->toBe(['1 retired Dorodi: hello.', '2 draft Good morning.', '3 published {{brand}}: hello.']);
});

/** The notices of the move of a child to an own account: their first version names the child in the title. */
const OWN_ACCOUNT_STEPS = ['accounts.own_account_offer', 'accounts.own_account_move_started', 'accounts.own_account_move_refused', 'accounts.own_account_move_stopped', 'accounts.own_account_move_done'];

it('takes the name of a child out of a title, keeps it in the text below, and still tells the five steps apart', function (string $locale): void {
    $this->seed(NotificationTemplateSeeder::class);
    $titles = [];
    foreach (OWN_ACCOUNT_STEPS as $key) {
        $versions = DB::table('notification_templates')->where(['key' => $key, 'channel' => 'in_app', 'locale' => $locale])->orderBy('version')->get();
        expect($versions->pluck('status')->all())->toBe(['retired', 'published'], $key)
            ->and($versions[0]->title)->toContain('{{name}}')
            ->and($versions[1]->title)->not->toContain('{{')
            ->and($versions[1]->body)->toBe($versions[0]->body)->toContain('{{name}}');
        $titles[] = $versions[1]->title;
    }

    expect(array_unique($titles))->toHaveCount(5);
})->with(['bn', 'en']);

it('gives no title to an SMS of such a key: only our name is put in', function (): void {
    $text = ['key' => 'accounts.own_account_offer', 'channel' => 'sms', 'locale' => 'en'];
    DB::table('notification_templates')->insert([...$text, 'version' => 1, 'status' => 'published', 'body' => 'Dorodi: hello.', 'edited_by' => NotificationTemplate::SEEDED_BY]);
    $this->seed(NotificationTemplateSeeder::class);

    expect(DB::table('notification_templates')->where($text)->orderBy('version')->get()->map(fn (object $one): array => [$one->status, $one->title, $one->body])->all())
        ->toBe([['retired', null, 'Dorodi: hello.'], ['published', null, '{{brand}}: hello.']]);
});

it('leaves such a title alone where the office has written its own', function (): void {
    $office = MessageFixtures::login()->id;
    foreach (OWN_ACCOUNT_STEPS as $key) {
        $text = ['key' => $key, 'channel' => 'in_app', 'locale' => 'en'];
        DB::table('notification_templates')->where($text)->where('status', 'published')->update(['status' => 'retired']);
        DB::table('notification_templates')->insert([...$text, 'version' => 7, 'status' => 'published', 'title' => 'Our own title', 'body' => 'Our own words.', 'edited_by' => $office]);
    }
    $this->seed(NotificationTemplateSeeder::class);

    expect(DB::table('notification_templates')->whereIn('key', OWN_ACCOUNT_STEPS)->where('locale', 'en')->where('status', 'published')->pluck('title')->all())->toBe(array_fill(0, 5, 'Our own title'))
        ->and(DB::table('notification_templates')->whereIn('key', OWN_ACCOUNT_STEPS)->where('locale', 'en')->max('version'))->toBe(7);
});

it('carries the new name in the next message', function (): void {
    MessageFixtures::setting('brand.name_en', 'Shastho Bondhu');
    MessageFixtures::setting('brand.name_bn', 'স্বাস্থ্য বন্ধু');
    app()->forgetScopedInstances();

    expect(app(SmsTexts::class)->of('staff.phone_changed_old', 'en')?->body)->toStartWith('Shastho Bondhu: ')
        ->and(app(SmsTexts::class)->of('staff.phone_changed_old', 'bn')?->body)->toStartWith('স্বাস্থ্য বন্ধু: ');
});

it('fits every text of the ordinary and the critical pot into one SMS, with the longest values', function (): void {
    $longest = ['brand' => 'দরদী', 'date' => '28/12/2027', 'time' => '12:30 pm', 'minutes' => '10'];
    $long = [];
    foreach (DB::table('notification_templates')->where('channel', 'sms')->where('status', 'published')->get() as $text) {
        $pot = NoticeRules::of($text->key)?->pot;
        if ($pot === null || ! in_array($pot, [Pot::Normal, Pot::Critical], true)) {
            continue;
        }
        $body = app(TemplateRenderer::class)->render($text->body, ['brand' => $text->locale === 'en' ? 'Dorodi' : 'দরদী'] + $longest);
        if (SmsLength::parts($body) > 1) {
            $long[] = "{$text->key} {$text->locale}: ".mb_strlen($body);
        }
    }

    expect($long)->toBe([]);
});
