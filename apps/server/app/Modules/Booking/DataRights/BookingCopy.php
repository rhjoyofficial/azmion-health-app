<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Accounts\Support\Sections\KnownToday;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\AlertCallsMissed;
use App\Modules\Booking\Support\BookingRefunds;
use App\Modules\Booking\Support\DoctorOutOrder;
use App\Modules\Booking\Support\DoctorsMove;
use App\Modules\Booking\Support\ReferralStates;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Support\BookedWith;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bookings of one person in the copy of their data (plan-WP-12 decision 48): what the pages of the booking show them, the
 * newest first, then every danger check. A booking that is hidden from somebody is in it, because it is the person's own.
 *
 * Who did something stands there by name only while they manage or care for the person (KnownToday); a colleague of ours is "our
 * office". What the office typed when it cancelled stands on no page of the patient's side, so it is not in the copy either.
 *
 * Every question is asked once for all bookings, however many there are.
 *
 * @phpstan-import-type RefundLine from BookingRefunds
 *
 * @phpstan-type Recording array{fileId: string, name: string, mime: string, seconds: int, recordedAt: CarbonImmutable}
 */
final class BookingCopy
{
    /** Our states in the words of FHIR; our own word goes along as an extension. */
    private const array FHIR = [
        'pending_payment' => 'pending', 'expired' => 'cancelled', 'confirmed' => 'booked', 'rescheduled' => 'booked', 'in_queue' => 'waitlist',
        'assigned' => 'waitlist', 'in_call' => 'arrived', 'completed' => 'fulfilled', 'cancelled' => 'cancelled', 'no_show_patient' => 'noshow',
        'no_show_doctor' => 'cancelled',
    ];

    private const array ENDINGS = ['audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg'];

    public function __construct(
        private readonly KnownToday $known,
        private readonly PersonNames $names,
        private readonly BookedWith $with,
        private readonly BookingRefunds $refunds,
        private readonly Interventions $interventions,
        private readonly ConsultFacts $consults,
        private readonly ReferralStates $states,
    ) {}

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $locale = DB::table('persons')->where('id', $personId)->value('preferred_language') === 'en' ? 'en' : 'bn';
        $bookings = Booking::query()->where('person_id', $personId)->orderByDesc('created_at')->orderByDesc('id')->get();
        $ids = self::each($bookings, 'id');

        $doctors = $this->with->doctors(self::each($bookings, 'doctor_id'));
        $specialities = $this->with->specialities(self::each($bookings, 'speciality_id'), $locale);
        $ends = $this->with->ends(self::each($bookings, 'slot_id'));
        $moves = BookingMove::query()->whereIn('booking_id', $ids)->orderBy('moved_at')->orderBy('id')->get()->groupBy('booking_id');
        $acted = $this->interventions->allOf($ids);
        $forms = IntakeForm::query()->whereIn('booking_id', $ids)->get()->keyBy('booking_id');
        $templates = IntakeFormTemplate::query()->whereIn('id', self::each($forms, 'template_id'))->get()->keyBy('id');
        $recordings = $this->recordings($ids);
        $waits = QueueEntry::query()->whereIn('booking_id', $ids)->get()->keyBy('booking_id');
        $missed = NoShowRecord::query()->whereIn('booking_id', $ids)->orderBy('detected_at')->orderBy('id')->get()->groupBy('booking_id');
        $notHeld = AlertCallsMissed::among(array_values($bookings->all()));
        $refunds = $this->refunds->of(array_values($bookings->all()));
        $who = $this->who($personId, [...self::each($bookings, 'booked_by_user_id'), ...self::each($bookings, 'cancelled_by'), ...self::each($moves->flatten(1), 'moved_by')]);

