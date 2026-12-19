<?php

declare(strict_types=1);

namespace Database\Seeders\Accounts;

use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Support\ConsentPages;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The two sign-up documents (plan-WP-07 decisions 36, 37): `signup_required` (tick 1: terms, privacy, recording, AI
 * listening) and `signup_optional` (tick 2: improvement, offers), Bangla and English, version 1, published by the
 * system user. Sample text carrying the legal draft mark (FR-WEB-03); the company replaces it through AD-36 (WP-08)
 * with a new version before real use. Insert-or-skip on (key, version, locale): a published text is frozen.
 */
final class ConsentDocumentSeeder extends Seeder
{
    public function run(): void
    {
        $mark = ConsentPages::DRAFT_MARK;
        $documents = [
            ['signup_required', 1, true, '{terms,privacy,recording,ai_listening}', [
                'bn' => ['শর্তাবলি ও গোপনীয়তা', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমি দরদীর শর্তাবলি ও গোপনীয়তা নীতি পড়েছি এবং মেনে নিচ্ছি।\n\nআমি জানি পরামর্শের কল রেকর্ড হতে পারে এবং ডাক্তারকে সাহায্য করতে এআই শুনতে পারে; সিদ্ধান্ত সবসময় ডাক্তারের।"],
                'en' => ['Terms and privacy', "{$mark} Legal draft, not final.\n\nI have read and accept the Dorodi terms and privacy policy.\n\nI know a consultation call may be recorded and an AI assistant may listen to help the doctor; the doctor always decides."],
            ]],
            ['signup_optional', 1, false, '{improvement,offers}', [
                'bn' => ['সেবা উন্নয়ন ও অফার', "{$mark} আইনি খসড়া, চূড়ান্ত নয়।\n\nআমার নাম ছাড়া তথ্য দিয়ে সেবা উন্নত করা যাবে, এবং আমাকে অফার ও খবর পাঠানো যাবে। পরে সেটিংস থেকে বন্ধ করা যাবে।"],
                'en' => ['Service improvement and offers', "{$mark} Legal draft, not final.\n\nMy data without my name may be used to improve the service, and I may receive offers and news. I can turn this off later in settings."],
            ]],
        ];

        $rows = [];
        foreach ($documents as [$key, $version, $required, $purposes, $texts]) {
            foreach ($texts as $locale => [$title, $body]) {
                $rows[] = [
                    'key' => $key,
                    'audience' => 'patient',
                    'purposes' => $purposes,
                    'version' => $version,
                    'locale' => $locale,
                    'title' => $title,
                    'body' => $body,
                    'signup_tick' => $required ? 1 : 2,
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
