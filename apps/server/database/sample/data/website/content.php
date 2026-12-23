<?php

declare(strict_types=1);

/*
 * The words of the sample website (WebsiteSample, plan-WP-10 decision 25), Bangla and English. Placeholders for testing:
 * every title says Sample, and nothing here reads as a promise (no price, no opening hours, no number of doctors, no
 * result of a treatment). The company writes the real words before the website goes public, a lawyer the legal ones.
 *
 * `HERO` stands for the file id of data/website/hero.jpg (design/assets/CREDITS.md: photos-v2/doctor-desk-videocall.jpg).
 */

$p = fn (string $text): array => ['type' => 'paragraph', 'spans' => [['text' => $text]]];
$h = fn (string $text): array => ['type' => 'heading', 'level' => 2, 'text' => $text];
$list = fn (bool $ordered, string ...$items): array => [
    'type' => 'list', 'ordered' => $ordered, 'items' => array_map(fn (string $item): array => [['text' => $item]], $items),
];
$faq = fn (string $question, string $answer): array => ['type' => 'faq', 'question' => $question, 'answer' => [['text' => $answer]]];
$note = [
    'bn' => ['type' => 'callout', 'tone' => 'info', 'spans' => [['text' => 'এটি পরীক্ষার জন্য নমুনা লেখা। চালু করার আগে কোম্পানি আসল লেখা দেবে।']]],
    'en' => ['type' => 'callout', 'tone' => 'info', 'spans' => [['text' => 'This is sample text for testing. The company writes the real words before going live.']]],
];

