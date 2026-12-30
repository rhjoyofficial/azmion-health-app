<?php

declare(strict_types=1);

use App\Core\Notify\LongestText;
use App\Core\Notify\Models\NotificationTemplate;
use App\Core\Notify\SmsTexts;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Prescriptions\Models\Medicine;
use App\Modules\Support\Actions\Texts\TextRules;
use Illuminate\Validation\ValidationException;
use Tests\Support\MessageFixtures;
use Tests\Support\TextFixtures;

/*
 * What a message text may say (plan-WP-15 decisions 5, 10 and 19): only values its sender gives, no word that tells of an illness, no
 * address but our own link, our name only as {{brand}}, and no second SMS that nobody has said yes to.
 */

/** @return array<string, list<string>> the wrong fields */
function rulesWrong(NotificationTemplate $text, string $body, ?string $title = null): array
{
    try {
        app(TextRules::class)->check($text, $text, $title ?? $text->title, $body);

        return [];
    } catch (ValidationException $e) {
        return $e->errors();
    }
}

function rulesSpeciality(string $en, string $bn): void
{
    Speciality::factory()->create(['name_en' => $en, 'name_bn' => $bn, 'is_active' => false]);
}

/** The words of the codes still stand in the code; one day they are a text like the others, and then these rules hold for it. */
function rulesCode(): NotificationTemplate
{
    $text = (new NotificationTemplate)->forceFill(['key' => 'otp.sign_up', 'channel' => 'sms', 'locale' => 'en', 'version' => 1, 'title' => null,
        'body' => '{{brand}}: {{code}} is your code for {{minutes}} minutes.', 'status' => 'published', 'edited_by' => NotificationTemplate::SEEDED_BY]);
    $text->save();

    return $text->refresh();
}

beforeEach(function (): void {
    TextFixtures::boot();
});

it('takes every text that we have written ourselves', function (): void {
    rulesSpeciality('Cardiology', 'হৃদরোগ');
    rulesSpeciality('ENT', 'নাক কান গলা');
    $wrong = [];
    foreach (NotificationTemplate::query()->where('status', 'published')->get() as $text) {
        $errors = rulesWrong($text, $text->body);
        if ($errors !== []) {
            $wrong["{$text->key} {$text->channel->value} {$text->locale}"] = $errors;
        }
    }

    expect($wrong)->toBe([]);
});

it('refuses a value that may not stand there, one that nobody gives, and one that is not whole', function (string $body): void {
    expect(array_keys(rulesWrong(TextFixtures::live(), $body)))->toBe(['body']);
})->with([
    'the doctor, who may not stand in an SMS' => ['{{brand}}: {{doctor}} on {{date}}.'],
    'a value of another text' => ['{{brand}}: {{minutes}} minutes, {{date}}.'],
    'a value nobody knows' => ['{{brand}}: {{patient_name}}.'],
    'one bracket' => ['{{brand}}: {date}.'],
    'not closed' => ['{{brand}}: {{date.'],
    'large letters' => ['{{brand}}: {{Date}}.'],
    'nothing' => ["  \n "],
]);

it('refuses a word that tells of an illness in what leaves the app, and lets it stand inside', function (string $word): void {
    rulesSpeciality('Cardiology', 'হৃদরোগ');
    rulesSpeciality('ENT', 'নাক কান গলা');
    Medicine::factory()->create(['generic_name' => 'Metformin Hydrochloride']);
    Medicine::factory()->create(['generic_name' => 'Amoxicillin + Clavulanic Acid (as Potassium)']);
    $body = "{{brand}}: {$word}, {{date}}.";

    expect(array_keys(rulesWrong(TextFixtures::live(), $body)))->toBe(['body'])
        ->and(array_keys(rulesWrong(TextFixtures::live('booking.doctor_new', 'email'), 'New on {{date}}.', "About {$word}")))->toBe(['title'])
        ->and(rulesWrong(TextFixtures::live('booking.confirmed', 'in_app'), "About {$word}."))->toBe([]);
})->with([
    'your test', 'Results', 'PREGNANCY', 'cardiology', "Car\u{200B}diology", 'the ENT doctor', 'metformin  hydrochloride', 'amoxicillin', 'Clavulanic acid',
    'আপনার হৃদরোগের', 'রিপোর্ট', 'রোগের খবর', 'গর্ভবতী', "প\u{200D}রীক্ষা",
]);

it('takes a word that only looks like one', function (string $words): void {
    rulesSpeciality('ENT', 'নাক কান গলা');

    expect(rulesWrong(TextFixtures::live(), "{{brand}}: {$words}, {{date}}."))->toBe([]);
})->with(['the latest news', 'enter the app', 'at the moment', 'একজন রোগী', 'at 5 p.m. today']);

