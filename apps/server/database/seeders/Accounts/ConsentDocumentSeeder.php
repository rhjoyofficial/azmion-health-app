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
 *
 * `caregiver_link` has a second version (plan-WP-08 decision 48 as corrected on 25 Dec 2026): it says that booking also opens the
 * form and the recording for the doctor, and carries the purpose `consult_form`. A link agreed to on version 1 stays on version 1.
 * `dependant_permission` has one too (finding 37 of 2 Jan 2027): it says that every adult of the family sees the dependant. Only the sign-up
 * texts are ever asked for again (ConsentStatus::dueFor), so nobody who declared on version 1 is asked anew.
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
            // plan-WP-16 decision 6: whoever comes into the call of somebody else with a code ticks this first.
            ['invitee_call', 'patient', 1, true, null, '{terms}', [
                'bn' => ['অন্যের কলে যোগ দেওয়া', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি অন্য একজনের পরামর্শের কলে যোগ দিচ্ছি। কলে যা শুনি, দেখি বা পড়ি, তা কাউকে বলব না, আর কিছু রেকর্ড করব না বা ছবি তুলব না।\n\nকলের সবাই আমার নাম দেখবেন, আমি বললে আমার কথা শুনবেন। কলটি রেকর্ড হতে পারে।\n\nরোগী যেকোনো সময় আমার আসা বন্ধ করতে পারেন।"],
                'en' => ['Joining the call of somebody else', "{$mark} Legal draft, not final.\n\nI am joining the consult of another person. I tell nobody what I hear, see or read in it, and I do not record it or take pictures.\n\nEverybody in the call sees my name and hears me when I speak. The call may be recorded.\n\nThe patient can end my part at any time."],
            ]],
            // plan-WP-12 decision 25: asked for each consult, never at sign-up. A caregiver with the scope may say it for the patient.
            ['consult_consent', 'patient', 1, true, null, '{consult}', [
                'bn' => ['এই পরামর্শের সম্মতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি এই ডাক্তারের সাথে ভিডিও বা অডিও কলে পরামর্শ নিতে রাজি। আমি জানি, কলে শরীর পরীক্ষা করা যায় না, তাই ডাক্তার আমাকে সরাসরি হাসপাতালে যেতে বলতে পারেন।\n\nডাক্তার আমার দেওয়া ফর্ম ও আমার স্বাস্থ্যের তথ্য দেখবেন, শুধু এই পরামর্শের জন্য।\n\nজরুরি অবস্থায় আমি অপেক্ষা করব না। ৯৯৯ নম্বরে ফোন করব বা কাছের হাসপাতালে যাব।"],
                'en' => ['Consent to this consult', "{$mark} Legal draft, not final.\n\nI agree to a consult with this doctor by video or audio call. I know that a call cannot replace an examination in person, so the doctor may send me to a hospital.\n\nThe doctor sees the form I filled in and my health information, for this consult only.\n\nIn an emergency I do not wait. I call 999 or go to the nearest hospital."],
            ]],
            ['referral_share', 'patient', 1, true, null, '{sharing}', [
                'bn' => ['আরেকজন ডাক্তারের কাছে যাওয়ার সম্মতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমার ডাক্তার আমাকে আরেকজন ডাক্তার দেখাতে বলেছেন। আমি এতে রাজি।\n\nআমি বুকিং করলে সেই ডাক্তার জানবেন কে আমাকে পাঠিয়েছেন আর কেন। অন্য রোগীর ডাক্তারের মতোই তিনি আমার ফর্ম ও আমার স্বাস্থ্যের তথ্য দেখবেন, শুধু সেই পরামর্শের জন্য।\n\nআমি না-ও বলতে পারি। বুকিং না করা পর্যন্ত আমি মত বদলাতে পারি।"],
                'en' => ['Consent to go to another doctor', "{$mark} Legal draft, not final.\n\nMy doctor asks me to see another doctor. I agree to it.\n\nWhen I book, that doctor learns who sent me and why. Like the doctor of any consult, they see the form I filled in and my health information, for that consult only.\n\nI can say no. Until I book I can change my mind."],
            ]],
            // plan-WP-22 decision 3: asked for each order at a pharmacy.
            ['pharmacy_send', 'patient', 1, true, null, '{sharing}', [
                'bn' => ['ফার্মেসিতে প্রেসক্রিপশন পাঠানোর সম্মতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি যে ওষুধগুলো বেছে নিয়েছি, সেগুলো এই ফার্মেসিতে পাঠাতে রাজি। ফার্মেসি দেখবে ওষুধের নাম, পরিমাণ ও খাওয়ার নিয়ম, ডাক্তারের নাম, আর আমার নাম, বয়স, ফোন ও ঠিকানা।\n\nফার্মেসি আমার রোগের নাম, অন্য ওষুধ বা ডাক্তারের অন্য কথা দেখবে না। অর্ডার শেষ হলে ফার্মেসি এগুলো আর দেখতে পাবে না।\n\nফার্মেসি কাজ শুরু করার আগে আমি অর্ডারটি বাতিল করতে পারি।"],
                'en' => ['Consent to send a prescription to a pharmacy', "{$mark} Legal draft, not final.\n\nI agree to send the medicines I chose to this pharmacy. The pharmacy sees the names, the amounts and how they are taken, the name of the doctor, and my name, age, phone and address.\n\nThe pharmacy does not see my illness, my other medicines or anything else the doctor wrote. When the order is over, the pharmacy sees none of it any more.\n\nI can cancel the order until the pharmacy has begun."],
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

        $this->newVersion('caregiver_link', 2, '{sharing,consult_form}', [
            'bn' => ['দেখাশোনাকারী যুক্ত করা', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি যাঁকে দেখাশোনাকারী হিসেবে যুক্ত করছি, তিনি শুধু আমার টিক দেওয়া কাজগুলো করতে পারবেন।\n\nবুকিংয়ে টিক দিলে তিনি আমার হয়ে পরামর্শ বুক করতে, দেখতে, সময় বদলাতে ও বাতিল করতে পারবেন। ডাক্তারের জন্য ফর্মটিও তিনি পড়তে ও পূরণ করতে পারবেন, আর ডাক্তারের জন্য কথার রেকর্ডিং শুনতে ও করতে পারবেন। এতে তিনি আমার স্বাস্থ্যের কথা জানবেন।\n\nপেমেন্টে টিক দিলে তিনি আমার হয়ে টাকা দিতে পারবেন।\n\nআমি যেকোনো সময় এই সংযোগ বন্ধ করতে পারি।"],
            'en' => ['Adding a caregiver', "{$mark} Legal draft, not final.\n\nThe person I add as my caregiver can do only what I tick.\n\nIf I tick booking, they can book, see, move and cancel consults for me. They can also read and fill in the form for the doctor, and hear and make the voice recording for the doctor. This tells them about my health.\n\nIf I tick payments, they can pay for me.\n\nI can end this link at any time."],
        ]);
        $this->newVersion('dependant_permission', 2, '{sharing}', [
            'bn' => ['প্রাপ্তবয়স্ক নির্ভরশীলের অনুমতি', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি জানাচ্ছি যে এই প্রাপ্তবয়স্ক মানুষটির হয়ে তাঁর স্বাস্থ্যসেবা দেখাশোনার অনুমতি বা অধিকার আমার আছে।\n\nআমার পরিবারের প্রত্যেক প্রাপ্তবয়স্ক তাঁর স্বাস্থ্য রেকর্ড দেখবেন ও দেখাশোনা করবেন, পরে যাঁরা পরিবারে যোগ দেবেন তাঁরাও। আমি তাঁকে এটা বলেছি, এবং তিনি এতেও রাজি।\n\nতিনি নিজে অ্যাকাউন্ট খুললে তাঁর তথ্য তাঁর কাছে চলে যাবে।"],
            'en' => ['Permission for an adult dependant', "{$mark} Legal draft, not final.\n\nI declare that I have the permission or the right to manage this adult's care on their behalf.\n\nEvery adult of my family sees and manages their health record, also those who join the family later. I have told them so, and they agree to that too.\n\nIf they open their own account, their record moves to them."],
        ]);
    }

    /**
     * The next version of a text, the way PublishConsentText does it: a draft in both languages, then the old one retired and the new
     * one published in ONE transaction. Only right after the version before it: a version the office drafted or published itself stays.
     *
     * @param  array<'bn'|'en', array{string, string}>  $texts
     */
    private function newVersion(string $key, int $version, string $purposes, array $texts): void
    {
        DB::transaction(function () use ($key, $version, $purposes, $texts): void {
            $rows = DB::table('consent_documents')->where('key', $key)->orderBy('id')->lockForUpdate()->get();
            $before = $rows->where('status', 'published')->firstWhere('version', $version - 1);
            if ($before === null || $rows->max('version') >= $version) {
                return;
            }
            foreach ($texts as $locale => [$title, $body]) {
                DB::table('consent_documents')->insert([
                    'key' => $key, 'audience' => $before->audience, 'purposes' => $purposes, 'version' => $version, 'locale' => $locale, 'title' => $title,
                    'body' => $body, 'signup_tick' => $before->signup_tick, 'is_required' => $before->is_required, 'status' => 'draft',
                ]);
            }
            DB::table('consent_documents')->where('key', $key)->where('status', 'published')->update(['status' => 'retired']);
            DB::table('consent_documents')->where('key', $key)->where('version', $version)
                ->update(['status' => 'published', 'published_at' => DB::raw('now()'), 'published_by' => SystemActor::ID]);
        });
    }
}
