<?php

declare(strict_types=1);

namespace App\Modules\AI\Support;

use App\Modules\AI\Contracts\AiAbout;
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

    public function __construct(private readonly VisitFacts $visits, private readonly ConsultFacts $consults) {}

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
     * Every question of the form, also those left open, and what the summary of the recording says. An empty list: the patient wrote and
     * said nothing.
     *
     * @return list<Source>
     */
    public function sources(string $bookingId, string $consultId, string $language): array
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
        $said = $voice === null ? '' : implode("\n", array_column($this->summary($consultId, $voice['id']), 'text'));
        if ($voice !== null && $said !== '') {
            $sources[] = self::source('voice_note', $voice['id'], null, $language === 'bn' ? 'রেকর্ডিং' : 'Recording', $said, $said);
        }
        $sources = array_slice($sources, -self::MOST_SOURCES);

        return array_filter($sources, static fn (array $source): bool => $source['text'] !== '') === [] ? [] : $sources;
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