it('refuses an address that somebody typed, in every channel, and our name as letters', function (string $words): void {
    foreach (['sms', 'in_app'] as $channel) {
        expect(array_keys(rulesWrong(TextFixtures::live(channel: $channel), "See {$words} now.")))->toBe(['body']);
    }
})->with(['https://bad.example/x', 'www.bad', 'bad.example', "bad\u{200B}.example", "bad\u{3002}example", "bad\u{FF61}example", "bad\u{202E}.example", '203.0.113.7', '{{brand}}.com', 'Dorodi', 'দরদীর', 'DORODI']);

it('knows our name from the settings of now, in both languages, and shows the new one where {{brand}} stands', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    // Published while it was still allowed to: it goes on as it is.
    $old = TextFixtures::live('booking.moved');
    TextFixtures::save($text, 'Dorodi writes: see the app, {{date}}.')->assertSessionHasErrors('body');
    MessageFixtures::setting('brand.name_en', 'Sukhee');
    MessageFixtures::setting('brand.name_bn', 'সুখী');

    foreach (['Sukhee: see the app.', 'SUKHEE', 'সুখীর অ্যাপ দেখুন।'] as $words) {
        expect(rulesWrong($text, $words)['body'][0])->toContain('{{brand}}');
    }
    TextFixtures::save($text, 'Sukhee: see the app.')->assertSessionHasErrors('body');
    // The old name is a word like another now.
    expect(rulesWrong($text, 'A dorodi word, {{date}}.'))->toBe([])
        ->and(TextFixtures::show($text)['texts']['en']['live']['preview']['body'])->toStartWith('Sukhee:')
        ->and(TextFixtures::show($text)['texts']['bn']['live']['preview']['body'])->toStartWith('সুখী:')
        ->and($old->refresh()->status->value)->toBe('published');

    // A draft from before the change of the name is asked again when it is published.
    TextFixtures::save($text, 'Happy: see the app.')->assertSessionHasNoErrors();
    MessageFixtures::setting('brand.name_en', 'Happy');
    TextFixtures::publish($text)->assertSessionHasErrors('body');
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);
});

it('sends a published text with our name as letters as it stands, and lets nobody go back to one after the name has changed', function (): void {
    app(SettingsService::class)->asSystem()->set('brand.name_en', 'Sukhee', SettingScope::global(), 'Test');
    TextFixtures::admin();
    $letters = TextFixtures::live();
    NotificationTemplate::query()->whereKey($letters->id)->toBase()->update(['status' => 'retired']);
    tap((new NotificationTemplate)->forceFill(['key' => $letters->key, 'channel' => 'sms', 'locale' => 'en', 'version' => 2, 'title' => null,
        'body' => 'Dorodi: see you on {{date}}.', 'status' => 'published', 'edited_by' => NotificationTemplate::SEEDED_BY]))->save();
    expect((string) app(SmsTexts::class)->of($letters->key, 'en', ['date' => '01/02/2027', 'time' => '9:00 am'])?->body)->toBe('Dorodi: see you on 01/02/2027.');

    $old = TextFixtures::live();
    TextFixtures::save($old, '{{brand}}: see you on {{date}}.')->assertSessionHasNoErrors();
    TextFixtures::publish($old)->assertSessionHasNoErrors();
    TextFixtures::post($old, '/restore', ['version' => TextFixtures::shown($old)])->assertSessionHasErrors('body');
    expect(TextFixtures::versions($old))->toBe(['1 retired', '2 retired', '3 published']);
});

it('says what to put in the place of a typed address and of our name', function (): void {
    $text = TextFixtures::live();
    expect(rulesWrong($text, 'See dorodi.com.')['body'][0])->toContain('{{link}}')->and(rulesWrong($text, 'Dorodi says')['body'][0])->toContain('{{brand}}');
});

it('keeps the code, the link and all of a security text', function (): void {
    $code = rulesCode();
    $link = TextFixtures::live('accounts.phone_move_requested');
    $paused = TextFixtures::live('security.pin_locked', 'in_app');

    expect(array_keys(rulesWrong($code, 'Your code.')))->toBe(['body'])
        ->and(array_keys(rulesWrong($link, '{{brand}}: stop it now.')))->toBe(['body'])
        ->and(array_keys(rulesWrong($paused, 'Too many wrong tries.')))->toBe(['body'])
        // A date may go: the message still says what it has to.
        ->and(rulesWrong(TextFixtures::live(), '{{brand}}: see the app.'))->toBe([]);
});

