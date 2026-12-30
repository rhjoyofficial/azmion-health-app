<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Events\VisitWordsChanged;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\IntakeForm;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Normalizer;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Saves the form before a consult as a whole (plan-WP-12 decision 27). The questions of the template are the only ones that can
 * be answered, so nothing else is ever stored. Of two tabs that save at once the second is told; the same words sent twice are
 * no news. A refusal names the question and never repeats what was typed; the audit row says that it was saved, not what.
 *
 * @phpstan-import-type Question from ReadIntake
 */
final class SaveIntake
{
    private const int SHORTEST = 3;

    private const int LONGEST = 2000;

    private const int LONGEST_LINE = 200;

    public function __construct(
        private readonly OpenForm $open,
        private readonly ReadIntake $read,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<array-key, mixed>  $answers  by the id of the question, as they came
     * @param  string|null  $version  the one the page showed; null before the first save
     *
     * @throws BookingProblem intake_closed, form_not_agreed (409)
     * @throws StaleWrite somebody saved in between
     * @throws ValidationException `answers.<question>`, or `answers` for what is no question of this form
     * @throws NotFoundHttpException this login does not act for the person, or the booking is not theirs
     */
    public function handle(User $writer, string $personId, string $bookingId, array $answers, ?string $version): Booking
    {
        return DB::transaction(function () use ($writer, $personId, $bookingId, $answers, $version): Booking {
            $booking = $this->open->hold($writer, $personId, $bookingId);
            $form = IntakeForm::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
            $template = $this->read->templateFor($booking, $form);
            $clean = $this->clean(ReadIntake::questionsOf($template), $answers);
            /** @var array<string, mixed>|null $written */
            $written = $form?->answers_enc;
            if ($template === null || $written === $clean) {
                return $booking;
            }

            if ($form === null) {
                if ($version !== null) {
                    throw new StaleWrite;
                }
                $form = new IntakeForm(['booking_id' => $booking->id, 'template_id' => $template->id]);
            } else {
                ETag::check('intake_forms', $form->id, $version);
            }
            $form->fill(['answers_enc' => $clean, 'submitted_by' => $writer->id, 'submitted_at' => $this->clock->now()])->save();
            ETag::touch('intake_forms', $form->id);
            DB::afterCommit(static fn () => VisitWordsChanged::dispatch($booking->id));
            $this->audit->audit('intake.saved', $form, after: ['submitted_by' => $writer->id, 'template_id' => $template->id]);

            return $booking;
        }, 3);
    }

    /**
     * The answers in the order of the questions, without the empty ones.
     *
     * @param  list<Question>  $questions
     * @param  array<array-key, mixed>  $answers
     * @return array<string, string>
     */
    private function clean(array $questions, array $answers): array
    {
        $wrong = array_diff_key($answers, array_column($questions, 'id', 'id')) === [] ? [] : ['answers' => self::words('unknown')];
        $clean = [];
        foreach ($questions as $question) {
            $answer = $answers[$question['id']] ?? null;
            $text = is_string($answer) ? self::text($answer) : '';
            $problem = $answer !== null && ! is_string($answer) ? self::words('unknown') : self::problemOf($question, $text);
            if ($problem !== null) {
                $wrong["answers.{$question['id']}"] = $problem;
            } elseif ($text !== '') {
                $clean[$question['id']] = $text;
            }
        }

        return $wrong === [] ? $clean : throw ValidationException::withMessages($wrong);
    }

    /** @param  Question  $question */
    private static function problemOf(array $question, string $text): ?string
    {
        if ($text === '') {
            return $question['required'] ? self::words('required') : null;
        }
        if ($question['type'] === 'choice') {
            return in_array($text, array_column($question['options'], 'id'), true) ? null : self::words('choice');
        }
        $longest = $question['type'] === 'text' ? self::LONGEST_LINE : self::LONGEST;

        return match (true) {
            mb_strlen($text) > $longest => self::words('long', ['max' => $longest]),
            // Only where something must be said: "না" is a whole answer to "which medicines do you take".
            $question['required'] && mb_strlen($text) < self::SHORTEST => self::words('short'),
            default => null,
        };
    }

    /** One spelling, plain line ends, no control characters. */
    private static function text(string $typed): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($typed, 'UTF-8'));
        $text = trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text));

        return Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
    }

    /** @param  array<string, int>  $values */
    private static function words(string $which, array $values = []): string
    {
        return Words::get("booking_steps.error.{$which}", $values);
    }
}
