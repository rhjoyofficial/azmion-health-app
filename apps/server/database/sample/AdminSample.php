<?php

declare(strict_types=1);

namespace Database\Sample;

use App\Core\Ids\SystemActor;
use App\Core\Sample\SampleTally;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What WP-09 adds to the sample set (plan-WP-09 decision 51, last in tag order, after RuleData):
 *
 * - a staff profile for each staff and partner sample login (HW, PU, OPS, FIN, CE, ML, ADM, APR), the ML one with the
 *   sample BMDC number SAMPLE-ML-0001 (a medical lead in sample mode only, decision 15). DOC, DUT and SUP are doctor
 *   accounts: the staff_profiles kind guard refuses them; their names come from `doctors`.
 * - the sample website: the `about` page, one FAQ, the `terms` legal draft and two blog posts (one live, one scheduled
 *   a week ahead), each in Bangla and English (the editor makes both languages of a slug, decision 42), every title
 *   marked Sample. No custom role and no setting override: a clean catalogue for testing.
 *
 * Repeatable by natural key (the profile's user, the entry's kind + slug + language, the version number): a second
 * seed adds nothing and changes nothing already there. Console work, so the system actor writes the rows. A reset
 * deletes the ENTRIES (their versions go with them, ON DELETE CASCADE) and the profiles of the sample logins, before
 * LoginsSample removes the logins (a reset runs the parts in reverse order).
 */
final class AdminSample extends SamplePart
{
    /** code => [display name, title, BMDC number] */
    public const array PROFILES = [
        'HW' => ['Sample Health Worker', 'Health worker', null],
        'PU' => ['Sample Partner Desk', 'Lab desk', null],
        'OPS' => ['Sample Operations', 'Operations', null],
        'FIN' => ['Sample Finance', 'Finance', null],
        'CE' => ['Sample Content Editor', 'Content editor', null],
        'ML' => ['Sample Medical Lead', 'Medical lead', 'SAMPLE-ML-0001'],
        'ADM' => ['Sample Admin', 'Admin', null],
        'APR' => ['Sample Approver', 'Approver', null],
    ];

    /** [kind, slug, how it is shown: published, scheduled (a week ahead) or legal draft (published, marked draft)] */
    public const array ENTRIES = [
        ['page', 'about', 'published'],
        ['faq', 'sample-questions', 'published'],
        ['legal', 'terms', 'legal_draft'],
        ['post', 'sample-health-tips', 'published'],
        ['post', 'sample-winter-care', 'scheduled'],
    ];

    /** slug => [English title, Bangla title]; the body says it is sample text in the same language */
    private const array TITLES = [
        'about' => ['Sample: About Dorodi', 'Sample: দরদি সম্পর্কে'],
        'sample-questions' => ['Sample: Common questions', 'Sample: সাধারণ প্রশ্ন'],
        'terms' => ['Sample: Terms of use', 'Sample: ব্যবহারের শর্ত'],
        'sample-health-tips' => ['Sample: Five habits for a healthy heart', 'Sample: সুস্থ হৃদয়ের পাঁচটি অভ্যাস'],
        'sample-winter-care' => ['Sample: Care for children in winter', 'Sample: শীতে শিশুর যত্ন'],
    ];

    private const array BODY = [
        'en' => 'Sample text for testing. The company writes the real words before going live.',
        'bn' => 'পরীক্ষার জন্য নমুনা লেখা। চালু করার আগে কোম্পানি আসল লেখা দেবে।',
    ];

    protected function write(SampleTally $tally): void
    {
        foreach (self::PROFILES as $code => [$name, $title, $bmdc]) {
            $userId = DB::table('users')->where('email', LoginsSample::email($code))->where('is_sample', true)->value('id');
            if (! is_string($userId)) {
                throw new RuntimeException("AdminSample needs the sample {$code} login: LoginsSample must run first.");
            }
            $this->ensureKeyed($tally, 'staff_profiles', ['user_id' => $userId], [
                'display_name' => $name, 'title' => $title, 'bmdc_number' => $bmdc,
                'created_by' => SystemActor::ID, 'updated_by' => SystemActor::ID,
            ]);
        }

        $now = $this->clock->now();
        foreach (self::ENTRIES as [$kind, $slug, $shown]) {
            foreach (['bn', 'en'] as $locale) {
                $entryId = $this->ensure($tally, 'cms_entries', ['kind' => $kind, 'slug' => $slug, 'locale' => $locale], [
                    'status' => 'draft', 'is_legal_draft' => $kind === 'legal',
                ]);
                $versionId = $this->ensure($tally, 'cms_entry_versions', ['entry_id' => $entryId, 'version' => 1], [
                    'title' => self::TITLES[$slug][$locale === 'en' ? 0 : 1],
                    'blocks' => json_encode([['type' => 'paragraph', 'spans' => [['text' => self::BODY[$locale]]]]], JSON_THROW_ON_ERROR),
                    'seo' => json_encode(['title' => null, 'description' => null], JSON_THROW_ON_ERROR),
                    'edited_by' => SystemActor::ID,
                ]);

                // Shown once: a later seed leaves an entry as it finds it (an editor may have changed it since).
                $row = DB::table('cms_entries')->where('id', $entryId)->first(['status', 'scheduled_for']);
                if ($row === null || $row->status !== 'draft' || $row->scheduled_for !== null) {
                    continue;
                }
                DB::table('cms_entries')->where('id', $entryId)->update($shown === 'scheduled'
                    ? ['scheduled_version_id' => $versionId, 'scheduled_for' => $now->addWeek()->format('Y-m-d H:i:s.uP')]
                    : ['status' => 'published', 'published_version_id' => $versionId, 'published_at' => $now->format('Y-m-d H:i:s.uP')]);
            }
        }
    }

    protected function remove(SampleTally $tally): void
    {
        foreach (self::ENTRIES as [$kind, $slug]) {
            $this->delete($tally, 'cms_entries', fn (Builder $q) => $q->where('kind', $kind)->where('slug', $slug));
        }

        $users = DB::table('users')->where('is_sample', true)
            ->whereIn('email', array_map(LoginsSample::email(...), array_keys(self::PROFILES)))->pluck('id')->all();
        $this->delete($tally, 'staff_profiles', fn (Builder $q) => $q->whereIn('user_id', $users));
    }
}