it('needs one line as the title of a mail and of a notice, and has none for an SMS', function (): void {
    TextFixtures::editor();
    $mail = TextFixtures::live('booking.doctor_new', 'email');
    foreach (['', '   ', "Two\nlines", "Turned\u{202E}round", str_repeat('a', 121)] as $title) {
        TextFixtures::save($mail, 'New on {{date}}.', ['title' => $title])->assertSessionHasErrors('title');
    }
    TextFixtures::save(TextFixtures::live(), 'See the app, {{date}}.', ['title' => 'Not kept'])->assertSessionHasNoErrors();
    TextFixtures::save($mail, "Turned\u{202E}round")->assertSessionHasErrors('body');

    expect(NotificationTemplate::query()->where('status', 'draft')->sole()->title)->toBeNull();
});

it('refuses every mark that turns the direction of a line, in the title and in the words, and keeps the joiners of Bangla', function (): void {
    TextFixtures::editor();
    $mail = TextFixtures::live('booking.doctor_new', 'email');
    $marks = ["\u{200E}", "\u{200F}", "\u{061C}", "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"];
    $taken = [];
    foreach ($marks as $mark) {
        $code = strtoupper(dechex(mb_ord($mark)));
        session()->forget('errors');
        TextFixtures::save($mail, 'New on {{date}}.', ['title' => "Turned{$mark}round"]);
        if (! session()->has('errors')) {
            $taken[] = "title {$code}";
        }
        session()->forget('errors');
        TextFixtures::save($mail, "Turned{$mark}round.", ['title' => 'New']);
        if (! session()->has('errors')) {
            $taken[] = "body {$code}";
        }
    }
    expect($taken)->toBe([]);

    TextFixtures::save($mail, "ক্\u{200C}ষ র\u{200D}্যাব, {{date}}.", ['title' => 'New'])->assertSessionHasNoErrors();
});

it('lets a title name nothing but us, because it is seen alone', function (string $value): void {
    foreach (['in_app', 'email'] as $channel) {
        $text = TextFixtures::live('booking.doctor_new', $channel);
        expect(rulesWrong($text, $text->body, "News for {{ {$value} }}"))->toBe(['title' => [Words::get('message_texts.error.title_value', ['list' => '{{'.$value.'}}'])]])
            ->and(rulesWrong($text, $text->body, 'News from {{brand}}'))->toBe([])
            ->and(app(TextRules::class)->titleValues($text))->toBe(['brand']);
    }
    // The own texts that name one in the words may go on doing so.
    expect(app(TextRules::class)->titleValues(TextFixtures::live()))->toBe([]);

    TextFixtures::admin();
    $text = TextFixtures::live('booking.doctor_new', 'in_app');
    TextFixtures::save($text, 'New: {{date}}.', ['title' => "News for {{{$value}}}"])->assertSessionHasErrors('title');
    TextFixtures::save($text, 'New: {{date}}.', ['title' => 'News'])->assertSessionHasNoErrors();
    NotificationTemplate::query()->where('status', 'draft')->sole()->forceFill(['title' => "News for {{{$value}}}"])->save();
    TextFixtures::publish($text)->assertSessionHasErrors('title');
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);
})->with(['name', 'family', 'caregiver', 'reason', 'date', 'doctor']);

it('lets no title of a notice name the doctor, when saving and when publishing, and the words may', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live('booking.confirmed', 'in_app');
    TextFixtures::save($text, 'See the app.', ['title' => 'Booked with {{doctor}}'])->assertSessionHasErrors('title');
    expect(rulesWrong($text, $text->body, 'Booked with {{ doctor }}')['title'][0])->toContain('{{doctor}}')->toBe(Words::get('message_texts.error.title_value', ['list' => '{{doctor}}']));

    // A draft from before the rule.
    TextFixtures::save($text, 'Your time with {{doctor}}: {{date}}.', ['title' => 'Booked'])->assertSessionHasNoErrors();
    NotificationTemplate::query()->where('status', 'draft')->sole()->forceFill(['title' => 'Booked with {{doctor}}'])->save();
    TextFixtures::publish($text)->assertSessionHasErrors('title');
    expect(TextFixtures::versions($text))->toBe(['1 published', '2 draft']);

    TextFixtures::save($text, 'Your time with {{doctor}}: {{date}}.', ['title' => 'Booked'])->assertSessionHasNoErrors();
    TextFixtures::publish($text)->assertSessionHasNoErrors();
    expect(TextFixtures::live('booking.confirmed', 'in_app')->body)->toBe('Your time with {{doctor}}: {{date}}.');
});

it('keeps the words as they were typed, with the joiners of Bangla and one way of ending a line', function (): void {
    TextFixtures::editor();
    $text = TextFixtures::live('booking.confirmed', 'in_app', 'bn');
    $typed = "র\u{200D}্যাব ড\u{09BC}: ঠিক\r\nদুই লাইন";
    TextFixtures::save($text, $typed)->assertSessionHasNoErrors();

    expect(NotificationTemplate::query()->where('status', 'draft')->sole()->body)->toBe(str_replace("\r\n", "\n", $typed));
});

