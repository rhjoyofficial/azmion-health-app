<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\AccountsProblem;

/**
 * The yes of a guest to the terms of a call they were invited to (plan-WP-16 decision 6). It is their own yes, for their own person, and
 * says nothing about the patient. The module of the calls decides whether the code is right and holds the locks: the person, then this
 * text, then the consults.
 */
final class GiveCallTerms
{
    /** The text of `consent_documents` that a guest ticks. */
    public const string KEY = 'invitee_call';

    public function __construct(private readonly RecordConsent $record) {}

    /** The text in this language, or in the other one when this has none. */
    public function text(string $locale): ?ConsentDocument
    {
        $texts = ConsentDocument::query()->where('key', self::KEY)->where('status', 'published')->get();

        return $texts->firstWhere('locale', $locale) ?? $texts->first();
    }

    /** Whether the text that was ticked still holds. It cannot be retired any more before the transaction of the caller ends. */
    public function holds(int $version, string $shownLocale): bool
    {
        return $this->locked($version, $shownLocale) !== null;
    }

    /** @throws AccountsProblem consent_text_changed (409) */
    public function handle(User $giver, string $personId, int $version, string $shownLocale): void
    {
        $text = $this->locked($version, $shownLocale) ?? throw new AccountsProblem('consent_text_changed', 409, 'version');
        $this->record->handle($personId, $text, 'given', 'in_app_tick', 'call_invite', $giver);
    }

    private function locked(int $version, string $shownLocale): ?ConsentDocument
    {
        return ConsentDocument::query()->where('key', self::KEY)->where('locale', $shownLocale)->where('version', $version)->where('status', 'published')
            ->sharedLock()->first();
    }
}
