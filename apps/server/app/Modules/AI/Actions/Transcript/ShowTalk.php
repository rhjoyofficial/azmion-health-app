<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Transcript;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\AI\Enums\AiKind;
use App\Modules\AI\Models\AiJob;
use App\Modules\AI\Models\TranscriptSegment;
use App\Modules\AI\Support\TalkText;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\WorkAccess;

/** The text of the call for the doctor of the consult, line by line. Every page of it is an opening of the record. */
final readonly class ShowTalk
{
    private const int LINES = 100;

    public function __construct(private WorkAccess $access, private ConsultStates $consults) {}

    /** @return array{practice: bool, data: list<array<string, mixed>>, nextCursor: string|null} WorkTalk */
    public function handle(User $doctor, string $consultId, ListQuery $list): array
    {
        $this->access->record($doctor, $consultId);
        $talk = $this->of($consultId, $list);
        if ($talk['data'] !== []) {
            $this->consults->wasRead($consultId);
        }

        return $talk;
    }

    /**
     * Without a door and without a line in the access log: whoever calls this has done both.
     *
     * @return array{practice: bool, data: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function of(string $consultId, ListQuery $list): array
    {
        $page = $list->defaultLimit(self::LINES)->defaultSort('start_ms')
            ->cursor(TranscriptSegment::query()->where('consult_id', $consultId)->where('origin', TalkText::AFTER_CALL))
            ->through(static fn (TranscriptSegment $line): array => ['id' => $line->id, 'speaker' => $line->speaker_side, 'atMs' => $line->start_ms, 'text' => $line->text_enc]);
        $next = $page->meta['next_cursor'];

        return [
            'practice' => AiJob::query()->where('consult_id', $consultId)->where('kind', AiKind::Track->value)->where('status', 'succeeded')
                ->whereHas('vendor', fn ($vendor) => $vendor->where('kind', 'fake'))->exists(),
            'data' => $page->data, 'nextCursor' => is_string($next) ? $next : null,
        ];
    }
}
