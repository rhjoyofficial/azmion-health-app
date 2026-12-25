<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Models\IntakeFormTemplate;
use App\Modules\Booking\Models\VoiceNote;

/**
 * The form and the recording of a booking, for whoever may read them. It asks nobody: the caller has asked
 * BookingAccess::formSide() or BookingAccess::doctorMayRead(), and writes the access log.
 *
 * @phpstan-type Question array{id: string, type: string, labelBn: string, labelEn: string, required: bool, options: list<array{id: string, labelBn: string, labelEn: string}>}
 * @phpstan-type Intake array{questions: list<Question>, answers: list<array{question: string, answer: string}>, version: string|null, voice: array{id: string, fileId: string, seconds: int, recordedAt: string}|null}
 */
final class ReadIntake
{
    /** @return Intake questions of the template the form was begun with, or of the published one; no answers before the first save */
    public function handle(Booking $booking): array
    {
        $form = IntakeForm::query()->where('booking_id', $booking->id)->first();
        $questions = self::questionsOf($this->templateFor($booking, $form));
        /** @var array<string, mixed> $written */
        $written = $form->answers_enc ?? [];

        $answers = [];
        foreach ($questions as $question) {
            $answer = $written[$question['id']] ?? null;
            if (is_string($answer) && $answer !== '') {
                $answers[] = ['question' => $question['id'], 'answer' => $answer];
            }
        }

        return [
            'questions' => $questions,
            'answers' => $answers,
            'version' => $form === null ? null : ETag::forModel($form),
            'voice' => $this->voiceOf($booking),
        ];
    }

    /** A form keeps the questions it was begun with. A new one takes those of the speciality, else those for every speciality. */
    public function templateFor(Booking $booking, ?IntakeForm $form): ?IntakeFormTemplate
    {
        if ($form !== null) {
            return IntakeFormTemplate::query()->findOrFail($form->template_id);
        }

        return IntakeFormTemplate::query()->where('status', 'published')
            ->where(fn ($either) => $either->where('speciality_id', $booking->speciality_id)->orWhereNull('speciality_id'))
            ->orderByRaw('speciality_id IS NULL')->first();
    }

    /** @return list<Question> */
    public static function questionsOf(?IntakeFormTemplate $template): array
    {
        /** @var list<array{id: string, type: string, label_bn: string, label_en: string, required?: bool, options?: list<array{id: string, label_bn: string, label_en: string}|string>}> $stored */
        $stored = $template->questions ?? [];

        return array_map(fn (array $one): array => [
            'id' => $one['id'],
            'type' => $one['type'],
            'labelBn' => $one['label_bn'],
            'labelEn' => $one['label_en'],
            'required' => $one['required'] ?? false,
            // A choice may be stored as its id alone: then the id is its label.
            'options' => array_map(fn (array|string $option): array => is_string($option)
                ? ['id' => $option, 'labelBn' => $option, 'labelEn' => $option]
                : ['id' => $option['id'], 'labelBn' => $option['label_bn'], 'labelEn' => $option['label_en']], $one['options'] ?? []),
        ], $stored);
    }

    /** @return array{id: string, fileId: string, seconds: int, recordedAt: string}|null */
    private function voiceOf(Booking $booking): ?array
    {
        $note = VoiceNote::query()->where('booking_id', $booking->id)->first();
        if ($note === null || ! StoredFile::query()->whereKey($note->file_id)->whereNull('deleted_at')->exists()) {
            return null;
        }

        return ['id' => $note->id, 'fileId' => $note->file_id, 'seconds' => $note->duration_s, 'recordedAt' => $note->created_at->toIso8601ZuluString()];
    }
}
