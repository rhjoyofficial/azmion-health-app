<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Brief;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Jobs\PrepareVisitJob;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\Tries;
use App\Modules\AI\Support\VisitReader;
use App\Modules\AI\Work\BriefWork;
use App\Modules\Booking\Contracts\VisitBrief;
use App\Modules\Booking\Support\VisitFacts;

/**
 * The part of the AI on the doctor's page of a booking (plan-WP-20 decision 12, DC-05). Everything is asked again at each opening: the yes
 * of the person, whose brief it is, and for each line whether its source may still be read. When something is out of date it says so and
 * asks for a new one. The form below it is whole without any of this.
 *
 * @phpstan-import-type Source from VisitReader
 */
final class ShowBrief implements VisitBrief
{
    public const string PERMISSION = 'ai.consult_aids.read';

    public function __construct(
        private readonly VisitReader $reader,
        private readonly VisitFacts $visits,
        private readonly MayListen $listen,
        private readonly MayAnswer $answer,
        private readonly PrepareVisit $prepare,
        private readonly Tries $tries,
        private readonly SettingsService $settings,
    ) {}

    public function forDoctor(User $doctor, string $bookingId): ?array
    {
        $about = $doctor->can(self::PERMISSION) ? $this->reader->about($bookingId) : null;
        if ($about?->consultId === null) {
            return null;
        }
        $voice = $this->visits->voice($bookingId);
        $maySumUp = $voice !== null && $this->reader->maySumUp($about);
        $summary = $maySumUp ? $this->reader->summary($about->consultId, $voice['id']) : [];
        $said = array_map(fn (array $line): array => ['section' => 'summary', 'text' => $line['text'], 'sure' => $this->sure($line['sure']),
            'sources' => [['type' => 'voice_note', 'question' => null]]], $summary);
        $isPractice = $summary[0]['isPractice'] ?? false;

        $no = $this->listen->no(BriefWork::SWITCH, $about) ?? $this->answer->no(AiKind::PreVisitBrief, $this->answer->vendor(AiKind::PreVisitBrief));
        if ($no !== null) {
            // The summary has a switch of its own and may stand alone.
            return $this->page($no->code === MayListen::PERSON_SAID_NO ? 'off' : 'unavailable', isPractice: $isPractice, voice: $said);
        }
        $sources = $this->reader->sources($bookingId, $about, 'en');
        if ($sources === [] && ! $maySumUp) {
            return $this->page($voice === null ? 'nothing' : 'unavailable');
        }
        $draft = AiDraft::query()->with(['items' => fn ($items) => $items->orderBy('sort'), 'job.vendor'])->where('consult_id', $about->consultId)
            ->where('kind', BriefWork::DRAFT)->where('status', 'ready')->where('for_doctor_id', $about->doctorId)->first();
        if ($draft !== null && $this->reader->takenBack($draft, $bookingId) !== []) {
            // It is about to be deleted. The AI saw all its sources at once, so any line may hold what was taken back.
            $draft = null;
        }
        $isChanged = $draft !== null && $draft->input_hash !== VisitReader::hash($sources);
        $lines = $draft === null ? [] : $this->lines($draft, $sources);
        $isNeeded = ($draft === null || $isChanged) && $this->prepare->isNear($bookingId);
        // Without a form the brief waits for the summary.
        $isUnderWay = $isNeeded && ($sources === [] && $voice !== null
            ? $this->isAsked($bookingId, $about->consultId, AiKind::VoiceNoteSummary, $voice['id'])
            : $this->isAsked($bookingId, $about->consultId, AiKind::PreVisitBrief, $about->consultId));

        return $this->page(match (true) {
            $draft !== null => 'ready',
            $isUnderWay => 'making',
            $isNeeded => 'unavailable',
            default => 'later',
        }, $isChanged, $draft?->job?->vendor?->kind === 'fake' || $isPractice, $lines, $said);
    }

    /** Is one under way, or is one asked for now? */
    private function isAsked(string $bookingId, string $consultId, AiKind $kind, string $subjectId): bool
    {
        if ($this->tries->isOpen($kind, $consultId, $subjectId)) {
            return true;
        }
        $may = $this->tries->mayAsk($kind, $consultId, $subjectId);
        if ($may) {
            PrepareVisitJob::dispatch($bookingId);
        }

        return $may;
    }

    /**
     * A line is shown while everything it names may still be read. One that names nothing is never shown: nobody could check it.
     *
     * @param  list<Source>  $sources
     * @return list<array<string, mixed>>
     */
    private function lines(AiDraft $draft, array $sources): array
    {
        $there = [];
        foreach ($sources as $source) {
            $there[VisitReader::name($source)] = ['type' => $source['type'], 'question' => $source['key']];
        }
        $lines = [];
        foreach ($draft->items as $item) {
            /** @var list<array{type: string, id: string, key: string|null}> $named */
            $named = $item->structured_enc['sources'] ?? [];
            $still = array_map(static fn (array $one): ?array => $there[VisitReader::name($one)] ?? null, $named);
            if ($still !== [] && ! in_array(null, $still, true)) {
                $lines[] = $this->line($item, $still);
            }
        }

        return $lines;
    }

    /**
     * @param  list<array{type: string, question: string|null}|null>  $sources
     * @return array<string, mixed>
     */
    private function line(AiDraftItem $item, array $sources): array
    {
        return ['section' => $item->section, 'text' => $item->text_enc, 'sure' => $this->sure($item->confidence_bp), 'sources' => $sources];
    }

    /** A word, never a number: nobody can read "73 %" as anything but a promise (decision 17). */
    private function sure(int $basisPoints): string
    {
        $bands = $this->settings->json('ai.confidence_bands');

        return match (true) {
            $basisPoints >= $bands['high'] => 'high',
            $basisPoints >= $bands['medium'] => 'medium',
            default => 'low',
        };
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $voice
     * @return array<string, mixed> VisitAi
     */
    private function page(string $state, bool $isChanged = false, bool $isPractice = false, array $lines = [], array $voice = []): array
    {
        return ['state' => $state, 'changed' => $isChanged, 'practice' => $isPractice, 'lines' => $lines, 'voice' => $voice,
            'minutesBefore' => $state === 'later' ? $this->settings->int('ai.brief_minutes_before') : null];
    }
}
