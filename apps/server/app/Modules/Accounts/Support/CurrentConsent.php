<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use LogicException;

/**
 * "The sign-up consent of this person is current": the answer of ConsentStatus::currentConsentOf() as an object, so that who has just
 * asked can hand it on and nobody asks twice in one transaction. It is no bool, because a bare yes could be handed on for another
 * person, and then a consult opens without consent and nobody hears of it. No guard of the database stands behind that:
 * `consults.ai_listening_allowed` is a copy, and WP-16 asks again when the call starts.
 *
 * True for the moment it was asked. Ask under the lock of the person (PersonGuard), use it in the same transaction, and never keep it.
 * Only ConsentStatus makes one (tests/Architecture/RulesTest).
 */
final readonly class CurrentConsent
{
    /** @param  array<string, int>  $versions  the required texts the person has agreed to: key => published version */
    private function __construct(public string $personId, public array $versions) {}

    /**
     * For ConsentStatus alone.
     *
     * @param  array<string, int>  $versions
     */
    public static function found(string $personId, array $versions): self
    {
        return new self($personId, $versions);
    }

    /** @throws LogicException it speaks of somebody else: a mistake in the code, never an answer for the user */
    public function assertOf(string $personId): void
    {
        if (strcasecmp($this->personId, $personId) !== 0) {
            throw new LogicException('this consent is of another person');
        }
    }
}