        foreach ($bookings as $booking) {
            $doctor = $doctors[$booking->doctor_id] ?? ['name' => null, 'title' => null];
            $doctorName = $doctor['name'] === null ? null : trim("{$doctor['title']} {$doctor['name']}");
            $recording = $recordings[$booking->id] ?? null;
            $part->resource($this->appointment($booking, $doctorName, $specialities[$booking->speciality_id] ?? null, $ends[$booking->slot_id] ?? null, $recording, self::waited($waits->get($booking->id))));
            $part->line('booking', $booking->number, self::time($booking->scheduled_start), SectionPart::word("booking_mode.{$booking->mode}"), $doctorName, $specialities[$booking->speciality_id] ?? null,
                SectionPart::word("booking_label.{$booking->label}"), SectionPart::word(isset($notHeld[$booking->id]) ? 'booking_status.call_not_held' : "booking_status.{$booking->status}"), '৳'.$booking->fee_taka);
            $part->line('booking_made', self::time($booking->created_at), $who[$booking->booked_by_user_id]);
            foreach ($moves->get($booking->id) ?? [] as $move) {
                if ($move->cause === DoctorsMove::PASSED) {
                    continue; // The same time with another doctor: told below.
                }
                $part->line('booking_moved', self::time($move->from_start), SectionPart::word('booking_to'), self::time($move->to_start), $who[$move->moved_by],
                    in_array($move->cause, ['doctor_out', DoctorsMove::MOVED], true) ? SectionPart::word('booking_refund.doctor_unavailable') : null);
            }
            foreach ($acted[$booking->id] ?? [] as $act) {
                // What was done and when, never why: the reason is the doctor's own and may be an illness.
                $part->line('booking_doctor_out', self::time($act->createdAt), SectionPart::word("booking_doctor_out.{$act->action}"), $act->action === DoctorOutOrder::PASS ? SectionPart::word("booking_pass.{$act->decision}") : null);
            }
            $wait = $waits->get($booking->id);
            if ($wait !== null) {
                $waited = self::waited($wait);
                $part->line('booking_waited', self::time($wait->entered_at), ...($waited === null ? [SectionPart::word('booking_waiting')]
                    : [(string) intdiv($waited, 60), SectionPart::word('booking_minutes')]));
            }
            foreach ($missed->get($booking->id) ?? [] as $record) {
                // The words of the office about it are for the office; that it was changed is the person's to know.
                $part->line('booking_missed', self::time($record->detected_at), SectionPart::word("booking_status.no_show_{$record->party}"),
                    ...($record->overridden_at === null ? [] : [SectionPart::word('booking_missed_changed'), self::time($record->overridden_at)]));
            }
            if (isset($notHeld[$booking->id])) {
                $part->line('booking_alert_call', self::time($booking->cancelled_at), SectionPart::word('booking_alert_call'));
            } elseif ($booking->status === BookingStatus::Cancelled->value) {
                $part->line('booking_cancelled', self::time($booking->cancelled_at), $booking->cancelled_by === null ? SectionPart::word('booking_by.system') : $who[$booking->cancelled_by]);
            }
            if ($refunds[$booking->id] !== null) {
                $part->line('booking_refund', ...self::refund($refunds[$booking->id]));
            }
            $form = $forms->get($booking->id);
            if ($form !== null) {
                $this->form($part, $personId, $booking, $form, $templates->get($form->template_id), $locale);
            }
            if ($recording !== null) {
                // The sound itself comes in here with ONE line, once ExportBundle carries stored files (wp/18a-rights):
                //     $bundle->addFile($key, $recording['fileId'], $recording['name']);
                // The sentence `booking_recording_on_page` and this comment go then. See verify-WP-12.md, "Open before real patients".
                $part->line('booking_recording', self::time($recording['recordedAt']), (string) $recording['seconds'], SectionPart::word('booking_seconds'), SectionPart::word('booking_recording_on_page'));
            }
        }
        $this->referrals($part, $personId, $locale);
        $this->checks($part, $personId, $locale);

