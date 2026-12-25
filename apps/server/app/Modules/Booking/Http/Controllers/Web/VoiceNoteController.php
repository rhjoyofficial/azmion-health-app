<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Files\FileStore;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Intake\RemoveVoiceNote;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Http\Support\VoiceUpload;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\FormReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** WP-12a group C: the voice note (decision 24). show() is a signed link; it asks for the access again. */
final class VoiceNoteController
{
    public function store(Request $request, string $person, string $booking, SaveVoiceNote $save): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $save->handle(AccountPages::user($request), $personId, $booking, VoiceUpload::of($request));

        return self::back($personId, $booking);
    }

    public function destroy(Request $request, string $person, string $booking, RemoveVoiceNote $remove): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $remove->handle(AccountPages::user($request), $personId, $booking);

        return self::back($personId, $booking);
    }

    public function show(Request $request, string $file, FormReader $reader, FileStore $files): StreamedResponse
    {
        $viewer = AccountPages::user($request);
        // The link names the file; whose booking it is stands behind it.
        $note = VoiceNote::query()->where('file_id', strtolower($file))->first() ?? throw new NotFoundHttpException;
        $booking = $reader->open($viewer, $note->booking_id);
        [$recording, $stored] = $reader->recording($booking, $note->id);

        return $files->serve($request, $stored, function () use ($reader, $viewer, $booking, $recording): bool {
            $reader->wasRead($viewer, $booking, $recording);

            return true;
        });
    }

    private static function back(string $personId, string $bookingId): RedirectResponse
    {
        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $bookingId], 303);
    }
}
