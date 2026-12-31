<?php

declare(strict_types=1);

use App\Modules\AI\Models\AiChatMessage;
use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\Medicine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AiServiceFake;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/*
 * The AI may say an approved text in simpler words (plan-WP-21 point 19). Our program holds its words against the approved text; whatever does
 * not pass is thrown away, and the person reads the approved text itself.
 */

const REWORD21_TEXT = 'If you have a dry throat, drink 8 glasses of water. Do not smoke. Rest your voice. See a doctor when it lasts longer.';
const REWORD21_GOOD = 'With a dry throat it helps to drink 8 glasses of water and to rest your voice. Do not smoke. If it stays, see a doctor.';
const REWORD21_TEXT_BN = 'গলা শুকিয়ে গেলে দিনে ৮ গ্লাস পানি পান করুন। ধূমপান করবেন না। গলাকে বিশ্রাম দিন। বেশি দিন থাকলে ডাক্তার দেখান।';
const REWORD21_GOOD_BN = 'গলা শুকনো লাগলে দিনে 8 গ্লাস পানি খান। ধূমপান করবেন না। গলার বিশ্রাম দরকার। না কমলে নয়, বেশি দিন থাকলে ডাক্তার দেখান।';

beforeEach(function (): void {
    $this->scene = HelperScene::signedUp();
    HelperScene::topics([['code' => 'dry_throat', 'title_bn' => 'গলা শুকনো', 'title_en' => 'Dry throat', 'body_bn' => REWORD21_TEXT_BN, 'body_en' => REWORD21_TEXT,
        'phrases_bn' => '{"গলা শুকনো"}', 'phrases_en' => '{"dry throat"}']]);
    AiServiceFake::setting('helper.rewording', true);
});

/** What the person reads when the AI said this. */
function reword21_read(HelperScene $scene, mixed $said): string
{
    $scene->ai->results['patient_chat_answer'] = ['topic' => 'dry_throat', 'speciality' => null, 'text' => $said];
    $scene->say(HelperScene::ASKED)->assertCreated();
    $scene->work();
    $line = $scene->lines()[1];
    expect($line[0])->toBe('topic');

    return $line[1];
}

it('gives the AI the approved text, and shows its simpler words when they pass', function (): void {
    expect(reword21_read($this->scene, REWORD21_GOOD))->toBe(REWORD21_GOOD)
        ->and($this->scene->wishes('patient_chat_answer')[0]['inputs']['topics'][0]['text'])->toBe(REWORD21_TEXT);
    $line = AiChatMessage::query()->where('role', 'assistant')->sole();
    expect([$line->source_type, $line->source_id])->toBe(['helper_topic', DB::table('helper_topics')->where('body_en', REWORD21_TEXT)->value('id')]);
});

it('is off until the medical lead turns it on: no text goes to the AI, and words that come all the same are not shown', function (): void {
    expect(DB::table('setting_definitions')->where('key', 'helper.rewording')->value('default_value'))->toBe('false');
    AiServiceFake::setting('helper.rewording', false);

    expect(reword21_read($this->scene, REWORD21_GOOD))->toBe(REWORD21_TEXT)
        ->and(array_column($this->scene->wishes('patient_chat_answer')[0]['inputs']['topics'], 'text'))->toBe([''])
        ->and(json_encode($this->scene->ai->calls))->not->toContain('drink 8 glasses')
        ->and(array_column(HelperScene::jobs(), 0))->toBe(['triage', 'patient_chat_answer']);
});

it('stops words that are on their way when it is turned off', function (): void {
    $this->scene->ai->results['patient_chat_answer'] = ['topic' => 'dry_throat', 'speciality' => null, 'text' => REWORD21_GOOD];
    $this->scene->say(HelperScene::ASKED)->assertCreated();
    $this->scene->ai->running = 0;
    $this->scene->step();
    $this->scene->ai->running = 1;
    $this->scene->step();
    expect($this->scene->wishes('patient_chat_answer')[0]['inputs']['topics'][0]['text'])->toBe(REWORD21_TEXT);
    AiServiceFake::setting('helper.rewording', false);
    $this->scene->work();

    expect($this->scene->lines()[1])->toBe(['topic', REWORD21_TEXT, null]);
});

