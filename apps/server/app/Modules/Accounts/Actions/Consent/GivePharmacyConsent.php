<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentTarget;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The yes to sending medicines of one prescription to one pharmacy, as a row of evidence for that order (FR-RX-13, BR-05, plan-WP-22
 * decision 3). RecordConsent lets only the person and a manager of the family give it. Whoever calls holds the person.
 */
final class GivePharmacyConsent
{
    public const string KEY = 'pharmacy_send';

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
    public function give(User $giver, string $personId, string $orderId, int $version, string $shownLocale): string
    {
        // The text cannot be retired between this reading and the commit.
        $text = ConsentDocument::query()->where('key', self::KEY)->where('locale', $shownLocale)->where('status', 'published')->sharedLock()->first();
        if ($text === null || $text->version !== $version) {
            throw new AccountsProblem('consent_text_changed', 409, 'version');
        }

        return $this->record->handle($personId, $text, 'given', 'in_app_tick', 'pharmacy_send', $giver, target: new ConsentTarget('service_order', $orderId))->id;
    }
}