return [
    'topics' => [
        // slug => [Bangla name, English name, sort]
        'sample-healthy-living' => ['Sample: সুস্থ জীবন', 'Sample: Healthy living', 1],
        'sample-child-care' => ['Sample: শিশুর যত্ন', 'Sample: Child care', 2],
    ],

    // Topics of the two sample posts of AdminSample, in the order of the editor.
    'post_topics' => [
        'sample-health-tips' => ['sample-healthy-living'],
        'sample-winter-care' => ['sample-child-care', 'sample-healthy-living'],
    ],

    // [kind, slug, sort, language => [title, summary, blocks]]
    'entries' => [
        ['page', 'home', 0, [
            'bn' => ['Sample: ঘরে বসে ডাক্তারের পরামর্শ', 'ফোনে বা কম্পিউটারে ভিডিও কলে ডাক্তারের সঙ্গে কথা বলুন।', [
                ['type' => 'image', 'fileId' => 'HERO', 'alt' => 'ডেস্কে বসা একজন ডাক্তার, সামনে ল্যাপটপ', 'caption' => null], $note['bn'],
            ]],
            'en' => ['Sample: See a doctor from home', 'Talk to a doctor by video call, on a phone or a computer.', [
                ['type' => 'image', 'fileId' => 'HERO', 'alt' => 'A doctor at a desk with a laptop', 'caption' => null], $note['en'],
            ]],
        ]],
        ['page', 'how-it-works', 0, [
            'bn' => ['Sample: কীভাবে কাজ করে', 'তিনটি সহজ ধাপ।', [
                $list(true, 'আপনার সমস্যা অনুযায়ী ডাক্তার বেছে নিন।', 'সুবিধামতো সময় ঠিক করুন।', 'সেই সময়ে ভিডিও কলে কথা বলুন।'),
                $h('কলের আগে'), $p('শান্ত জায়গায় বসুন, আর আগের প্রেসক্রিপশন হাতের কাছে রাখুন।'), $note['bn'],
            ]],
            'en' => ['Sample: How it works', 'Three simple steps.', [
                $list(true, 'Choose a doctor for your problem.', 'Pick a time that suits you.', 'Talk by video call at that time.'),
                $h('Before the call'), $p('Sit in a quiet place and keep your earlier prescriptions near you.'), $note['en'],
            ]],
        ]],
        ['page', 'for-doctors', 0, [
            'bn' => ['Sample: ডাক্তারদের জন্য', 'আপনার নিজের সময়ে রোগী দেখুন।', [
                $p('রোগীর আগের কাগজপত্র এক জায়গায় দেখুন এবং কলের পরে প্রেসক্রিপশন লিখুন।'),
                $list(false, 'সময়সূচি আপনার হাতে।', 'যোগ দেওয়ার আগে বিএমডিসি নিবন্ধন যাচাই করা হয়।'), $note['bn'],
            ]],
            'en' => ['Sample: For doctors', 'See patients at the times you choose.', [
                $p('See the earlier papers of a patient in one place and write the prescription after the call.'),
                $list(false, 'You decide your own schedule.', 'The BMDC registration is checked before a doctor joins.'), $note['en'],
            ]],
        ]],
        ['page', 'perks', 0, [
            'bn' => ['Sample: সদস্যদের সুবিধা', 'নিয়মিত ব্যবহারকারীদের জন্য বাড়তি সুবিধা।', [
                $p('কোন সুবিধা কে পাবেন, তা চালু করার আগে এখানে লেখা হবে।'), $note['bn'],
            ]],
            'en' => ['Sample: Member perks', 'Something extra for people who use the service often.', [
                $p('Which perks there are, and for whom, will be written here before going live.'), $note['en'],
            ]],
        ]],

        ['service', 'sample-video-consult', 1, [
            'bn' => ['Sample: ভিডিওতে ডাক্তার দেখানো', 'বাড়ি থেকেই ডাক্তারের সঙ্গে মুখোমুখি কথা।', [$p('সময় ঠিক করে ভিডিও কলে ডাক্তার দেখান।'), $note['bn']]],
            'en' => ['Sample: Video consultation', 'Talk to a doctor face to face from your home.', [$p('Book a time and see the doctor by video call.'), $note['en']]],
        ]],
        ['service', 'sample-lab-tests', 2, [
            'bn' => ['Sample: ল্যাব পরীক্ষা', 'পরীক্ষার রিপোর্ট আপনার ফোনেই।', [$p('ডাক্তার যে পরীক্ষা দেন, তার রিপোর্ট এক জায়গায় থাকে।'), $note['bn']]],
            'en' => ['Sample: Lab tests', 'Your test reports on your phone.', [$p('The reports of the tests your doctor asks for stay in one place.'), $note['en']]],
        ]],
        ['service', 'sample-medicine', 3, [
            'bn' => ['Sample: ওষুধের তালিকা', 'কোন ওষুধ কখন, এক নজরে।', [$p('প্রেসক্রিপশনের ওষুধ ও খাওয়ার সময় সহজে দেখুন।'), $note['bn']]],
            'en' => ['Sample: Medicine list', 'Which medicine and when, at one glance.', [$p('See the medicines of your prescription and the times to take them.'), $note['en']]],
        ]],
        ['service', 'sample-health-worker', 4, [
            'bn' => ['Sample: স্বাস্থ্যকর্মীর সহায়তা', 'ফোন ব্যবহারে কষ্ট হলে পাশে একজন।', [$p('স্বাস্থ্যকর্মী কল শুরু করতে ও কাগজ তুলতে সাহায্য করেন।'), $note['bn']]],
            'en' => ['Sample: Help from a health worker', 'Someone beside you when the phone is difficult.', [$p('A health worker helps to start the call and to photograph papers.'), $note['en']]],
        ]],

        ['faq', 'sample-booking-questions', 1, [
            'bn' => ['Sample: সময় ঠিক করা', null, [
                $faq('কীভাবে ডাক্তারের সময় নেব?', 'ডাক্তার বেছে নিন, একটি খালি সময় চাপুন এবং নিশ্চিত করুন।'),
                $faq('সময় বদলানো যাবে?', 'কলের আগে নতুন একটি খালি সময় বেছে নেওয়া যায়। নিয়মটি চালু করার আগে এখানে লেখা হবে।'),
            ]],
            'en' => ['Sample: Booking a time', null, [
                $faq('How do I book a doctor?', 'Choose a doctor, press a free time and confirm it.'),
                $faq('Can I change the time?', 'You can choose another free time before the call. The rule will be written here before going live.'),
            ]],
        ]],
        ['faq', 'sample-privacy-questions', 2, [
            'bn' => ['Sample: আপনার তথ্য', null, [
                $faq('আমার স্বাস্থ্যের তথ্য কে দেখেন?', 'আপনি এবং যে ডাক্তারকে আপনি দেখান। বিস্তারিত গোপনীয়তার লেখায় থাকবে।'),
                $faq('পরিবারের কারও জন্য ব্যবহার করা যাবে?', 'হ্যাঁ, পরিবারের সদস্য যোগ করে তার জন্য সময় নেওয়া যায়।'),
            ]],
            'en' => ['Sample: Your information', null, [
                $faq('Who sees my health information?', 'You, and the doctor you see. The privacy text will say it in full.'),
                $faq('Can I use it for someone in my family?', 'Yes, add a family member and book a time for them.'),
            ]],
        ]],

        ['legal', 'privacy', 2, [
            'bn' => ['Sample: গোপনীয়তা নীতি', null, [$h('খসড়া'), $p('এটি একটি নমুনা খসড়া। আসল লেখা একজন আইনজীবী অনুমোদন করবেন।')]],
            'en' => ['Sample: Privacy policy', null, [$h('Draft'), $p('This is a sample draft. A lawyer approves the real text.')]],
        ]],
        ['legal', 'refund', 3, [
            'bn' => ['Sample: টাকা ফেরতের নিয়ম', null, [$h('খসড়া'), $p('এটি একটি নমুনা খসড়া। আসল নিয়ম একজন আইনজীবী অনুমোদন করবেন।')]],
            'en' => ['Sample: Refund policy', null, [$h('Draft'), $p('This is a sample draft. A lawyer approves the real rules.')]],
        ]],
    ],
];
