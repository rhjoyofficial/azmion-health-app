<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Console;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Booking\Actions\Console\ListDoctorBookings;
use App\Modules\Booking\Actions\Console\ShowDoctorBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Policies\BookingPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** WP-12a group D: the doctor's own bookings, in the states of decision 6 only. */
final class ConsultBookingController
{
    public function index(Request $request, ListDoctorBookings $list): Response
    {
        return Inertia::render('console/bookings/index', $list->handle(self::doctor($request), $request));
    }

    public function show(Request $request, string $booking, ShowDoctorBooking $show): Response
    {
        return Inertia::render('console/bookings/show', $show->handle(self::doctor($request), strtolower($booking)));
    }

    /** The recording, behind a signed link that lives a few minutes. The right is asked again at every play, and every play is logged. */
    public function voiceNote(Request $request, string $file, FileStore $files, BookingPolicy $policy, AccessLogger $access): StreamedResponse
    {
        $doctor = self::doctor($request);
        $stored = StoredFile::query()->find(strtolower($file));
        $note = $stored === null ? null : VoiceNote::query()->where('file_id', $stored->id)->first();
        $booking = $note === null ? null : Booking::query()->find($note->booking_id);
        if ($stored === null || $note === null || $booking === null) {
            throw new NotFoundHttpException;
        }
        try {
            return $files->serve($request, $stored, function () use ($policy, $access, $doctor, $booking, $note): bool {
                if (! $policy->readAsDoctor($doctor, $booking)->allowed()) {
                    return false;
                }
                $access->log($booking->person_id, $note, AccessBasis::Consult);

                return true;
            });
        } catch (InvalidSignatureException|AuthorizationException) {
            throw new NotFoundHttpException;
        }
    }

    private static function doctor(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
