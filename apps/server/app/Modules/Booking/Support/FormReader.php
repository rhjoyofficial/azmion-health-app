<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Audit\AuditContext;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who opens the form of a booking and hears its recording (plan-WP-12 decision 6), and the line in the access log for it: the
 * patient's side, or the doctor of the booking. Asked again at every read and at every play. Every no is the 404 of an unknown id;
 * only a caregiver with an older agreement, who sees the booking anyway, hears why (form_not_agreed).
 */
final class FormReader
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly AccessLogger $log,
        private readonly AuditContext $audit,
    ) {}

    /**
     * @throws NotFoundHttpException
     * @throws BookingProblem form_not_agreed (409)
     */
    public function open(User $viewer, string $bookingId, bool $isDoctor = false): Booking
    {
        if (! $isDoctor) {
            return $this->access->openAsFormSide($viewer, $bookingId);
        }
        $booking = Str::isUuid($bookingId) ? Booking::query()->find($bookingId) : null;

        return $booking !== null && Gate::forUser($viewer)->allows('readAsDoctor', $booking) ? $booking : throw new NotFoundHttpException;
    }

    /**
     * The recording of this booking and its file, while there is one.
     *
     * @return array{VoiceNote, StoredFile}
     *
     * @throws NotFoundHttpException
     */
    public function recording(Booking $booking, string $noteId): array
    {
        $note = Str::isUuid($noteId) ? VoiceNote::query()->whereKey($noteId)->where('booking_id', $booking->id)->first() : null;
        $file = $note === null ? null : StoredFile::query()->whereKey($note->file_id)->whereNull('deleted_at')->first();

        return $note !== null && $file !== null ? [$note, $file] : throw new NotFoundHttpException;
    }

    /** The person sees who opened their form or played their recording; their own reads are not listed. */
    public function wasRead(User $viewer, Booking $booking, Booking|VoiceNote $what, bool $isDoctor = false): void
    {
        if ($isDoctor) {
            // The website takes the role from the session. A token has none, and a line without a role is refused.
            if ($this->audit->actorRole() === null) {
                $this->audit->setActorRole('DOC');
            }
            $this->log->log($booking->person_id, $what, AccessBasis::Consult);

            return;
        }
        $basis = $this->access->side($viewer, $booking->person_id);
        if ($basis !== PersonBasis::Own) {
            $this->log->log($booking->person_id, $what, PersonAccess::accessBasis($basis));
        }
    }
}
