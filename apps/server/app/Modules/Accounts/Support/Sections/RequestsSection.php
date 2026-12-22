<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Models\DataRightsRequest;

/**
 * `accounts.requests` (plan-WP-08 decisions 30 and 31): the data-rights requests about the person, with what was asked
 * and what operations answered. Never who in operations worked on it.
 */
final class RequestsSection implements PersonDataSection
{
    public const string KEY = 'accounts.requests';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['data_rights_requests'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        foreach (DataRightsRequest::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get() as $request) {
            $part->line('request', '@type.'.$request->type, '@status.'.$request->status, SectionPart::day($request->created_at), $request->details_enc);
            $part->line('outcome', $request->outcome_enc);
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
