<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

/**
 * What a reviewer chose for one document: accepted with its dates, or refused with a reason. Two texts, two readers (R9,
 * H5): the note of an accepted document is for colleagues, the reason of a refused one is read by the doctor. So the text
 * of the other kind is not dropped in silence but refused: the reviewer thought somebody else would read it.
 */
final readonly class CredentialChoice
{
    private function __construct(
        public bool $isVerified,
        public ?string $issuedOn,
        public ?string $expiresOn,
        /** The note or the reason, as the choice says. */
        public ?string $text,
    ) {}

    /**
     * @param  array<array-key, mixed>  $typed  decision (`verified` or `rejected`), issued_on, expires_on, note, reason
     *
     * @throws DoctorProblem 422 `credential_text_misplaced`, `reason_missing`
     */
    public static function from(array $typed, string $field = 'form'): self
    {
        $isVerified = ($typed['decision'] ?? null) === 'verified';
        $note = self::text($typed['note'] ?? null);
        $reason = self::text($typed['reason'] ?? null);
        if (($isVerified ? $reason : $note) !== null) {
            throw new DoctorProblem('credential_text_misplaced', 422, $field, 'doctors_admin');
        }
        if ($isVerified) {
            return new self(true, self::text($typed['issued_on'] ?? null), self::text($typed['expires_on'] ?? null), $note);
        }

        return new self(false, null, null, ReviewGuard::reason($reason, $field === 'form' ? 'reason' : $field));
    }

    /**
     * As it waits in the row of a first approval, and comes back from it for the second one (decision 21).
     *
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'decision' => $this->isVerified ? 'verified' : 'rejected',
            'issued_on' => $this->issuedOn,
            'expires_on' => $this->expiresOn,
            $this->isVerified ? 'note' : 'reason' => $this->text,
        ];
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