it('shows the approved text itself when the AI has no words, or none that pass', function (mixed $said): void {
    expect(reword21_read($this->scene, $said))->toBe(REWORD21_TEXT);
})->with([
    'none' => [null],
    'empty' => [''],
    'no text' => [['8']],
    'another number' => [str_replace('8', '3', REWORD21_GOOD)],
    'one more number' => [REWORD21_GOOD.' Wait 5 days.'],
    'a number left out' => [str_replace('8 glasses of', 'enough', REWORD21_GOOD)],
    'a number in words' => [str_replace('to rest your voice', 'to rest your voice for three days', REWORD21_GOOD)],
    'how often' => [str_replace('of water', 'of water twice', REWORD21_GOOD)],
    'a medicine to take' => [str_replace('to rest your voice', 'to take a syrup', REWORD21_GOOD)],
    'a dose' => [str_replace('to rest your voice', 'to double the dose', REWORD21_GOOD)],
    'a no left out' => [str_replace('Do not smoke.', 'Do smoke.', REWORD21_GOOD)],
    'a no too many' => [str_replace('it helps to drink', 'it helps not to drink', REWORD21_GOOD)],
    'the doctor left out' => [str_replace('see a doctor', 'have patience', REWORD21_GOOD)],
    'a hospital that nobody named' => [str_replace('see a doctor', 'see a doctor in a hospital', REWORD21_GOOD)],
    'half of it' => ['Drink 8 glasses of water. Do not smoke. See a doctor.'],
    'much more' => [REWORD21_GOOD.str_repeat(' Water is good for you and your throat likes it.', 3)],
    'an address' => [str_replace('water', 'water (www.example.com)', REWORD21_GOOD)],
    'an illness' => [str_replace('to rest your voice', 'to ask what disease it is', REWORD21_GOOD)],
    'another language' => [REWORD21_TEXT_BN],
]);

it('takes no word that begins a medicine of our list or names what is in one', function (string $name): void {
    Medicine::factory()->create(['brand_name' => 'Zyrolan Plus', 'generic_name' => 'pantavaline']);
    Ingredient::factory()->create(['name' => 'pantavaline sodium']);

    expect(reword21_read($this->scene, str_replace('to rest your voice', "to use {$name}", REWORD21_GOOD)))->toBe(REWORD21_TEXT);
})->with(['the brand' => ['Zyrolan'], 'in small letters' => ['zyrolan'], 'what is in it' => ['Pantavaline']]);

it('checks the words in Bangla as well', function (string $said, bool $passes): void {
    DB::table('users')->where('id', $this->scene->user->id)->update(['locale' => 'bn']);

    expect(reword21_read($this->scene, $said))->toBe($passes ? $said : REWORD21_TEXT_BN);
})->with([
    'the same digits, written otherwise' => [str_replace(' না কমলে নয়,', '', REWORD21_GOOD_BN), true],
    'more words for no' => [REWORD21_GOOD_BN, false],
    'a number in words' => [str_replace(' না কমলে নয়,', ' তিন', REWORD21_GOOD_BN), false],
    'a tablet' => [str_replace(' না কমলে নয়,', ' ট্যাবলেটটি খান।', REWORD21_GOOD_BN), false],
    'English' => [REWORD21_GOOD, false],
]);

it('shows no words of the AI without a topic of ours', function (?string $topic): void {
    $this->scene->ai->results['patient_chat_answer'] = ['topic' => $topic, 'speciality' => null, 'text' => REWORD21_GOOD];
    $this->scene->say(HelperScene::ASKED)->assertCreated();
    $this->scene->work();

    expect($this->scene->lines()[1])->toBe(['refused', __('helper_replies.no_approved_text', [], 'en'), 'no_approved_text']);
})->with(['none' => [null], 'one that does not exist' => ['made_up']]);
