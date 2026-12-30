<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Contracts\AiAbout;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Work\VoiceNoteWork;
use App\Modules\Booking\Support\VisitFacts;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Support\Facades\DB;

/**
 * Reads for the AI what the doctor of a visit may read now, and nothing else (plan-WP-20 decision 12). A second doctor gets nothing the
 * first one saw. What the patient's papers say comes in here with WP-19 (ReadPatientHistory).
 *
 * @phpstan-type Source array{type: string, id: string, key: string|null, label: string, text: string, raw: string}
 */
final class VisitReader
{
    private const int LONGEST_LABEL = 300;

    private const int LONGEST_TEXT = 4000;

    private const int MOST_SOURCES = 60;

    public function __construct(
        private readonly VisitFacts $visits,
        private readonly ConsultFacts $consults,
        private readonly MayListen $listen,
        private readonly MayAnswer $answer,
    ) {}

    public function about(string $bookingId): ?AiAbout
    {
        $visit = $this->visits->visit($bookingId);
        $consult = $visit === null ? null : $this->consults->of($bookingId);

        return $visit === null || $consult === null ? null : new AiAbout($visit['personId'], $consult['id'], $visit['doctorId'], $visit['specialityId']);
    }

    /** @return array{age_band: string, sex: string} */
    public function person(string $bookingId): array
    {
        $visit = $this->visits->visit($bookingId);

        return $visit === null ? ['age_band' => 'unknown', 'sex' => 'unknown'] : $this->visits->person($visit['personId'], $visit['startsAt']);
    }

    /** The doctor reads it, so it is written in the language of their pages. @return 'bn'|'en' */
    public function language(AiAbout $about): string
    {
        $locale = DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('d.id', $about->doctorId)->value('u.locale');

        return $locale === 'en' ? 'en' : 'bn';
    }

    /**
     * Every question of the form, also those left open, and what the summary of the recording says while it may be used. An empty list:
     * there is nothing to sum up.
     *
     * @return list<Source>
     */
    public function sources(string $bookingId, AiAbout $about, string $language): array
    {
        $sources = [];
        $form = $this->visits->form($bookingId);
        foreach ($form['questions'] ?? [] as $question) {
            $answer = $raw = $form['answers'][$question['id']] ?? '';
            foreach ($question['options'] as $option) {
                $answer = $option['id'] === $answer ? $option[$language === 'bn' ? 'labelBn' : 'labelEn'] : $answer;
            }
            $sources[] = self::source('form_field', (string) ($form['formId'] ?? ''), $question['id'], $question[$language === 'bn' ? 'labelBn' : 'labelEn'], $answer, $raw);
        }
        $voice = $this->visits->voice($bookingId);
        $said = $voice === null || ! $this->maySumUp($about) ? '' : implode("\n", array_column($this->summary((string) $about->consultId, $voice['id']), 'text'));
        if ($voice !== null && $said !== '') {
            $sources[] = self::source('voice_note', $voice['id'], null, $language === 'bn' ? 'রেকর্ডিং' : 'Recording', $said, $said);
        }
        $sources = array_slice($sources, -self::MOST_SOURCES);

        return array_filter($sources, static fn (array $source): bool => $source['text'] !== '') === [] ? [] : $sources;
    }

    /** What a recording says has a switch and a stop of its own: closed, it is neither shown nor given to a brief. */
    public function maySumUp(AiAbout $about): bool
    {
        return $this->listen->no(VoiceNoteWork::SWITCH, $about) === null
            && $this->answer->no(AiKind::VoiceNoteSummary, $this->answer->vendor(AiKind::VoiceNoteSummary)) === null;
    }

    /**
     * The words a draft was made from, named and not repeated. It stands in the draft, because a line may hold words of a source it does
     * not name.
     *
     * @param  list<Source>  $sources
     * @return list<string>
     */
    public static function given(array $sources): array
    {
        return array_values(array_map(self::name(...), array_filter($sources, static fn (array $source): bool => $source['raw'] !== '')));
    }

    /**
     * What a draft was made from and the patient has taken back since: the recording was deleted or made anew, an answer was emptied.
     * A switch takes nothing back.
     *
     * @return list<string> names as in given()
     */
    public function takenBack(AiDraft $draft, string $bookingId): array
    {
        $form = $this->visits->form($bookingId);
        $there = array_map(static fn (string $question): string => self::name(['type' => 'form_field', 'id' => $form['formId'] ?? '', 'key' => $question]),
            array_keys(array_filter($form['answers'] ?? [], static fn (string $answer): bool => $answer !== '')));
        $voice = $this->visits->voice($bookingId);
        if ($voice !== null) {
            $there[] = self::name(['type' => 'voice_note', 'id' => $voice['id'], 'key' => null]);
        }
        /** @var array{given?: list<string>} $content */
        $content = json_decode($draft->content_enc ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_diff($content['given'] ?? [], $there));
    }

    /** @param  array{type: string, id: string, key: string|null, ...}  $source */
    public static function name(array $source): string
    {
        return "{$source['type']}|{$source['id']}|{$source['key']}";
    }

    /**
     * What the patient chose and wrote, whatever the language of the page: another hash is another form.
     *
     * @param  list<Source>  $sources
     */
    public static function hash(array $sources): string
    {
        return hash('sha256', json_encode(array_map(static fn (array $one): array => [$one['type'], $one['id'], $one['key'], $one['raw']], $sources), JSON_THROW_ON_ERROR), binary: true);
    }

    /**
     * The lines about this very recording. One that was recorded anew has none yet.
     *
     * @return list<array{text: string, startMs: int, sure: int, isPractice: bool}>
     */
    public function summary(string $consultId, string $voiceNoteId): array
    {
        $draft = AiDraft::query()->with(['items' => fn ($items) => $items->orderBy('sort'), 'job.vendor'])->where('consult_id', $consultId)
            ->where('kind', VoiceNoteWork::DRAFT)->where('status', 'ready')->first();
        $lines = [];
        foreach ($draft->items ?? [] as $item) {
            if ($item->source_id === $voiceNoteId) {
                $lines[] = ['text' => $item->text_enc, 'startMs' => (int) ($item->structured_enc['start_ms'] ?? 0), 'sure' => $item->confidence_bp,
                    'isPractice' => $draft?->job?->vendor?->kind === 'fake'];
            }
        }

        return $lines;
    }

    /** @return Source */
    private static function source(string $type, string $id, ?string $key, string $label, string $text, string $raw): array
    {
        return ['type' => $type, 'id' => $id, 'key' => $key, 'label' => mb_substr($label, 0, self::LONGEST_LABEL), 'text' => mb_substr($text, 0, self::LONGEST_TEXT), 'raw' => $raw];
    }
}