        $bundle->put($key, $part->toArray());
    }

    /**
     * The one place that names the recordings: which file, and what it is called in the copy (a number, never a name of somebody).
     *
     * @param  list<string>  $bookingIds
     * @return array<string, Recording> by booking
     */
    private function recordings(array $bookingIds): array
    {
        $notes = VoiceNote::query()->whereIn('booking_id', $bookingIds)->orderBy('created_at')->orderBy('id')->get();
        $mimes = StoredFile::query()->whereIn('id', self::each($notes, 'file_id'))->whereNull('deleted_at')->pluck('mime', 'id')->all();
        $recordings = [];
        foreach ($notes as $note) {
            $mime = $mimes[$note->file_id] ?? null;
            if ($mime !== null) {
                $name = 'recordings/'.(count($recordings) + 1).'.'.(self::ENDINGS[$mime] ?? 'bin');
                $recordings[$note->booking_id] = ['fileId' => $note->file_id, 'name' => $name, 'mime' => $mime, 'seconds' => $note->duration_s, 'recordedAt' => $note->created_at];
            }
        }

        return $recordings;
    }

    /**
     * @param  Recording|null  $recording
     * @return array<string, mixed>
     */
    private function appointment(Booking $booking, ?string $doctor, ?string $speciality, ?CarbonImmutable $end, ?array $recording, ?int $waited): array
    {
        $extensions = [['url' => 'urn:dorodi:booking-status', 'valueString' => $booking->status], ['url' => 'urn:dorodi:mode', 'valueString' => $booking->mode]];
        if ($waited !== null) {
            $extensions[] = ['url' => 'urn:dorodi:waited-seconds', 'valueInteger' => $waited];
        }
        if ($recording !== null) {
            $extensions[] = ['url' => 'urn:dorodi:recording', 'valueAttachment' => ['contentType' => $recording['mime'], 'creation' => SectionPart::moment($recording['recordedAt'])]];
            $extensions[] = ['url' => 'urn:dorodi:recording-seconds', 'valueInteger' => $recording['seconds']];
        }

        return array_filter([
            'resourceType' => 'Appointment',
            'id' => $booking->id,
            'extension' => $extensions,
            'identifier' => [['system' => 'urn:dorodi:booking', 'value' => $booking->number]],
            'status' => self::FHIR[$booking->status] ?? 'pending',
            'specialty' => $speciality === null ? null : [['text' => $speciality]],
            'start' => $end === null ? null : SectionPart::moment($booking->scheduled_start),
            'end' => $booking->scheduled_start === null ? null : SectionPart::moment($end),
            'created' => SectionPart::moment($booking->created_at),
            'participant' => [
                ['actor' => ['reference' => "Patient/{$booking->person_id}"], 'status' => 'accepted'],
                ...($doctor === null ? [] : [['actor' => ['display' => $doctor], 'status' => 'accepted']]),
            ],
        ], fn (mixed $value): bool => $value !== null);
    }

    /** The questions of the form as they were asked, with what was answered. */
    private function form(SectionPart $part, string $personId, Booking $booking, IntakeForm $form, ?IntakeFormTemplate $template, string $locale): void
    {
        $label = $locale === 'bn' ? 'labelBn' : 'labelEn';
        /** @var array<string, mixed> $written */
        $written = $form->answers_enc;
        $items = [];
        foreach (ReadIntake::questionsOf($template) as $question) {
            $answer = $written[$question['id']] ?? null;
            if (! is_string($answer) || $answer === '') {
                continue;
            }
            $answer = array_column($question['options'], $label, 'id')[$answer] ?? $answer;
            $items[] = ['linkId' => $question['id'], 'text' => $question[$label], 'answer' => [['valueString' => $answer]]];
            $part->line('booking_form', $question[$label], $answer);
        }
        $part->resource(self::answers($personId, $form->id, CarbonImmutable::parse($form->submitted_at), $items, ['url' => 'urn:dorodi:booking', 'valueString' => $booking->number]));
    }

    /** What a doctor asked for after a consult, with the reason: the page of the person shows it too (plan-WP-12 decision 43). */
    private function referrals(SectionPart $part, string $personId, string $locale): void
    {
        $referrals = array_values(Referral::query()->whereIn('from_consult_id', $this->consults->idsOf($personId))->orderByDesc('created_at')->orderByDesc('id')->get()->all());
        if ($referrals === []) {
            return;
        }
        $states = $this->states->ofMany($referrals);
        $all = new Collection($referrals);
        $doctors = $this->with->doctors(array_values(array_unique([...self::each($all, 'from_doctor_id'), ...self::each($all, 'to_doctor_id')])));
        $fields = $this->with->specialities(self::each($all, 'to_speciality_id'), $locale);
        $named = static fn (?string $id): ?string => ($doctors[$id]['name'] ?? null) === null ? null : trim("{$doctors[$id]['title']} {$doctors[$id]['name']}");
        foreach ($referrals as $one) {
            $state = $states[$one->id];
            $from = $named($one->from_doctor_id);
            $to = $one->to_doctor_id === null ? ($fields[$one->to_speciality_id] ?? null) : $named($one->to_doctor_id);
            $part->line('booking_referral', self::time($one->created_at), $from, SectionPart::word("booking_referral.{$one->kind}"), $to, $one->reason_enc,
                SectionPart::word("booking_referral_state.{$state->value}"), self::time($one->decided_at));
            $part->resource(array_filter([
                'resourceType' => 'ServiceRequest',
                'id' => $one->id,
                'extension' => [['url' => 'urn:dorodi:referral-kind', 'valueString' => $one->kind], ['url' => 'urn:dorodi:referral-state', 'valueString' => $state->value]],
                'status' => match ($state) {
                    ReferralState::Waiting => 'draft',
                    ReferralState::Agreed, ReferralState::Booked => 'active',
                    ReferralState::Declined, ReferralState::Expired => 'revoked',
                },
                'intent' => 'proposal',
                'subject' => ['reference' => "Patient/{$personId}"],
                'authoredOn' => SectionPart::moment($one->created_at),
                'requester' => $from === null ? null : ['display' => $from],
                'performer' => $one->to_doctor_id === null || $to === null ? null : [['display' => $to]],
                'performerType' => $one->to_doctor_id !== null || $to === null ? null : ['text' => $to],
                'reasonCode' => [['text' => $one->reason_enc]],
            ], fn (mixed $value): bool => $value !== null));
        }
    }

    private function checks(SectionPart $part, string $personId, string $locale): void
    {
        $checks = DangerSignCheck::query()->where('person_id', $personId)->orderByDesc('created_at')->orderByDesc('id')->get();
        $signs = DB::table('danger_signs')->whereIn('id', $checks->pluck('ticked_sign_ids')->flatten()->unique()->values()->all())->pluck($locale === 'bn' ? 'label_bn' : 'label_en', 'id')->all();
        foreach ($checks as $check) {
            $ticked = array_values(array_intersect_key($signs, array_flip($check->ticked_sign_ids)));
            $part->line('booking_danger', self::time($check->created_at), SectionPart::word("booking_danger.{$check->outcome}"), ...$ticked);
            $part->resource(self::answers($personId, $check->id, $check->created_at, [array_filter([
                'linkId' => 'danger-signs', 'text' => 'danger signs', 'answer' => array_map(fn (string $sign): array => ['valueString' => $sign], $ticked),
            ])], ['url' => 'urn:dorodi:danger-outcome', 'valueString' => $check->outcome]));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array{url: string, valueString: string}  $extension
     * @return array<string, mixed>
     */
    private static function answers(string $personId, string $id, CarbonImmutable $at, array $items, array $extension): array
    {
        return ['resourceType' => 'QuestionnaireResponse', 'id' => $id, 'extension' => [$extension], 'status' => 'completed',
            'subject' => ['reference' => "Patient/{$personId}"], 'authored' => SectionPart::moment($at), ...($items === [] ? [] : ['item' => $items])];
    }

    /**
     * How the copy names these logins.
     *
     * @param  list<string>  $userIds
     * @return array<string, string|array{word: string}> by login
     */
    private function who(string $personId, array $userIds): array
    {
        $userIds = array_values(array_unique($userIds));
        $own = $this->names->loginsOf([$personId])[$personId] ?? null;
        $kinds = User::query()->whereIn('id', $userIds)->whereIn('account_kind', ['staff', 'doctor'])->pluck('account_kind', 'id')->all();
        $known = array_values(array_intersect($userIds, $this->known->of($personId)));
        $names = $this->names->ofLogins($known);

        $who = [];
        foreach ($userIds as $id) {
            $who[$id] = match (true) {
                $id === $own => SectionPart::word('me'),
                isset($kinds[$id]) => SectionPart::word($kinds[$id] === 'staff' ? 'booking_by.office' : 'booking_by.doctor'),
                in_array($id, $known, true) => $names[$id] ?? SectionPart::word('booking_by.helper'),
                default => SectionPart::word('former_member'),
            };
        }

        return $who;
    }

    /**
     * The sum as the pages say it, and none while it is not sure.
     *
     * @param  RefundLine  $refund
     * @return list<string|array{word: string}|null>
     */
    private static function refund(array $refund): array
    {
        ['taka' => $taka, 'walletTaka' => $wallet, 'nettedTaka' => $netted] = $refund;

        return [
            $taka === null ? null : "৳{$taka}",
            SectionPart::word("booking_refund_state.{$refund['state']}"),
            $refund['reason'] === null ? null : SectionPart::word("booking_refund.{$refund['reason']}"),
            $wallet > 0 ? SectionPart::word('booking_refund_to.wallet') : null,
            $wallet > 0 && $wallet !== $taka ? "৳{$wallet}" : null,
            ...($netted > 0 ? [SectionPart::word('booking_refund_netted'), "৳{$netted}"] : []),
        ];
    }

    /** @return string|null day and time by the clock of Bangladesh, as the pages show it */
    /** Seconds in the line, until a doctor took them or they left it; null while they still wait. */
    private static function waited(?QueueEntry $wait): ?int
    {
        $until = $wait === null ? null : $wait->assigned_at ?? $wait->ended_at;

        return $wait === null || $until === null ? null : max(0, $until->getTimestamp() - $wait->entered_at->getTimestamp());
    }

    private static function time(?CarbonImmutable $at): ?string
    {
        return $at === null ? null : DhakaTime::toDhaka($at)->format('Y-m-d H:i');
    }

    /**
     * @param  Collection<array-key, covariant \Illuminate\Database\Eloquent\Model>  $rows
     * @return list<string> what stands in this column, each once
     */
    private static function each(Collection $rows, string $column): array
    {
        return array_values($rows->pluck($column)->filter()->unique()->all());
    }
}
