<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Core\Audit\AuditLogger;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTexts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Starts a new version of a consent text (AD-36, plan-WP-08 decision 25): a pair of drafts in Bangla and English with the
 * next version number, both holding the title and text the admin gave. What the key is for (audience, sign-up tick,
 * required) is copied from the version before it and is never an input; a purpose may be added, never dropped. The
 * trigger consent_documents_version_guard holds the same rules in the database.
 *
 * One draft version of a key at a time: a second one is refused, also when two admins press at once (the UNIQUE on key,
 * version and language lets one in).
 */
final class DraftConsentText
{
    public function __construct(private readonly ConsentTexts $texts, private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $purposes
     * @return int the version number of the new pair
     *
     * @throws AccountsProblem consent_draft_open (409), consent_purpose_dropped (422)
     */
    public function handle(string $key, array $purposes, string $title, string $body, string $reason): int
    {
        try {
            return DB::transaction(function () use ($key, $purposes, $title, $body, $reason): int {
                $latest = $this->texts->lock($key)->first() ?? throw new NotFoundHttpException;
                if ($latest->status === 'draft') {
                    throw self::open();
                }
                $this->texts->assertKept($latest->purposes, $purposes);

                $version = $latest->version + 1;
                foreach (ConsentTexts::LOCALES as $locale) {
                    $draft = new ConsentDocument;
                    $draft->forceFill([
                        'key' => $key,
                        'version' => $version,
                        'locale' => $locale,
                        'audience' => $latest->audience,
                        'signup_tick' => $latest->signup_tick,
                        'is_required' => $latest->is_required,
                        'purposes' => $this->texts->ordered($purposes),
                        'title' => $title,
                        'body' => $body,
                        'status' => 'draft',
                    ])->save();
                    if ($locale === ConsentTexts::LOCALES[0]) {
                        $this->audit->audit('consent_text.drafted', $draft, after: ['version' => $version, 'status' => 'draft'], reason: $reason);
                    }
                }

                return $version;
            }, 2);
        } catch (UniqueConstraintViolationException) {
            throw self::open();
        }
    }

    private static function open(): AccountsProblem
    {
        return new AccountsProblem('consent_draft_open', 409, 'key');
    }
}
