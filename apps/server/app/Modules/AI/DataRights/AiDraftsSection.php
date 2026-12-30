<?php

declare(strict_types=1);

namespace App\Modules\AI\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\AI\Models\AiDraft;
use App\Modules\AI\Support\Drafts;

/**
 * `ai.drafts`: what the AI wrote for a doctor about this person (plan-WP-20, "Person data map"). It was only ever a help: the record the
 * doctor signed is in the copy of the data, this is not. At a deletion all its words go at once; the empty row stays, because a signed
 * record may point at it. A legal hold stops the whole deletion before it comes here (DeletionChecks).
 */
final class AiDraftsSection implements PersonDataSection
{
    public const string KEY = 'ai.drafts';

    public function __construct(private readonly Drafts $drafts) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['ai_drafts'];
    }

    /** Nothing: see the export field of the map. */
    public function export(string $personId, ExportBundle $bundle): void {}

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $ids = AiDraft::query()->where('person_id', $personId)->orderBy('id')->lockForUpdate()->pluck('id')->all();

        return (new ErasureReport)->anonymised('ai_drafts', $this->drafts->deleteWords($ids), ['content_enc']);
    }
}
