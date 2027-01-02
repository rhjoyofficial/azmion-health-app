<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Modules\AI\Events\HelperTalkMoved;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\HelperTopic;
use App\Modules\AI\Models\MedicineExplanation;
use Illuminate\Support\Facades\DB;

/**
 * Everything the helper ever says (plan-WP-21 decisions 3, 7, 8 and 9). A sentence is either one of ours from `lang/json/helper_replies`
 * or an approved text of the medical lead: nothing here takes a sentence from an AI. The line keeps the words as they were shown, in the
 * language of the person, and names the text they came from. The caller holds the talk.
 */
final readonly class HelperReplies
{
    public const string MEDICINE = 'medicine_explain';

    public const string VALUE = 'report_readback';

    public function __construct(private Talks $talks) {}

    /** The language in which this person reads our site. */
    public static function language(string $userId): string
    {
        return DB::table('users')->where('id', $userId)->value('locale') === 'en' ? 'en' : 'bn';
    }

    /** What is stored for a medicine, and all that stays of it for a reader who may not see the prescription any more. */
    public static function aMedicine(string $userId): string
    {
        return self::words(self::language($userId), 'helper_replies.a_medicine', []);
    }

    /** The same for a value of a report. */
    public static function aValue(string $userId): string
    {
        return self::words(self::language($userId), 'helper_replies.a_value', []);
    }

    public static function whichMedicineWords(string $userId): string
    {
        return self::words(self::language($userId), 'helper_replies.which_medicine', []);
    }

    public function danger(AiChatSession $talk, ?string $checkId, ?string $jobId = null): AiChatMessage
    {
        return $this->say($talk, 'danger', ['triage_class' => Talks::DANGER, 'danger_check_id' => $checkId, 'ai_job_id' => $jobId]);
    }

    /** "A doctor should look at this": also every time the AI gives no answer. */
    public function beyondNormal(AiChatSession $talk, ?string $jobId = null): AiChatMessage
    {
        return $this->say($talk, 'beyond_normal', ['triage_class' => 'beyond_normal', 'ai_job_id' => $jobId]);
    }

    public function refused(AiChatSession $talk, Refusal $why, ?string $jobId = null): AiChatMessage
    {
        return $this->say($talk, $why->value, ['triage_class' => 'normal', 'refused' => true, 'refusal_reason' => $why->value, 'ai_job_id' => $jobId]);
    }

    /** @param  string|null  $inSimplerWords  only words that RewordedText let pass */
    public function topic(AiChatSession $talk, HelperTopic $topic, ?string $jobId = null, ?string $inSimplerWords = null): AiChatMessage
    {
        return $this->keep($talk, $inSimplerWords ?? $topic->{'body_'.self::language($talk->user_id)}, [
            'triage_class' => 'normal', 'capability' => 'health_info', 'source_type' => 'helper_topic', 'source_id' => $topic->id, 'ai_job_id' => $jobId,
        ]);
    }

    /**
     * One line for each content. The line says neutral words and what it points at: name and text are read when it is shown (MedicineLines).
     *
     * @param  list<MedicineExplanation>  $texts
     */
    public function medicine(AiChatSession $talk, array $texts, string $itemId): void
    {
        foreach ($texts as $text) {
            $this->say($talk, 'a_medicine', ['triage_class' => 'normal', 'capability' => self::MEDICINE, 'source_type' => 'medicine_explanation', 'source_id' => $text->id,
                'prescription_item_id' => $itemId]);
        }
    }

    /** A medicine of the person without an approved text for all of its contents. */
    public function medicineWithoutText(AiChatSession $talk): AiChatMessage
    {
        return $this->say($talk, 'medicine_without_text', ['triage_class' => 'normal', 'capability' => self::MEDICINE, 'refused' => true, 'refusal_reason' => Refusal::NoApprovedText->value]);
    }

    /** "Press your medicine": the page shows them as buttons. Which one was named is kept beside the words, not in them. */
    public function whichMedicine(AiChatSession $talk, string $jobId, string $itemId): AiChatMessage
    {
        return $this->say($talk, 'a_medicine', ['triage_class' => 'normal', 'capability' => self::MEDICINE, 'ai_job_id' => $jobId, 'prescription_item_id' => $itemId]);
    }

    /** A value of an own report. The line points at it and says neutral words: the number is read when it is shown (ReportValues). */
    public function value(AiChatSession $talk, string $valueId): AiChatMessage
    {
        return $this->say($talk, 'a_value', ['triage_class' => 'normal', 'capability' => self::VALUE, 'source_type' => ReportValues::SOURCE, 'source_id' => $valueId]);
    }

    /** What is stored stays true whatever becomes of a fee; the talk shows what is true now (sentWords). */
    public function sent(AiChatSession $talk, string $chatId, bool $hasFee): AiChatMessage
    {
        return $this->say($talk, $hasFee ? 'sent_with_fee' : 'sent', ['triage_class' => null, 'doctor_chat_id' => $chatId]);
    }

    /** "It went to the doctors on duty", or that it did not, or not yet. @param  string  $state  a word of ChatState */
    public static function sentWords(string $userId, string $state): string
    {
        return self::words(self::language($userId), 'helper_replies.'.match ($state) {
            'unpaid' => 'not_paid_yet',
            'unpaid_ended' => 'not_paid',
            default => 'sent',
        }, []);
    }

    /** Which kind of doctor, never which doctor. */
    public function doctorKind(AiChatSession $talk, string $specialityId, string $jobId): AiChatMessage
    {
        $names = DB::table('specialities')->where('id', $specialityId)->first(['name_bn', 'name_en']);

        return $this->say($talk, 'doctor_kind', ['triage_class' => 'normal', 'capability' => 'doctor_finder', 'source_type' => 'speciality', 'source_id' => $specialityId, 'ai_job_id' => $jobId],
            ['kind' => (string) $names?->{'name_'.self::language($talk->user_id)}]);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $words
     */
    private function say(AiChatSession $talk, string $what, array $values, array $words = []): AiChatMessage
    {
        return $this->keep($talk, self::words(self::language($talk->user_id), "helper_replies.{$what}", $words), $values);
    }

    /**
     * Words::get in the language of the person: a worker of the queue has none of its own.
     *
     * @param  array<string, string>  $words
     */
    public static function words(string $language, string $key, array $words): string
    {
        $text = __($key, [], $language);

        return strtr(is_string($text) ? $text : $key, array_combine(array_map(static fn (string $name): string => "{{$name}}", array_keys($words)), array_values($words)));
    }

    /** @param  array<string, mixed>  $values */
    private function keep(AiChatSession $talk, string $text, array $values): AiChatMessage
    {
        $line = $this->talks->write($talk, ['role' => 'assistant', 'body_enc' => $text, ...$values]);
        HelperTalkMoved::dispatch($talk->id);

        return $line;
    }
}
