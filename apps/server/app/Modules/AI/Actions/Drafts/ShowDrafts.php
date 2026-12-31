<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Drafts;

use App\Core\Http\ETag;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Models\AiDraftItem;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Support\HowSure;
use App\Modules\AI\Support\MayAnswer;
use App\Modules\AI\Support\MayListen;
use App\Modules\AI\Support\TalkNow;
use App\Modules\AI\Support\TalkProgress;
use App\Modules\AI\Support\TalkText;
use App\Modules\AI\Support\VisitReader;
use App\Modules\AI\Work\ConsultDraftWork;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\Prescriptions\Reads\MedicinesNow;
use Illuminate\Support\Collection;

/**
 * The proposals of the AI beside the note and the prescription of one consult (plan-WP-20, routes of 20b), for its doctor alone. What is
 * said here is a proposal: nothing of it is in a note or a prescription before the doctor's own save. The page asks for it apart from
 * everything else, so without the AI the workspace is the same workspace.
 */
final readonly class ShowDrafts
{
    public const string PERMISSION = 'ai.consult_aids.read';

    public const string EDIT = 'ai.drafts.edit';

    private const int MS_PER_MINUTE = 60_000;

    public function __construct(
        private WorkAccess $access,
        private ConsultStates $consults,
        private VisitReader $reader,
        private MayListen $listen,
        private MayAnswer $answer,
        private TalkProgress $progress,
        private TalkText $text,
        private HowSure $sure,
        private MedicinesNow $medicines,
        private SettingsService $settings,
    ) {}

    /** @return array<string, mixed> WorkAi */
    public function handle(User $doctor, string $consultId): array
    {
        $consult = $this->access->record($doctor, $consultId);
        $page = $this->of($consult, in_array($consult->status, ConsultFacts::OVER, true));
        if (array_filter(array_column($page['drafts'], 'items')) !== []) {
            // Only an answer with words of the talk is an opening of the record: the page asks again while the AI writes.
            $this->consults->wasRead($consultId);
        }

        return $page;
    }

    /**
     * Without a door and without a line in the access log: whoever calls this has done both.
     *
     * @return array{state: string, drafts: array<string, array<string, mixed>>, ...<string, mixed>} WorkAi
     */
    public function of(ConsultState $consult, bool $isOver): array
    {
        $consultId = $consult->id;
        $drafts = AiDraft::query()->with(['items' => fn ($items) => $items->orderBy('sort'), 'job.vendor'])->where('consult_id', $consultId)
            ->whereIn('kind', array_map(ConsultDraftWork::draftKind(...), AiKind::drafts()))->whereIn('status', ['ready', 'accepted'])->orderBy('id')->get()->keyBy('kind');
        $jobs = AiJob::query()->where('consult_id', $consultId)->whereIn('kind', array_column(AiKind::drafts(), 'value'))->orderBy('id')->get(['id', 'kind', 'status', 'runs'])->groupBy('kind');
        $isHeard = ! $isOver && $drafts->isEmpty() ? $this->standing($consult) : 'ready';
        $lines = $this->lines($drafts);
        $shown = [];
        foreach (AiKind::drafts() as $kind) {
            $name = ConsultDraftWork::draftKind($kind);
            /** @var Collection<int, AiJob> $tasks */
            $tasks = $jobs->get($kind->value, new Collection);
            $draft = $drafts->get($name);
            $shown[$name] = [
                'id' => $draft?->id,
                'state' => $this->state($draft, $tasks->last(), $isHeard === 'ready' && ! $isOver),
                'againLeft' => $isOver ? 0 : max(0, $this->settings->int('ai.max_new_drafts') + 1 - max(1, $tasks->where('runs', '>', 0)->count())),
                'items' => $draft === null ? [] : array_map(static fn (AiDraftItem $item): array => $lines[$item->id], array_values($draft->items->all())),
            ];
        }
        $said = $drafts->map(static fn (AiDraft $draft): array => (array) json_decode((string) $draft->content_enc, true));
        $missing = (int) $said->max('missing_ms');

        return [
            'state' => $isHeard, 'practice' => $drafts->contains(static fn (AiDraft $draft): bool => $draft->job?->vendor?->kind === 'fake'), 'mayDecide' => ! $isOver,
            'missingMinutes' => $missing > 0 ? (int) ceil($missing / self::MS_PER_MINUTE) : null,
            'notHeard' => array_values($said->pluck('not_heard')->flatten()->filter()->unique()->all()),
            'drafts' => $shown,
            'urls' => ['transcript' => "/console/consults/{$consultId}/work/ai/transcript", 'recording' => "/console/consults/{$consultId}/recording"],
        ];
    }

    /** Why there is no draft at all; "ready": they are written, or will be. */
    private function standing(ConsultState $consult): string
    {
        $about = $this->reader->about($consult->bookingId);
        $no = $about === null ? null : $this->listen->no(ConsultDraftWork::SWITCH, $about) ?? $this->answer->no(AiKind::NoteDraft, $this->answer->vendor(AiKind::NoteDraft));
        if ($about === null || $no !== null) {
            return $no?->code === MayListen::PERSON_SAID_NO ? 'off' : 'unavailable';
        }
        $now = $this->progress->of($consult->id);

        return match (true) {
            $now->state !== TalkNow::HEARD => $now->state,
            ! $this->text->isThere($consult->id) => 'silent',
            default => 'ready',
        };
    }

    private function state(?AiDraft $draft, ?AiJob $last, bool $isExpected): string
    {
        return match (true) {
            in_array($last?->status, ['queued', 'running'], true) => 'writing',
            $draft !== null => 'ready',
            $last?->status === 'failed' => 'failed',
            $last !== null && $last->status !== 'succeeded' => 'unavailable',
            default => $isExpected ? 'writing' : 'none',
        };
    }

    /**
     * Every line of the drafts, each kind of thing read at once.
     *
     * @param  Collection<string, AiDraft>  $drafts
     * @return array<string, array<string, mixed>> WorkAiItem by its id
     */
    private function lines(Collection $drafts): array
    {
        /** @var Collection<int, AiDraftItem> $items */
        $items = $drafts->flatMap(static fn (AiDraft $draft): Collection => $draft->items);
        $said = TranscriptSegment::query()->whereKey($items->flatMap(static fn (AiDraftItem $item): array => $item->source_segment_ids)->unique()->values()->all())
            ->orderBy('start_ms')->get(['id', 'speaker_side', 'start_ms', 'text_enc']);
        $hits = $this->medicines->of(array_values(array_filter($items->map(static fn (AiDraftItem $item): ?string => $item->structured_enc['medicine']['medicine_id'] ?? null)->all())));
        $versions = ETag::ofMany('ai_draft_items', array_values($items->pluck('id')->all()));
        $sure = $this->sure->words($items->pluck('confidence_bp', 'id')->all());
        $lines = [];
        foreach ($items as $item) {
            $medicine = $item->structured_enc['medicine'] ?? null;
            $lines[$item->id] = [
                'id' => $item->id, 'version' => $versions[$item->id] ?? null, 'section' => $item->section, 'text' => $item->text_enc,
                'sure' => $sure[$item->id], 'flags' => $item->flags, 'decision' => $item->decision,
                'medicine' => $medicine === null ? null : [
                    'heardName' => $medicine['heard_name'], 'strength' => $medicine['strength'], 'dose' => $medicine['dose'], 'times' => $medicine['times'], 'days' => $medicine['days'],
                    'byDoctor' => $medicine['by_doctor'], 'unclear' => $medicine['unclear'], 'says' => $medicine['says'],
                    // What may not be written after a call can not be taken from here.
                    'hit' => in_array('not_allowed', $item->flags, true) ? null : ($hits[(string) $medicine['medicine_id']] ?? null),
                ],
                'lines' => array_values($said->whereIn('id', $item->source_segment_ids)
                    ->map(static fn (TranscriptSegment $one): array => ['speaker' => $one->speaker_side, 'atMs' => $one->start_ms, 'text' => $one->text_enc])->all()),
            ];
        }

        return $lines;
    }
}
