<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Checks;

/** A medicine of another prescription of Dorodi that still runs for this person. */
final readonly class RunningLine
{
    /**
     * @param  string  $number  of its prescription; empty for a medicine the patient keeps private and has shown to this doctor
     * @param  list<Content>  $contents
     * @param  string|null  $shownNoteId  by which note it was shown (`prescription_private_conflicts`): its name goes to this doctor and into no record
     */
    public function __construct(public string $itemId, public string $name, public string $number, public array $contents, public ?string $shownNoteId = null) {}
}
