<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\DoctorPortal\Models\ConsultNote;
use App\Modules\Doctors\Support\BookedWith;
use Illuminate\Support\Facades\DB;

/** The signed notes of the other consults of a patient, each in its newest version; not those of a consult hidden from this doctor. */
final readonly class OlderNotes
{
    public function __construct(private PrivacyFilter $privacy, private BookedWith $doctors) {}

    /** @return Paginated<array<string, mixed>> the newest first */
    public function page(User $doctor, string $personId, ?string $exceptConsultId, ListQuery $list): Paginated
    {
        // In a table of its own, so that the page is sorted by the signature of the version that is shown.
        $notes = DB::table('consult_notes')->join('consults', 'consults.id', '=', 'consult_notes.consult_id')
            ->where('consults.person_id', $personId)->when($exceptConsultId !== null, static fn ($others) => $others->where('consults.id', '<>', $exceptConsultId))
            ->whereNotIn('consults.id', $this->privacy->hiddenFromDoctor($doctor->id, $personId, HiddenItemType::Consult))
            ->whereNotNull('consult_notes.signed_at')
            ->whereNotExists(static fn ($newer) => $newer->selectRaw('1')->from('consult_notes as newer')
                ->whereColumn('newer.consult_id', 'consult_notes.consult_id')->whereColumn('newer.version_no', '>', 'consult_notes.version_no')->whereNotNull('newer.signed_at'))
            ->select('consult_notes.*');
        $page = $list->defaultSort('-signed_at')->cursor(ConsultNote::query()->fromSub($notes, 'consult_notes'));
        $names = $this->doctors->doctors(array_values(array_unique(array_map(static fn (ConsultNote $note): string => (string) $note->signed_by_doctor_id, $page->data))));

        return $page->through(static fn (ConsultNote $note): array => self::row($note, $names[(string) $note->signed_by_doctor_id]['name'] ?? null));
    }

    /** @return array<string, mixed> */
    private static function row(ConsultNote $note, ?string $doctor): array
    {
        return ['id' => $note->id, 'on' => $note->signed_at === null ? null : DhakaTime::date($note->signed_at), 'doctor' => $doctor, ...NoteWords::in($note)->toArray()];
    }
}
