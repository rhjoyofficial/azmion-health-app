<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditLogger;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Policies\BookingPolicy;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The form and the voice note of a patient for somebody who does not treat them (plan-WP-19 decision 20, plan-WP-12 decision 6): the
 * supervisor of the running shift for a patient of that shift, the medical lead for any booking, neither for their own side. A written
 * reason comes first; it and the reading are written down before a word is given out. Nothing else of the record.
 */
final class ReadFormWithReason
{
    public const int REASON_MIN = 20;

    public const int REASON_MAX = 500;

    public function __construct(
        private readonly BookingPolicy $policy,
        private readonly ReadIntake $read,
        private readonly AccessLogger $access,
        private readonly AuditLogger $audit,
        private readonly AuditContext $context,
    ) {}

    /**
     * @return array{booking: Booking, questions: list<array<string, mixed>>, answers: list<array{question: string, answer: string}>, voice: array{file: StoredFile, seconds: int, recordedAt: string}|null}
     *
     * @throws NotFoundHttpException every no
     */
    public function handle(User $by, string $bookingId, string $reason, bool $isLead): array
    {
        $booking = $this->booking($by, $bookingId, $isLead);

        return DB::transaction(function () use ($booking, $reason): array {
            $this->access->log($booking->person_id, $booking, AccessBasis::StaffPermission);
            $this->audit->audit('booking.form_read', $booking, after: ['number' => $booking->number], reason: $reason);
            $form = $this->read->handle($booking);
            $voice = $form['voice'];

            return [
                'booking' => $booking,
                'questions' => $form['questions'],
                'answers' => $form['answers'],
                'voice' => $voice === null ? null : ['file' => StoredFile::query()->findOrFail($voice['fileId']), 'seconds' => $voice['seconds'], 'recordedAt' => $voice['recordedAt']],
            ];
        });
    }

    /**
     * The recording behind a link that handle() gave: the right is asked again, and every play is written down.
     *
     * @return array{StoredFile, Closure(): bool}
     */
    public function recording(User $by, string $fileId, bool $isLead): array
    {
        $note = VoiceNote::query()->where('file_id', strtolower($fileId))->first() ?? throw new NotFoundHttpException;
        $this->booking($by, $note->booking_id, $isLead);
        $file = StoredFile::query()->whereKey($note->file_id)->whereNull('deleted_at')->first() ?? throw new NotFoundHttpException;

        return [$file, function () use ($by, $note, $isLead): bool {
            $booking = $this->booking($by, $note->booking_id, $isLead);
            $this->access->log($booking->person_id, $note, AccessBasis::StaffPermission);

            return true;
        }];
    }

    /** @return array{url: string, reasonMin: int, reasonMax: int}|null where a page may lead the medical lead; the door asks everything again */
    public function doorForLead(User $by, string $bookingId): ?array
    {
        $booking = Booking::query()->find($bookingId);

        return $booking !== null && $this->policy->readFormAsLead($by, $booking)->allowed()
            ? ['url' => PublicUrl::to("/admin/bookings/{$booking->id}/form"), 'reasonMin' => self::REASON_MIN, 'reasonMax' => self::REASON_MAX] : null;
    }

    private function booking(User $by, string $bookingId, bool $isLead): Booking
    {
        $booking = Str::isUuid($bookingId) ? Booking::query()->find(strtolower($bookingId)) : null;
        if ($booking === null || ! ($isLead ? $this->policy->readFormAsLead($by, $booking) : $this->policy->readFormOfShift($by, $booking))->allowed()) {
            throw new NotFoundHttpException;
        }
        $this->context->setActorRole($isLead ? 'ML' : 'SUP');

        return $booking;
    }
}
