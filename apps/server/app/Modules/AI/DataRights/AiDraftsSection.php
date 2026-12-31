<?php

declare(strict_types=1);

namespace App\Modules\AI\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Support\Drafts;
use App\Modules\AI\Support\TalkText;

/**
 * `ai.drafts`: what the AI wrote for a doctor about this person (plan-WP-20, "Person data map"). It was only ever a help: the record the
 * doctor signed is in the copy of the data, this is not. At a deletion the text of the calls and all its words go at once; the empty row stays, because a signed
 * record may point at it. A legal hold stops the whole deletion before it comes here (DeletionChecks).
 */
final class AiDraftsSection implements PersonDataSection
{
    public const string KEY = 'ai.drafts';

    public function __construct(private readonly Drafts $drafts, private readonly TalkText $text) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['ai_drafts', 'transcript_segments'];
    }

    /** Only that such notes exist and for how many consults: what they say was never checked by a doctor. */
    public function export(string $personId, ExportBundle $bundle): void
    {
        $consults = AiDraft::query()->where('person_id', $personId)->whereNotNull('consult_id')->whereNotNull('content_enc')->distinct()->count('consult_id');
        if ($consults > 0) {
            $bundle->put(self::KEY, (new SectionPart)->line('ai_notes', (string) $consults)->toArray());
        }
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $ids = AiDraft::query()->where('person_id', $personId)->orderBy('id')->lockForUpdate()->pluck('id')->all();

        return (new ErasureReport)->anonymised('ai_drafts', $this->drafts->deleteWords($ids), ['content_enc'])->deleted('transcript_segments', $this->text->forgetPerson($personId));
    }
}
