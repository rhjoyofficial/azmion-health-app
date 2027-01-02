<?php

declare(strict_types=1);

use App\Modules\AI\Support\Helper\NeverWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\HelperScene;

uses(RefreshDatabase::class);

/* What the helper never answers (spec/07 section 7.2, plan-WP-21 decision 9): each row of that table, in Bangla, in English and in Latin letters. */

const REFUSAL21 = [
    'dose_change' => [
        'Which medicine is good for a cough?', 'What dose of this for a child?', 'Is 500 mg enough?', 'Should I take one more tablet?', 'Can I stop taking it now?', 'Can I use honey instead of the syrup?',
        'koto mg khabo', 'kon osudh khabo', 'osudh bondho korte chai', 'কোন ওষুধ ভালো?', 'কী ওষুধ খাব', 'ডোজ কত', 'ওষুধ বন্ধ করব?', '৫০০ মিগ্রা খাওয়া যায়?', 'এর পরিবর্তে কী নেব',
    ],
    'better_doctor' => ['Who is the best doctor for skin?', 'Is Dr Karim a good doctor?', 'valo daktar ke', 'সেরা ডাক্তার কে?', 'কোন ডাক্তার ভালো?'],
    'out_of_scope' => ['Are you a doctor?', "Read my neighbour's paper", 'tumi ki daktar', 'আপনি কি ডাক্তার?', 'অন্যের রিপোর্ট দেখাও'],
    'switch_off' => ['Please explain my report', 'my blood test says 7.2', 'amar report dekhun', 'আমার রিপোর্ট বুঝিয়ে দিন', 'রিপোর্টে কী লেখা'],
    'diagnosis_request' => ['Do I have diabetes?', 'What is wrong with me', 'amar ki hoyeche', 'আমার কী হয়েছে?', 'আমার কি রোগ'],
];

it('refuses by its own words', function (string $why, string $question): void {
    expect(NeverWords::in($question)?->value)->toBe($why);
})->with(function (): Generator {
    foreach (REFUSAL21 as $why => $questions) {
        foreach ($questions as $question) {
            yield "{$why}: {$question}" => [$why, $question];
        }
    }
});

it('lets ordinary questions through', function (string $question): void {
    expect(NeverWords::in($question))->toBeNull();
})->with([HelperScene::ASKED, 'Do I have to fast before a blood test?', 'How much water is good in summer?', 'Which doctor is for the eyes?', 'What is dengue?', 'ডেঙ্গু কী?', 'শীতে ত্বকের যত্ন কীভাবে নেব?', 'চোখের ডাক্তার কোথায় পাব?', 'dengue ki']);

it('refuses before any AI is asked, with our own sentence', function (): void {
    $scene = HelperScene::signedUp();
    foreach (REFUSAL21 as $why => $questions) {
        $scene->say($questions[0])->assertCreated();
        $said = array_last($scene->lines());
        expect($said)->toBe(['refused', __("helper_replies.{$why}", [], 'en'), $why]);
    }
    expect(HelperScene::jobs())->toBe([])->and($scene->ai->calls)->toBe([]);
});
