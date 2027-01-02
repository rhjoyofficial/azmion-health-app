<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Booking\Actions\Intake\OpenForm;
use App\Modules\Booking\Actions\Intake\ReadIntake;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\FormReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The form and the recording in the shape of the API (openapi: Intake, VoiceNote). The token says whose rule is asked: that of the
 * doctor app the doctor's, every other one the patient's side.
 */
final class IntakeAnswer
{
    /** The version of a form that was never saved. */
    public const string NEVER_SAVED = 'W/"0"';

    public function __construct(
        private readonly ReadIntake $read,
        private readonly OpenForm $open,
        private readonly FormReader $reader,
    ) {}

    public static function isDoctor(Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->can('app:doctor');
    }

    /** What the client sent, as SaveIntake takes it: null for the form that was never saved. */
    public static function version(Request $request): ?string
    {
        $sent = ETag::sent($request);

        return in_array($sent, [self::NEVER_SAVED, '"0"', '0'], true) ? null : $sent;
    }

    public function form(User $viewer, Booking $booking, bool $isDoctor): JsonResponse
    {
        $intake = $this->read->handle($booking);
        if ($intake['answers'] !== []) {
            $this->reader->wasRead($viewer, $booking, $booking, $isDoctor);
        }

        return new JsonResponse(['data' => [
            'questions' => array_map(fn (array $one): array => [
                'id' => $one['id'], 'type' => $one['type'], 'label_bn' => $one['labelBn'], 'label_en' => $one['labelEn'], 'required' => $one['required'],
                'options' => array_map(fn (array $option): array => ['id' => $option['id'], 'label_bn' => $option['labelBn'], 'label_en' => $option['labelEn']], $one['options']),
            ], $intake['questions']),
            'answers' => $intake['answers'],
            'editable' => ! $isDoctor && $this->open->isOpen($booking),
            'voice_note' => $intake['voice'] === null ? null : self::voice($booking, $intake['voice']),
        ]], headers: ['ETag' => $intake['version'] ?? self::NEVER_SAVED, 'Cache-Control' => 'no-store, private']);
    }

    /**
     * @param  array{id: string, fileId: string, seconds: int, recordedAt: string}  $note
     * @return array{id: string, url: string, seconds: int, recorded_at: string, check?: string} with `check` the address answers 409
     */
    public static function voice(Booking $booking, array $note): array
    {
        $check = app(FileStore::class)->stateOf(StoredFile::query()->findOrFail($note['fileId']))->word();

        return [
            'id' => $note['id'],
            'url' => "/api/v1/bookings/{$booking->id}/voice-notes/{$note['id']}/sound",
            'seconds' => $note['seconds'],
            'recorded_at' => $note['recordedAt'],
            ...($check === null ? [] : ['check' => $check]),
        ];
    }
}
