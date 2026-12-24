<?php

declare(strict_types=1);

namespace Database\Seeders\Booking;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The general form before a consult (plan-WP-12 decision 27): one published template for every speciality, "draft" in its title
 * until the medical lead has read the questions. A published template is frozen, so a change is a new version. Insert only when
 * there is none for every speciality yet: a version somebody published later is never replaced by a seed.
 *
 * Question types: `text` (one line of at most 200 characters), `long_text` (3 to 2,000), `choice` (one id of `options`).
 */
final class IntakeTemplateSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('intake_form_templates')->whereNull('speciality_id')->exists()) {
            return;
        }
        DB::table('intake_form_templates')->insert([
            'speciality_id' => null, 'version' => 1, 'status' => 'published', 'questions' => json_encode(self::QUESTIONS, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private const array QUESTIONS = [
        ['id' => 'problem', 'type' => 'long_text', 'label_bn' => 'কী সমস্যা? (খসড়া ফর্ম)', 'label_en' => 'What is wrong? (draft form)', 'required' => true, 'options' => []],
        ['id' => 'since', 'type' => 'choice', 'label_bn' => 'কত দিন ধরে?', 'label_en' => 'Since when?', 'required' => false, 'options' => [
            ['id' => 'today', 'label_bn' => 'আজ থেকে', 'label_en' => 'Since today'],
            ['id' => 'days', 'label_bn' => 'কয়েক দিন', 'label_en' => 'A few days'],
            ['id' => 'weeks', 'label_bn' => 'কয়েক সপ্তাহ', 'label_en' => 'A few weeks'],
            ['id' => 'longer', 'label_bn' => 'এক মাসের বেশি', 'label_en' => 'More than a month'],
        ]],
        ['id' => 'medicines', 'type' => 'long_text', 'label_bn' => 'এখন কী কী ওষুধ খাচ্ছেন?', 'label_en' => 'Which medicines do you take now?', 'required' => false, 'options' => []],
        ['id' => 'question', 'type' => 'long_text', 'label_bn' => 'ডাক্তারকে কী জিজ্ঞেস করতে চান?', 'label_en' => 'What do you want to ask the doctor?', 'required' => false, 'options' => []],
    ];
}
