<?php

declare(strict_types=1);

namespace App\Modules\AI\Work;

use App\Core\Settings\SettingsService;
use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Contracts\AiInputs;
use App\Modules\AI\Contracts\UnreadableAnswer;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\HelperTopic;
use App\Modules\AI\Support\Helper\HelperReplies;
use App\Modules\AI\Support\Helper\PublishedTopics;
use App\Modules\AI\Support\Helper\Refusal;
use App\Modules\AI\Support\Helper\RewordedText;
use App\Modules\AI\Support\Helper\Talks;
use App\Modules\Booking\Support\VisitFacts;
use Illuminate\Support\Facades\DB;

/**
 * Which of our approved texts fits (plan-WP-21 decision 7)? The AI gives back a code out of the lists it was given, and may say the text of
 * that topic in simpler words (point 19, `helper.rewording`, off by default): RewordedText lets them pass or not. A code that stands on no list is no answer: "we have no
 * approved text about this".
 */
final class TopicWork extends HelperWork
{
    public const string SWITCH = 'helper.general_info';

    /** As the contract ends them. */
    private const int MOST_TOPICS = 500;

    private const int MOST_PHRASES = 100;

    /** Characters of all texts together, so that the task stays far below what the service takes. Topics after it go without their text. */
    private const int MOST_TEXT = 200_000;

    public function __construct(Talks $talks, HelperReplies $replies, VisitFacts $people, private readonly PublishedTopics $topics, private readonly RewordedText $reworded,
        private readonly SettingsService $settings)
    {
        parent::__construct($talks, $replies, $people);
    }

    public function kind(): AiKind
    {
        return AiKind::PatientChatAnswer;
    }

    public function promptVersion(): string
    {
        return 'topic-2';
    }

    public function inputs(string $subjectId, AiAbout $about): AiInputs
    {
        $language = HelperReplies::language((string) $this->talkOf($subjectId)?->user_id);
        // Without the switch no text leaves, and the AI has nothing to say in other words.
        $left = $this->mayReword() ? self::MOST_TEXT : 0;

        return new AiInputs([...$this->asked($subjectId),
            'topics' => array_values($this->topics->all()->take(self::MOST_TOPICS)->map(static function (HelperTopic $topic) use ($language, &$left): array {
                $text = $topic->{"body_{$language}"};
                $left -= mb_strlen($text);

                return ['code' => $topic->code, 'title' => $topic->{"title_{$language}"}, 'phrases' => array_slice([...$topic->phrases_bn, ...$topic->phrases_en], 0, self::MOST_PHRASES),
                    'text' => $left < 0 ? '' : $text];
            })->all()),
            'specialities' => $this->doctorKinds($language),
        ], $language);
    }

    public function store(AiJob $job, AiAbout $about, array $result): void
    {
        $talk = $this->talkOf((string) $job->subject_id);
        $said = $result['text'] ?? null;
        unset($result['text']);
        $names = array_keys($result);
        sort($names);
        if ($talk === null || $names !== ['speciality', 'topic'] || array_filter($result, static fn (mixed $code): bool => $code !== null && ! is_string($code)) !== []) {
            throw new UnreadableAnswer('topic');
        }
        $topic = $result['topic'] === null ? null : $this->topics->byCode($result['topic']);
        $kindId = $topic !== null || $result['speciality'] === null || ! $this->mayFindDoctors() ? null
            : DB::table('specialities')->where('is_active', true)->where('slug', $result['speciality'])->value('id');
        match (true) {
            $topic !== null => $this->replies->topic($talk, $topic, $job->id, $this->mayReword() ? $this->reworded->passed($topic->{'body_'.HelperReplies::language($talk->user_id)}, $said) : null),
            $kindId !== null => $this->replies->doctorKind($talk, (string) $kindId, $job->id),
            default => $this->replies->refused($talk, Refusal::NoApprovedText, $job->id),
        };
    }

    /** @return list<array{code: string, name: string}> */
    private function doctorKinds(string $language): array
    {
        return $this->mayFindDoctors() ? array_values(DB::table('specialities')->where('is_active', true)->orderBy('sort')->orderBy('slug')->get(['slug', "name_{$language} as name"])
            ->map(static fn (object $kind): array => ['code' => (string) $kind->slug, 'name' => (string) $kind->name])->all()) : [];
    }

    /** Asked when the question leaves and again when the answer comes. */
    private function mayReword(): bool
    {
        return $this->settings->fresh('helper.rewording') === true;
    }

    private function mayFindDoctors(): bool
    {
        return $this->settings->fresh('helper.doctor_finder') === true;
    }
}