it('refuses wrong words when saving, and again when publishing and when going back', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    TextFixtures::save($text, '{{brand}}: {{doctor}}.')->assertSessionHasErrors('body');
    TextFixtures::save($text, '{{brand}}: your test.')->assertSessionHasErrors('body');
    expect(TextFixtures::versions($text))->toBe(['1 published']);

    // It was right when it was saved; since then the medicine is on our list.
    TextFixtures::save($text, '{{brand}}: Zorvexin on {{date}}.')->assertSessionHasNoErrors();
    TextFixtures::publish($text)->assertSessionHasNoErrors();
    TextFixtures::save($text, '{{brand}}: Zorvexin again on {{date}}.')->assertSessionHasNoErrors();
    $old = NotificationTemplate::query()->where(['key' => $text->key, 'channel' => 'sms', 'locale' => 'en', 'version' => 2])->sole();
    TextFixtures::post(NotificationTemplate::query()->findOrFail($text->id), '/restore', ['version' => TextFixtures::shown($text)])->assertSessionHasNoErrors();
    Medicine::factory()->create(['generic_name' => 'Zorvexin']);
    TextFixtures::publish($text)->assertSessionHasErrors('body');
    TextFixtures::post($old, '/restore', ['version' => TextFixtures::shown($text)])->assertSessionHasErrors('body');

    expect(TextFixtures::live()->body)->toBe($text->body)->and(TextFixtures::versions($text))->toBe(['1 retired', '2 retired', '3 draft', '4 published']);
});

it('names what is wrong, so that the writer knows what to change', function (): void {
    expect(rulesWrong(TextFixtures::live(), '{{brand}}: {{doctor}}.')['body'][0])->toContain('{{doctor}}')
        ->and(rulesWrong(TextFixtures::live(), '{{brand}}: your test.')['body'][0])->toContain('test')
        ->and(rulesWrong(TextFixtures::live('accounts.phone_move_requested'), '{{brand}}: stop.')['body'][0])->toContain('{{link}}');
});

it('publishes a text of more than one SMS only with a yes to that number of parts', function (string $rest): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    $long = '{{brand}}: '.str_repeat('We look forward to your visit. ', 7).'{{date}}';
    if ($rest === '/restore') {
        TextFixtures::save($text, $long)->assertSessionHasNoErrors();
        TextFixtures::publish($text, ['accept_parts' => 2])->assertSessionHasNoErrors();
        $one = $text;
        $text = TextFixtures::live();
        TextFixtures::post($one->refresh(), '/restore', ['version' => TextFixtures::shown($one)])->assertSessionHasNoErrors();
        $text->refresh();
    } else {
        TextFixtures::save($text, $long)->assertSessionHasNoErrors();
    }
    expect(app(LongestText::class)->parts($long, 'Dorodi'))->toBe(2);
    $before = TextFixtures::versions($text);
    foreach ([[], ['accept_parts' => 3]] as $yes) {
        TextFixtures::post($text, $rest, ['version' => TextFixtures::shown($text), ...$yes])->assertSessionHasErrors('accept_parts');
    }
    expect(TextFixtures::versions($text))->toBe($before);
    TextFixtures::post($text, $rest, ['version' => TextFixtures::shown($text), 'accept_parts' => 2])->assertSessionHasNoErrors();
    expect(TextFixtures::live()->body)->toBe($long);
})->with(['/publish', '/restore']);

it('asks no yes for a text of the urgent pot or of the codes, and no text may cost more than six', function (): void {
    TextFixtures::admin();
    $code = rulesCode();
    $long = $code->body.str_repeat(' Never tell it to anybody.', 7);
    TextFixtures::save($code, $long)->assertSessionHasNoErrors();
    TextFixtures::publish($code)->assertSessionHasNoErrors();
    expect(array_keys(rulesWrong(TextFixtures::live(), str_repeat('Wait. ', 160))))->toBe(['body']);
});

it('counts the parts with our name as it is now', function (): void {
    TextFixtures::admin();
    $text = TextFixtures::live();
    $rules = app(TextRules::class);
    $body = '{{brand}}: '.str_repeat('a', 160 - 2 - strlen('Dorodi'));
    expect($rules->parts($text, $body))->toBe(1)->and($rules->costs($text, $body))->toBeNull();
    expect($rules->parts($text, $body.'a'))->toBe(2)->and($rules->costs($text, $body.'a'))->toBe(2)
        // A Bangla one holds 70 letters.
        ->and($rules->parts($text, str_repeat('ক', 70)))->toBe(1)->and($rules->parts($text, str_repeat('ক', 71)))->toBe(2)
        ->and($rules->parts(TextFixtures::live(channel: 'in_app'), $body))->toBeNull();
});
