<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Console;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\OpenForm;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Contracts\CallDoor;
use App\Modules\Booking\Contracts\ReviewDoor;
use App\Modules\Booking\Contracts\VisitBrief;
use App\Modules\Booking\Http\Support\DoctorBookingRows;
use App\Modules\Booking\Http\Support\ReferralPages;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use App\Modules\Booking\Support\HelperNames;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One own booking with what the patient wrote and said (plan-WP-12 decisions 6, 24 and 27). Every opening writes the access log
 * before the form is read. A colleague's booking, one that ended, and one that does not exist are the same 404.
 */
final class ShowDoctorBooking
{
    public const string VOICE_ROUTE = 'console.bookings.voice-notes.show';

    public function __construct(
        private readonly BookingPolicy $policy,
        private readonly DoctorBookingRows $rows,
        private readonly AccessLogger $access,
        private readonly FileStore $files,
        private readonly OpenForm $form,
        private readonly CallDoor $call,
        private readonly ReferralPages $referrals,
        private readonly ReviewDoor $review,
        private readonly HelperNames $helpers,
    ) {}

    /**
     * @return array<string, mixed> ConsoleBookingPage
     *
     * @throws NotFoundHttpException
     */
    public function handle(User $doctor, string $bookingId): array
    {
        $booking = Str::isUuid($bookingId) ? Booking::query()->find($bookingId) : null;
        if ($booking === null || ! $this->policy->readAsDoctor($doctor, $booking)->allowed()) {
            throw new NotFoundHttpException;
        }
        $this->access->log($booking->person_id, $booking, AccessBasis::Consult);
        $helper = $this->helpers->of([$booking])[$booking->id] ?? null;

        return [
            'booking' => $this->rows->of([$booking])[0],
            ...$this->form($booking),
            // Made here and not in the constructor: whatever is wrong with the AI, the doctor gets the form and the recording.
            'ai' => rescue(fn (): ?array => app(VisitBrief::class)->forDoctor($doctor, $booking->id)),
            'referral' => $this->referrals->reason($booking, (string) ApprovedDoctor::idOf($doctor)),
            'patientCanWrite' => $this->form->isOpen($booking),
            'listUrl' => '/console/bookings?day='.DhakaTime::date($booking->scheduled_start ?? $booking->created_at),
            'callUrl' => $this->call->forDoctor($doctor, $booking->id),
            'recordingUrl' => $this->call->recordingForDoctor($doctor, $booking->id),
            'note' => $this->review->forDoctor($doctor, $booking->id),
            ...($helper === null ? [] : ['helpedBy' => $helper]),
        ];
    }

    /**
     * What the patient wrote and said, for the history beside a consult (plan-WP-19 decision 7). Whoever asks has asked for the right to
     * this consult and has written the access log.
     *
     * @return array<string, mixed>
     */
    public function formOf(string $bookingId): array
    {
        return $this->form(Booking::query()->findOrFail($bookingId));
    }

    /** @return array<string, mixed> questions, answers and voice */
    private function form(Booking $booking): array
    {
        // Asked from the container: the class is final, and a test may put a stand-in there.
        $intake = app(ReadIntake::class)->handle($booking);

        return [
            // Without a form there is no question to show: the template of today was never answered.
            'questions' => $intake['version'] === null ? [] : $intake['questions'],
            'answers' => $intake['answers'],
            'voice' => $this->voice($intake['voice']),
        ];
    }

    /**
     * @param  array{id: string, fileId: string, seconds: int, recordedAt: string}|null  $voice
     * @return array{url: string|null, check?: string, seconds: int, recordedAt: string}|null VoiceNote; null when the file is gone
     */
    private function voice(?array $voice): ?array
    {
        $file = $voice === null ? null : StoredFile::query()->find($voice['fileId']);
        if ($voice === null || $file === null) {
            return null;
        }
        try {
            return [...$this->files->linkOrCheck($file, self::VOICE_ROUTE), 'seconds' => $voice['seconds'], 'recordedAt' => $voice['recordedAt']];
        } catch (FileUnavailable) {
            return null;
        }
    }
}
