<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Core\Files\FileStore;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Intake\SaveVoiceNote;
use App\Modules\Booking\Http\Support\IntakeAnswer;
use App\Modules\Booking\Http\Support\VoiceUpload;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\VoiceNote;
use App\Modules\Booking\Support\FormReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** WP-12a group C: the voice note of the app (decision 24). */
final class VoiceNotesController
{
    public function store(Request $request, string $booking, FormReader $reader, SaveVoiceNote $save): JsonResponse
    {
        $viewer = AccountPages::user($request);
        $open = $reader->open($viewer, $booking);

        return self::answer($open, $save->handle($viewer, $open->person_id, $open->id, VoiceUpload::of($request)), 201);
    }

    public function show(Request $request, string $booking, string $note, FormReader $reader): JsonResponse
    {
        $open = $reader->open(AccountPages::user($request), $booking, IntakeAnswer::isDoctor($request));

        return self::answer($open, $reader->recording($open, $note)[0]);
    }

    /** The sound itself: the token is the key, and the access is asked again at every play. */
    public function sound(Request $request, string $booking, string $note, FormReader $reader, FileStore $files): StreamedResponse
    {
        $viewer = AccountPages::user($request);
        $isDoctor = IntakeAnswer::isDoctor($request);
        $open = $reader->open($viewer, $booking, $isDoctor);
        [$recording, $file] = $reader->recording($open, $note);
        $chunks = $files->chunks($file);
        $reader->wasRead($viewer, $open, $recording, $isDoctor);

        return new StreamedResponse(function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private static function answer(Booking $booking, VoiceNote $note, int $status = 200): JsonResponse
    {
        return new JsonResponse(['data' => IntakeAnswer::voice($booking, [
            'id' => $note->id, 'fileId' => (string) $note->file_id, 'seconds' => $note->duration_s, 'recordedAt' => $note->created_at->toIso8601ZuluString(),
        ])], $status, ['Cache-Control' => 'no-store, private']);
    }
}
