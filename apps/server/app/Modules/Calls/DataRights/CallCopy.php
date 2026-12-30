<?php

declare(strict_types=1);

namespace App\Modules\Calls\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\Sections\KnownToday;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Booking\Support\CallHeads;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallInvite;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Doctors\Support\BookedWith;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The consults of one person in the copy of their data (plan-WP-16): each one that began, who was in the call, and what was written beside
 * it, the newest consult first. A paper is named here with its moment; the paper itself is in the part of the health record.
 *
 * Who it was stands there by name only for the doctors and for those who manage or care for the person today (KnownToday). Of a consult
 * of somebody else, into which this person was invited, only the moment is told, and how the invitation ended: what was said there, and
 * whose consult it was, belongs to the other one.
 *
 * How a consult ended is told in our words. What the doctor wrote about that, and why it was closed without a prescription, is for the
 * doctor and the office (plan-WP-17 decision 24): the copy may also go to a parent.
 */
final class CallCopy
{
    private const array FHIR = ['in_progress' => 'in-progress', 'interrupted' => 'onleave', 'ended' => 'finished', 'closed' => 'finished', 'cancelled' => 'cancelled'];

    public function __construct(
        private readonly KnownToday $known,
        private readonly PersonNames $names,
        private readonly BookedWith $with,
        private readonly CallHeads $heads,
        private readonly Clock $clock,
    ) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $consults = Consult::query()->where('person_id', $personId)->whereNotNull('started_at')->orderByDesc('started_at')->orderByDesc('id')->get();
        $ids = $consults->pluck('id')->all();
        $sessions = CallSession::query()->whereIn('consult_id', $ids)->pluck('consult_id', 'id')->all();
        $places = CallParticipant::query()->whereIn('call_session_id', array_keys($sessions))->whereNotNull('joined_at')->whereNotNull('user_id')
            ->orderBy('joined_at')->orderBy('id')->get()->groupBy(static fn (CallParticipant $one): string => $sessions[$one->call_session_id]);
        $messages = CallMessage::query()->whereIn('consult_id', $ids)->orderBy('sent_at')->orderBy('id')->get()->groupBy('consult_id');
        $recordings = Recording::query()->whereIn('consult_id', $ids)->get()->keyBy('consult_id');
        $login = DB::table('persons')->where('id', $personId)->value('user_id');
        $asked = $this->wishes()->whereIn('recording_id', $recordings->pluck('id'))->get()->groupBy('recording_id');
        $heads = $this->heads->ofMany(array_values($consults->pluck('booking_id')->filter()->all()));
        $who = $this->who($personId, [...$places->flatten(1)->pluck('user_id')->all(), ...$messages->flatten(1)->pluck('sender_user_id')->all()]);

        foreach ($consults as $consult) {
            $head = $heads[$consult->booking_id] ?? null;
            $part->resource($this->encounter($consult, $head['doctorName'] ?? null));
            $part->line('call', $head['number'] ?? null, self::time($consult->started_at), self::time($consult->ended_at), $head['doctorName'] ?? null, SectionPart::word("call_status.{$consult->status}"));
            $part->line('call_end', $this->outcome($consult), $this->closed($consult));
            $recording = $recordings->get($consult->id);
            if ($recording !== null) {
                $part->line('call_recording', ...self::recorded($recording));
                foreach ($asked->get($recording->id) ?? [] as $one) {
                    // The words are of the one who wrote them: of somebody else only that they asked.
                    $isOwn = is_string($login) && $one->requested_by === $login;
                    $part->line('call_recording_asked', self::askedAt($one), $isOwn ? self::words($one) : SectionPart::word('call_recording.by_side'));
                }
            }
            foreach (($places->get($consult->id) ?? new Collection)->unique('user_id') as $place) {
                $part->line('call_person', $who[$place->user_id], SectionPart::word("call_role.{$place->role}"));
            }
            foreach ($messages->get($consult->id) ?? [] as $message) {
                $part->resource($this->communication($message, $personId));
                $part->line($message->file_id === null ? 'call_message' : 'call_paper', self::time($message->sent_at), $who[$message->sender_user_id], $message->body_enc);
            }
        }
        $this->asGuest($part, $personId);

