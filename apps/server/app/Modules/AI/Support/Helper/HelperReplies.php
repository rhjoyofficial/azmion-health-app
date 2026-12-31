<?php

declare(strict_types=1);

namespace App\Modules\AI\Support\Helper;

use App\Modules\AI\Events\HelperTalkMoved;
use App\Modules\AI\Models\AiChatMessage;
use App\Modules\AI\Models\AiChatSession;
use App\Modules\AI\Models\HelperTopic;
use Illuminate\Support\Facades\DB;

/**
 * Everything the helper ever says (plan-WP-21 decisions 3, 7, 8 and 9). A sentence is either one of ours from `lang/json/helper_replies`
 * or an approved text of the medical lead: nothing here takes a sentence from an AI. The line keeps the words as they were shown, in the
 * language of the person, and names the text they came from. The caller holds the talk.
 */
final readonly class HelperReplies
{
    public function __construct(private Talks $talks) {}

    /** The language in which this person reads our site. */
    public static function language(string $userId): string
    {
        return DB::table('users')->where('id', $userId)->value('locale') === 'en' ? 'en' : 'bn';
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

    public function topic(AiChatSession $talk, HelperTopic $topic, ?string $jobId = null): AiChatMessage
    {
        return $this->keep($talk, $topic->{'body_'.self::language($talk->user_id)}, [
            'triage_class' => 'normal', 'capability' => 'health_info', 'source_type' => 'helper_topic', 'source_id' => $topic->id, 'ai_job_id' => $jobId,
        ]);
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

    /** Words::get in the language of the person: a worker of the queue has none of its own. @param  array<string, string>  $words */
    private static function words(string $language, string $key, array $words): string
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
