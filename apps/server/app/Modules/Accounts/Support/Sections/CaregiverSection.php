<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * `accounts.caregivers` (plan-WP-08 decisions 30 and 31): who cares for the person or was given a share of their record,
 * with what they may do and from when to when. The other side by name only, never their phone.
 */
final class CaregiverSection implements PersonDataSection
{
    public const string KEY = 'accounts.caregivers';

    public function __construct(private readonly Clock $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['caregiver_links', 'access_grants'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $links = DB::table('caregiver_links as l')->leftJoin('persons as p', 'p.user_id', '=', 'l.caregiver_user_id')
            ->where('l.person_id', $personId)->whereIn('l.status', ['active', 'revoked', 'expired'])->orderBy('l.created_at')->orderBy('l.id')
            ->get(['l.id', 'l.status', 'l.accepted_at', 'l.valid_until', 'l.revoked_at', 'p.display_name']);
        foreach ($links as $link) {
            $scopes = DB::table('access_grants')->where('caregiver_link_id', $link->id)->whereNull('revoked_at')->orderBy('scope')->distinct()->pluck('scope');
            $name = (string) ($link->display_name ?? '');
            $part->resource([
                'resourceType' => 'RelatedPerson',
                'id' => (string) $link->id,
                'patient' => ['reference' => "Patient/{$personId}"],
                'name' => [['text' => $name]],
                'relationship' => [['text' => 'caregiver']],
                'active' => $link->status === 'active',
            ]);
            $part->line('caregiver', $name, '@link.'.$link->status, '@since', SectionPart::day($link->accepted_at),
                $link->valid_until === null && $link->revoked_at === null ? null : '@until', SectionPart::day($link->revoked_at ?? $link->valid_until),
                ...array_map(fn (mixed $scope): string => '@scope.'.$scope, $scopes->all()));
        }

        $shares = DB::table('access_grants as g')->leftJoin('persons as p', 'p.user_id', '=', 'g.grantee_id')
            ->where('g.person_id', $personId)->where('g.source', 'family_share')->where('g.grantee_type', 'user')->whereNull('g.revoked_at')
            ->where(fn ($live) => $live->whereNull('g.valid_until')->orWhere('g.valid_until', '>', $this->clock->now()))
            ->orderBy('p.display_name')->orderBy('g.scope')->get(['p.display_name', 'g.scope', 'g.valid_from', 'g.valid_until']);
        foreach ($shares->groupBy(fn (object $share): string => (string) $share->display_name) as $name => $rows) {
            $part->line('shared_with', (string) $name, ...array_map(fn (object $share): string => '@scope.'.$share->scope, $rows->all()));
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
