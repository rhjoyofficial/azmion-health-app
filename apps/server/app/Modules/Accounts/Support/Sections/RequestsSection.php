<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;

/**
 * `accounts.requests` (plan-WP-08 decisions 30 and 31): the data-rights requests about the person: type, status and date.
 *
 * What the asker wrote and what operations answered go in only when the person asked for it themself (the login that
 * asked is the login of the exported person). For every other request, a dependant's above all, both texts stay out:
 * a dependant can have several managers, and one of them must not read what another wrote to operations. It does not
 * matter who takes the file, so the download needs no second check (security finding of 22 Dec; narrower than the
 * wording of decision 30). Never who in operations worked on it.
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
        $login = Person::query()->whereKey($personId)->value('user_id');
        foreach (DataRightsRequest::query()->where('person_id', $personId)->orderBy('created_at')->orderBy('id')->get() as $request) {
            $own = is_string($login) && $request->requested_by === $login;
            $part->line('request', SectionPart::word('type.'.$request->type), SectionPart::word('status.'.$request->status), SectionPart::day($request->created_at), $own ? $request->details_enc : null);
            $part->line('outcome', $own ? $request->outcome_enc : null);
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
