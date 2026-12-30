<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

use App\Modules\Prescriptions\Support\RxText;

/**
 * One thing the checker says about a draft. `code` is the number of the rule, the pair or the content and never a condition or an
 * illness: it stands in the open in the database (plan-WP-17, `prescription_warnings`). The sentences are encrypted there.
 */
final readonly class Finding
{
    /**
     * @param  'interaction'|'allergy'|'rule'|'dose'|'duplicate'|'not_checked'|'words'  $kind
     * @param  string|null  $itemId  the line it is about; null: the whole prescription
     * @param  'in_person'|'not_prescribed'|null  $asks  what the tick answers, beside "I have read this"
     * @param  string|null  $shownNoteId  it is about a private medicine that the patient has shown to this doctor alone
     * @param  bool  $sayDoNotStop  the ready sentence for the advice belongs to it (decision 10)
     */
    public function __construct(
        public string $code,
        public string $kind,
        public Level $level,
        public ?string $itemId,
        public string $textBn,
        public string $textEn,
        public ?string $asks = null,
        public bool $sayDoNotStop = false,
        public ?string $shownNoteId = null,
    ) {}

    /** What is stored and signed. More people read that than this doctor, so a medicine shown to one doctor has no name there. */
    public function recordText(): string
    {
        return $this->shownNoteId === null ? $this->textEn : RxText::in('en', 'rx_check.shown_record');
    }

    /**
     * With its sentence in both languages from lang/json/rx_check.
     *
     * @param  'interaction'|'allergy'|'rule'|'dose'|'duplicate'|'not_checked'|'words'  $kind
     * @param  array<string, string>  $values
     * @param  'in_person'|'not_prescribed'|null  $asks
     */
    public static function say(string $code, string $kind, Level $level, ?string $itemId, string $key, array $values = [], ?string $asks = null, bool $sayDoNotStop = false): self
    {
        return new self($code, $kind, $level, $itemId, RxText::in('bn', "rx_check.{$key}", $values), RxText::in('en', "rx_check.{$key}", $values), $asks, $sayDoNotStop);
    }

    /** The same finding again after a save: the doctor's answer belongs to it. */
    public function key(): string
    {
        return $this->code.'|'.($this->itemId ?? '');
    }

    public function text(string $locale): string
    {
        return $locale === 'bn' ? $this->textBn : $this->textEn;
    }
}
