<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Core\Audit\AuditLogger;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Support\VideoKeys;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Support\ComplaintReaders;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\StaffWho;
use Illuminate\Support\Facades\DB;

/** One message of the contact page for whoever of ours may read it (plan-WP-15 decision 32). */
final class ShowContactMessage
{
    private const int MOST_DOCTORS = 10;

    public function __construct(
        private readonly ContactDesk $desk,
        private readonly ContactReaders $readers,
        private readonly ComplaintReaders $complaints,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @return array<string, mixed> ContactCase of types/contact-pages.d.ts */
    public function handle(User $staff, string $id): array
    {
        $one = $this->desk->find($staff, $id);
        $names = LoginNames::of([$one->assigned_to, $one->urgent_seen_by, $one->done_by]);
        $isPrivate = ContactReaders::isPrivate($one);
        $isAdmin = $this->readers->isAdmin($staff);
        $isInWork = in_array($one->status, ContactDesk::IN_WORK, true);
        $isMine = $isInWork && $one->assigned_to === $staff->id;
        $complaint = Complaint::query()->where('contact_message_id', $one->id)->first(['id', 'number']);
        $video = $one->video_id === null ? null : DB::table('health_videos')->where('id', $one->video_id)->value('title');

        return [
            'id' => $one->id, 'number' => $one->number, 'topic' => $one->topic, 'state' => $one->status, 'words' => $one->body_enc, 'language' => $one->locale,
            'name' => $one->name_enc, 'phone' => $one->phone_enc === null ? null : BdPhone::mask($one->phone_enc), 'email' => $one->email_enc,
            'createdAt' => $one->created_at->toIso8601ZuluString(), 'dueAt' => $one->due_at->toIso8601ZuluString(), 'isLate' => $isInWork && $one->due_at->lt($this->clock->now()),
            'urgentAt' => SeeAlarm::stateOf($one), 'seenBy' => $names[$one->urgent_seen_by] ?? null,
            'handledBy' => $names[$one->assigned_to] ?? null, 'isMine' => $isMine, 'isHandedOver' => $one->handed_over_at !== null,
            'outcome' => $one->outcome_note_enc, 'endedBy' => $names[$one->done_by] ?? null, 'endedAt' => $one->done_at?->toIso8601ZuluString(),
            'video' => $video === null ? null : ['title' => (string) $video, 'url' => $staff->can(VideoKeys::READ_REPORTS) ? "/admin/videos/{$one->video_id}" : null],
            'complaint' => $complaint === null ? null : [
                'number' => $complaint->number, 'url' => $this->complaints->readable($staff)->whereKey($complaint->id)->exists() ? "/admin/complaints/{$complaint->id}" : null,
            ],
            'may' => [
                'take' => $isInWork && ! $isMine && ($one->assigned_to === null || $isAdmin),
                'handOver' => $isInWork && ! $isPrivate,
                'done' => $isMine && $one->topic !== 'complaint',
                'complaint' => $isMine && $this->readers->isLead($staff),
                'spam' => $isMine && ($isAdmin || ! $isPrivate),
            ],
        ];
    }

    /** The whole number, to call them; written down with the name of the one who asked. */
    public function number(User $staff, string $id): ?string
    {
        return DB::transaction(function () use ($staff, $id): ?string {
            $one = $this->desk->find($staff, $id);
            if ($one->phone_enc !== null) {
                $this->audit->audit('support.number_shown', $one);
            }

            return $one->phone_enc;
        });
    }

    /**
     * Whom of our doctors it can be about, by a piece of the name or the number of the register.
     *
     * @return list<array{id: string, name: string, register: string}>
     */
    public function doctors(string $asked): array
    {
        $like = '%'.addcslashes(trim($asked), '%_\\').'%';
        $found = DB::table('doctors')->whereNull('erased_at')->whereRaw("(full_name ILIKE ? ESCAPE '\\' OR bmdc_number ILIKE ? ESCAPE '\\')", [$like, $like])
            ->orderBy('full_name')->orderBy('id')->limit(self::MOST_DOCTORS)->get(['id', 'full_name', 'bmdc_number']);

        return array_values($found->map(fn (object $one): array => ['id' => $one->id, 'name' => $one->full_name, 'register' => $one->bmdc_number])->all());
    }

    /** @return list<array{id: string, name: string}> whom of our people it can be about */
    public function colleagues(User $staff): array
    {
        $names = LoginNames::of(array_column(array_filter(StaffWho::all(), fn (User $one): bool => $one->id !== $staff->id), 'id'));
        asort($names);

        return array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
    }
}
