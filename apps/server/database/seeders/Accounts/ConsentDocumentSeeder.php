<?php

declare(strict_types=1);

namespace Database\Seeders\Accounts;

use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Support\ConsentPages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The two sign-up documents of a patient (plan-WP-07 decisions 36, 37): `signup_required` (tick 1: terms, privacy,
 * recording, AI listening) and `signup_optional` (tick 2: improvement, offers); the three sharing documents of plan-WP-08
 * decision 26 (no sign-up tick: `family_membership`, what joining a family shares; `caregiver_link`, what a caregiver
 * link shares; `dependant_permission`, the declaration for an adult dependant); and the text every doctor accepts before
 * an application is sent, `doctor_onboarding` (plan-WP-11 decision 9: no sign-up tick, evidence in
 * `doctor_consent_records`). Bangla and English, version 1, published by the system user. Sample text carrying the legal
 * draft mark (FR-WEB-03); the company replaces it through AD-36 (WP-08)
 * with a new version before real use. Insert-or-skip on (key, version, locale): a published text is frozen.
 */
final class ConsentDocumentSeeder extends Seeder
{
    public function run(): void
    {
        $mark = ConsentPages::DRAFT_MARK;
        $documents = [
            ['signup_required', 'patient', 1, true, 1, '{terms,privacy,recording,ai_listening}', [
                'bn' => ['শর্তাবলি ও গোপনীয়তা', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি দরদীর শর্তাবলি ও গোপনীয়তা নীতি পড়েছি এবং মেনে নিচ্ছি।\n\nআমি জানি পরামর্শের কল রেকর্ড হতে পারে এবং ডাক্তারকে সাহায্য করতে এআই শুনতে পারে; সিদ্ধান্ত সবসময় ডাক্তারের।"],
                'en' => ['Terms and privacy', "{$mark} Legal draft, not final.\n\nI have read and accept the Dorodi terms and privacy policy.\n\nI know a consultation call may be recorded and an AI assistant may listen to help the doctor; the doctor always decides."],
            ]],
            ['signup_optional', 'patient', 1, false, 2, '{improvement,offers}', [
                'bn' => ['সেবা উন্নয়ন ও অফার', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমার নাম ছাড়া তথ্য দিয়ে সেবা উন্নত করা যাবে, এবং আমাকে অফার ও খবর পাঠানো যাবে। পরে সেটিংস থেকে বন্ধ করা যাবে।"],
                'en' => ['Service improvement and offers', "{$mark} Legal draft, not final.\n\nMy data without my name may be used to improve the service, and I may receive offers and news. I can turn this off later in settings."],
            ]],
            ['family_membership', 'patient', 1, true, null, '{sharing}', [
                'bn' => ['পরিবারে যোগ দেওয়া', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nপরিবারে যোগ দিলে পরিবারের প্রধান ও অন্য বড়রা আমার নাম আর পরিবারে আমার সম্পর্ক দেখবেন। আমার স্বাস্থ্য তথ্য তাঁরা দেখবেন না, যদি না আমি নিজে শেয়ার করি।\n\nআমি যেকোনো সময় পরিবার ছেড়ে যেতে পারি।"],
                'en' => ['Joining a family', "{$mark} Legal draft, not final.\n\nWhen I join a family, the holder and the other adults see my name and my place in the family. They do not see my health record unless I share it myself.\n\nI can leave the family at any time."],
            ]],
            ['caregiver_link', 'patient', 1, true, null, '{sharing}', [
                'bn' => ['দেখাশোনাকারী যুক্ত করা', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি যাঁকে দেখাশোনাকারী হিসেবে যুক্ত করছি, তিনি শুধু আমার টিক দেওয়া কাজগুলো করতে পারবেন, যেমন বুকিং বা পেমেন্ট।\n\nআমি যেকোনো সময় এই সংযোগ বন্ধ করতে পারি।"],
                'en' => ['Adding a caregiver', "{$mark} Legal draft, not final.\n\nThe person I add as my caregiver can do only what I tick, such as booking or paying.\n\nI can end this link at any time."],
            ]],
            ['dependant_permission', 'patient', 1, true, null, '{sharing}', [
                'bn' => ['প্রাপ্তবয়স্ক নির্ভরশীলের অনুমতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি জানাচ্ছি যে এই প্রাপ্তবয়স্ক মানুষটির হয়ে তাঁর স্বাস্থ্যসেবা দেখাশোনার অনুমতি বা অধিকার আমার আছে।\n\nতিনি নিজে অ্যাকাউন্ট খুললে তাঁর তথ্য তাঁর কাছে চলে যাবে।"],
                'en' => ['Permission for an adult dependant', "{$mark} Legal draft, not final.\n\nI declare that I have the permission or the right to manage this adult's care on their behalf.\n\nIf they open their own account, their record moves to them."],
            ]],
            ['doctor_onboarding', 'doctor', 1, true, null, '{terms,recording,ai_listening}', [
                'bn' => ['ডাক্তারদের জন্য শর্ত', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি দরদীতে ডাক্তার হিসেবে কাজ করার শর্ত পড়েছি এবং মেনে নিচ্ছি। আমার দেওয়া তথ্য ও কাগজপত্র সঠিক।\n\nআমি জানি পরামর্শের কল রেকর্ড করা হতে পারে, এবং আমাকে সাহায্য করতে এআই কল শুনতে পারে। রোগীর চিকিৎসার সব সিদ্ধান্ত আমার নিজের।"],
                'en' => ['Terms for doctors', "{$mark} Legal draft, not final.\n\nI have read and accept the terms for working as a doctor on Dorodi. The information and documents I gave are correct.\n\nI know a consultation call may be recorded, and an AI assistant may listen to help me. Every decision about a patient's treatment is my own."],
            ]],
            // plan-WP-12 decision 25: asked for each consult, never at sign-up. A caregiver with the scope may say it for the patient.
            ['consult_consent', 'patient', 1, true, null, '{consult}', [
                'bn' => ['এই পরামর্শের সম্মতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি এই ডাক্তারের সাথে ভিডিও বা অডিও কলে পরামর্শ নিতে রাজি। আমি জানি, কলে শরীর পরীক্ষা করা যায় না, তাই ডাক্তার আমাকে সরাসরি হাসপাতালে যেতে বলতে পারেন।\n\nডাক্তার আমার দেওয়া ফর্ম ও আমার স্বাস্থ্যের তথ্য দেখবেন, শুধু এই পরামর্শের জন্য।\n\nজরুরি অবস্থায় আমি অপেক্ষা করব না। ৯৯৯ নম্বরে ফোন করব বা কাছের হাসপাতালে যাব।"],
                'en' => ['Consent to this consult', "{$mark} Legal draft, not final.\n\nI agree to a consult with this doctor by video or audio call. I know that a call cannot replace an examination in person, so the doctor may send me to a hospital.\n\nThe doctor sees the form I filled in and my health information, for this consult only.\n\nIn an emergency I do not wait. I call 999 or go to the nearest hospital."],
            ]],
        ];

        $rows = [];
        foreach ($documents as [$key, $audience, $version, $required, $tick, $purposes, $texts]) {
            foreach ($texts as $locale => [$title, $body]) {
                $rows[] = [
                    'key' => $key,
                    'audience' => $audience,
                    'purposes' => $purposes,
                    'version' => $version,
                    'locale' => $locale,
                    'title' => $title,
                    'body' => $body,
                    'signup_tick' => $tick,
                    'is_required' => $required,
                    'status' => 'published',
                    'published_at' => DB::raw('now()'),
                    'published_by' => SystemActor::ID,
                ];
            }
        }

        DB::table('consent_documents')->insertOrIgnore($rows);
    }
}
