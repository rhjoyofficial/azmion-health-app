<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `accounts.caregivers` (plan-WP-08 decisions 30 and 31): who cares for the person or was given a share of their record,
 * with what they may do and from when to when. The other side by name only, never their phone, and by name only while the
 * link lives: the export shows no more about others than the caregivers page does. An ended link keeps its dates and the
 * scopes it had when it ended.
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
            // Live as the page reads it (CaregiverLinks::live), also between the last moment of a link and the job that says so.
            $end = $link->revoked_at ?? $link->valid_until;
            $lives = $link->status === 'active' && ($end === null || CarbonImmutable::parse((string) $end)->greaterThan($this->clock->now()));
            $scopes = DB::table('access_grants')->where('caregiver_link_id', $link->id)
                ->where(fn ($held) => $held->whereNull('revoked_at')->when(! $lives, fn ($grants) => $grants->orWhere('revoked_at', '>=', $end)))
                ->orderBy('scope')->distinct()->pluck('scope');
            $name = $lives ? (string) ($link->display_name ?? '') : null;
            $part->resource(array_filter([
                'resourceType' => 'RelatedPerson',
                'id' => (string) $link->id,
                'patient' => ['reference' => "Patient/{$personId}"],
                'name' => $name === null ? null : [['text' => $name]],
                'relationship' => [['text' => 'caregiver']],
                'active' => $lives,
            ], fn (mixed $value): bool => $value !== null));
            $part->line('caregiver', $name, SectionPart::word('link.'.($link->status === 'active' && ! $lives ? 'expired' : $link->status)), SectionPart::word('since'), SectionPart::day($link->accepted_at),
                $end === null ? null : SectionPart::word('until'), SectionPart::day($end),
                ...array_map(fn (mixed $scope): array => SectionPart::word('scope.'.$scope), $scopes->all()));
        }

        $shares = DB::table('access_grants as g')->leftJoin('persons as p', 'p.user_id', '=', 'g.grantee_id')
            ->where('g.person_id', $personId)->where('g.source', 'family_share')->where('g.grantee_type', 'user')->whereNull('g.revoked_at')
            ->where(fn ($live) => $live->whereNull('g.valid_until')->orWhere('g.valid_until', '>', $this->clock->now()))
            ->orderBy('p.display_name')->orderBy('g.scope')->get(['p.display_name', 'g.grantee_id', 'g.scope']);
        // By account, not by name: two people of one name were each given their own share (review RW8D1, L3).
        foreach ($shares->groupBy(fn (object $share): string => (string) $share->grantee_id) as $rows) {
            $part->line('shared_with', (string) $rows->first()?->display_name, ...array_map(fn (object $share): array => SectionPart::word('scope.'.$share->scope), $rows->all()));
        }

        // No doctor share is written out yet (the package that lets people give one does it): said, never left out in silence.
        $withDoctors = DB::table('access_grants')->where('person_id', $personId)->where('grantee_type', 'doctor')->whereNull('revoked_at')
            ->where(fn ($live) => $live->whereNull('valid_until')->orWhere('valid_until', '>', $this->clock->now()))->exists();
        $part->line('shared_with_doctors', $withDoctors ? SectionPart::word('not_in_copy') : null);

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
