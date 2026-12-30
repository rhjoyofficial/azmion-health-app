<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Http\ETag;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\DoctorPortal\Models\ConsultNote;

/** The notes of one consult as they stand: the newest version, the older ones, and what the doctor may do with them (WorkNotes in types). */
final readonly class NoteState
{
    /** @param  list<ConsultNote>  $notes  the newest first */
    private function __construct(public ?string $version, public ?int $versionNo, private array $notes, private ConsultState $consult) {}

    public static function now(ConsultState $consult): self
    {
        $notes = array_values(ConsultNote::query()->where('consult_id', $consult->id)->orderByDesc('version_no')->get()->all());

        return new self($notes === [] ? null : ETag::of('consult_notes', $notes[0]->id), $notes === [] ? null : $notes[0]->version_no, $notes, $consult);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $isClosed = $this->consult->status === 'closed';
        $newest = $this->notes[0] ?? null;

        return [
            'version' => $this->version,
            ...self::one($newest),
            'savedAt' => $newest?->updated_at?->toIso8601ZuluString(),
            'mayWrite' => ! $isClosed,
            'mayCorrect' => $isClosed && ! $this->consult->closedForDoctor,
            'older' => array_map(self::one(...), array_slice($this->notes, 1)),
        ];
    }

    /** @return array<string, mixed> */
    private static function one(?ConsultNote $note): array
    {
        return [
            'versionNo' => $note?->version_no,
            ...NoteWords::in($note)->toArray(),
            'signedAt' => $note?->signed_at?->toIso8601ZuluString(),
            'closedUnsignedAt' => $note?->closed_unsigned_at?->toIso8601ZuluString(),
            'reason' => $note?->amend_reason,
        ];
    }
}