        $bundle->put($key, $part->toArray());
    }

    private function asGuest(SectionPart $part, string $personId): void
    {
        $login = DB::table('persons')->where('id', $personId)->value('user_id');
        if (! is_string($login)) {
            return;
        }
        // By their number also when they never took it: that is all the row knows of them.
        $asked = CallInvite::query()->where(static fn (Builder $any) => $any->where('invited_user_id', $login)
            ->orWhereRaw('invited_user_id IS NULL AND phone_hash = (SELECT u.phone_hash FROM users u WHERE u.id = ?)', [$login]))
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($asked as $one) {
            $part->line('call_invited', self::time($one->created_at), SectionPart::word('invite.'.$this->ended($one)));
        }
        // Asked for a recording of somebody they look after: their own words, and nothing of whose consult it was.
        $wishes = $this->wishes()->where('requested_by', $login)
            ->whereNotIn('recording_id', DB::table('recordings')->select('recordings.id')->join('consults', 'consults.id', '=', 'recordings.consult_id')->where('consults.person_id', $personId))->get();
        foreach ($wishes as $one) {
            $part->line('call_recording_asked', self::askedAt($one), SectionPart::word('call_recording.of_other'), self::words($one));
        }
        $moments = CallParticipant::query()->where('role', CallRole::Invitee->value)->whereNotNull('joined_at')
            ->where('user_id', $login)
            ->orderByDesc('joined_at')->orderByDesc('id')->get();
        foreach ($moments as $moment) {
            $part->line('call_guest', self::time($moment->joined_at));
        }
    }

    private function ended(CallInvite $invite): string
    {
        return match (true) {
            $invite->accepted_at !== null => 'accepted',
            $invite->revoked_at !== null => 'cancelled',
            $invite->expires_at->lessThanOrEqualTo($this->clock->now()) => 'expired',
            default => 'pending',
        };
    }

    /**
     * @param  array<int, string>  $userIds
     * @return array<string, string|array{word: string}>
     */
    private function who(string $personId, array $userIds): array
    {
        $userIds = array_values(array_unique($userIds));
        $own = $this->names->loginsOf([$personId])[$personId] ?? null;
        $doctorIds = DB::table('doctors')->whereIn('user_id', $userIds)->pluck('id', 'user_id')->all();
        $doctors = $this->with->doctors(array_values(array_map(strval(...), $doctorIds)));
        $known = array_values(array_intersect($userIds, $this->known->of($personId)));
        $names = $this->names->ofLogins($known);

        $who = [];
        foreach ($userIds as $id) {
            $doctor = $doctors[$doctorIds[$id] ?? ''] ?? null;
            $who[$id] = match (true) {
                $id === $own => SectionPart::word('me'),
                isset($doctorIds[$id]) => ($doctor['name'] ?? null) === null ? SectionPart::word('call_role.doctor') : trim("{$doctor['title']} {$doctor['name']}"),
                in_array($id, $known, true) => $names[$id] ?? SectionPart::word('booking_by.helper'),
                default => SectionPart::word('call_somebody'),
            };
        }

        return $who;
    }

    /** The table belongs to the Admin module: read as rows. */
    private function wishes(): QueryBuilder
    {
        return DB::table('recording_requests')->orderBy('created_at')->orderBy('id')->select(['recording_id', 'requested_by', 'reason_enc', 'created_at']);
    }

    private static function askedAt(stdClass $request): ?string
    {
        return self::time(CarbonImmutable::parse((string) $request->created_at));
    }

    /** Null when a deletion has taken the words (CallSection). */
    private static function words(stdClass $request): ?string
    {
        $words = Crypt::decryptString((string) $request->reason_enc);

        return $words === CallSection::ERASED ? null : $words;
    }

    /** @return list<array{word: string}|string|null> what there is, and until when we keep it; the film itself is never in the copy (decision 36) */
    private static function recorded(Recording $recording): array
    {
        $word = match (true) {
            $recording->deleted_at !== null => 'deleted',
            in_array($recording->status, ['ready', 'partial'], true) => $recording->mode,
            in_array($recording->status, ['not_recorded', 'failed'], true) => 'none',
            default => 'in_work',
        };

        return in_array($word, ['audio_video', 'audio_only'], true)
            ? [SectionPart::word("call_recording.{$word}"), SectionPart::word('call_recording.until'), DhakaTime::toDhaka($recording->retention_until)->format('Y-m-d')] : [SectionPart::word("call_recording.{$word}")];
    }

    /** @return array{word: string}|null */
    private function outcome(Consult $consult): ?array
    {
        return $consult->ended_at === null ? null : SectionPart::word('call_outcome.'.($consult->service_outcome ?? 'open'));
    }

    /** @return array{word: string}|null */
    private function closed(Consult $consult): ?array
    {
        $how = self::howClosed($consult);

        return $how === null ? null : SectionPart::word("call_closed.{$how}");
    }

    private static function howClosed(Consult $consult): ?string
    {
        return $consult->close_kind === null ? null : ($consult->close_kind === 'signed' ? 'with_prescription' : 'without_prescription');
    }

    /** @return array<string, mixed> */
    private function encounter(Consult $consult, ?string $doctor): array
    {
        return array_filter([
            'resourceType' => 'Encounter',
            'id' => $consult->id,
            'extension' => array_values(array_filter([
                ['url' => 'urn:dorodi:consult-status', 'valueString' => $consult->status],
                ['url' => 'urn:dorodi:call-outcome', 'valueString' => $consult->service_outcome],
                ['url' => 'urn:dorodi:consult-closed', 'valueString' => self::howClosed($consult)],
            ], static fn (array $one): bool => $one['valueString'] !== null)),
            'status' => self::FHIR[$consult->status] ?? 'unknown',
            'class' => ['system' => 'http://terminology.hl7.org/CodeSystem/v3-ActCode', 'code' => 'VR'],
            'subject' => ['reference' => "Patient/{$consult->person_id}"],
            'participant' => $doctor === null ? null : [['individual' => ['display' => $doctor]]],
            'appointment' => [['reference' => "Appointment/{$consult->booking_id}"]],
            'period' => array_filter(['start' => SectionPart::moment($consult->started_at), 'end' => SectionPart::moment($consult->ended_at)]),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    private function communication(CallMessage $message, string $personId): array
    {
        return array_filter([
            'resourceType' => 'Communication',
            'id' => $message->id,
            'status' => 'completed',
            'subject' => ['reference' => "Patient/{$personId}"],
            'encounter' => ['reference' => "Encounter/{$message->consult_id}"],
            'sent' => SectionPart::moment($message->sent_at),
            'payload' => $message->body_enc === null ? null : [['contentString' => $message->body_enc]],
        ], static fn (mixed $value): bool => $value !== null);
    }

    private static function time(?CarbonImmutable $at): ?string
    {
        return $at === null ? null : DhakaTime::toDhaka($at)->format('Y-m-d H:i');
    }
}
