<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers;

use App\Core\Files\FileStore;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\ReadFormWithReason;
use App\Modules\Booking\Models\QueueEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The form of a patient for the supervisor of the shift (console) and the medical lead (admin). The reason comes in the body and not in
 * the address: there it would stand in the log of every web server on the way.
 */
final class FormWithReasonController
{
    public function __construct(private readonly ReadFormWithReason $read) {}

    /** The board names a place in the line, never the booking (plan-WP-12 decision 41). */
    public function ofLine(Request $request, string $entry, FileStore $files): JsonResponse
    {
        return $this->show($request, QueueEntry::query()->find(strtolower($entry))->booking_id ?? throw new NotFoundHttpException, $files);
    }

    public function show(Request $request, string $booking, FileStore $files): JsonResponse
    {
        $asked = $request->validate(['reason' => ['bail', 'required', 'string', 'min:'.ReadFormWithReason::REASON_MIN, 'max:'.ReadFormWithReason::REASON_MAX]]);
        $form = $this->read->handle(self::user($request), $booking, $asked['reason'], self::isLead($request));
        $voice = $form['voice'];

        return new JsonResponse([
            'questions' => $form['questions'],
            'answers' => $form['answers'],
            'voice' => $voice === null ? null : [
                ...$files->linkOrCheck($voice['file'], self::isLead($request) ? 'admin.booking-forms.voice-note' : 'console.duty.forms.voice-note'),
                'seconds' => $voice['seconds'],
                'recordedAt' => $voice['recordedAt'],
            ],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function voiceNote(Request $request, string $file, FileStore $files): StreamedResponse
    {
        [$stored, $mayHear] = $this->read->recording(self::user($request), $file, self::isLead($request));

        return $files->serve($request, $stored, $mayHear);
    }

    private static function isLead(Request $request): bool
    {
        return $request->routeIs('admin.*');
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
