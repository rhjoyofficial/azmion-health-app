<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTarget;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The yes to a referral as a row of evidence, and its withdrawal (plan-WP-12 decision 43). RecordConsent lets only the person and a manager
 * of the family give it. Whoever calls holds the person and has read the referral under that lock.
 */
final class GiveReferralConsent
{
    public const string KEY = 'referral_share';

    private const string CONTEXT = 'referral';

    public function __construct(private readonly RecordConsent $record) {}

    /** The published text in this language, or null: a language without one never falls back to words nobody read. */
    public function text(string $locale): ?ConsentDocument
    {
        return ConsentDocument::query()->where('key', self::KEY)->where('locale', $locale)->where('status', 'published')->first();
    }

    /**
     * @param  string  $shownLocale  the language of the text the page showed
     * @return string the id of the row of evidence
     *
     * @throws AccountsProblem consent_text_changed (409)
     * @throws NotFoundHttpException this login may not say yes for the person
     */
    public function give(User $giver, string $personId, string $referralId, int $version, string $shownLocale): string
    {
        $text = $this->locked($shownLocale);
        if ($text === null || $text->version !== $version) {
            throw new AccountsProblem('consent_text_changed', 409, 'version');
        }

        return $this->record->handle($personId, $text, 'given', 'in_app_tick', self::CONTEXT, $giver, target: new ConsentTarget('referral', $referralId))->id;
    }

    /** Under the text of today, in the language of the yes: a retired text takes no new row. */
    public function withdraw(User $giver, string $personId, string $referralId, string $givenRecordId): void
    {
        $locale = ConsentRecord::query()->with('document')->findOrFail($givenRecordId)->document?->locale;
        $text = $this->locked($locale ?? 'bn') ?? throw new AccountsProblem('consent_text_changed', 409, 'version');
        $this->record->handle($personId, $text, 'withdrawn', 'in_app_tick', self::CONTEXT, $giver, target: new ConsentTarget('referral', $referralId));
    }

    /** The text cannot be retired between this reading and the commit. */
    private function locked(string $locale): ?ConsentDocument
    {
        return ConsentDocument::query()->where('key', self::KEY)->where('locale', $locale)->where('status', 'published')->sharedLock()->first();
    }
}
