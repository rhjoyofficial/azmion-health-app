<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Audit\AuditLogger;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Ids\SystemActor;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Actions\Support\SyncPatientSideRoles;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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

    /** The reason in the audit rows of what an erasure ends. */
    private const string ERASED = 'person_erased';

    public function __construct(
        private readonly Clock $clock,
        private readonly RevokeAccess $revoke,
        private readonly SyncPatientSideRoles $roles,
        private readonly AuditLogger $audit,
        private readonly DoctorShares $doctorShares,
    ) {}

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

        // One line for what the person shared in one go: the same doctor until the same moment.
        foreach (collect($this->doctorShares->live($personId))->groupBy(fn (DoctorShare $share): string => $share->doctorId.' '.$share->endsAt->getTimestampMs()) as $rows) {
            $papers = $rows->whereNotNull('itemId')->count();
            $wider = $rows->whereNull('itemId')->pluck('scope')->sort();
            $part->line('shared_with_doctors', $rows->first()?->doctorName, SectionPart::word('until'), SectionPart::day($rows->first()?->endsAt),
                ...($papers > 0 ? [SectionPart::word('papers'), (string) $papers] : []),
                ...$wider->map(fn (string $scope): array => SectionPart::word('scope.'.$scope))->values()->all());
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $system = User::query()->findOrFail(SystemActor::ID);
        $now = $this->clock->now();
        $links = CaregiverLink::query()->whereIn('status', ['invited', 'active'])
            ->where(fn (Builder $side) => $side->where('person_id', $personId)->when($ctx->userId !== null, fn (Builder $side) => $side->orWhere('caregiver_user_id', $ctx->userId)))
            ->orderBy('id')->lockForUpdate()->get();
        $caregivers = [];
        foreach ($links as $link) {
            $before = $link->status;
            $link->forceFill(['status' => 'revoked', 'revoked_at' => $now, 'ended_by' => $system->id, 'updated_at' => $now])->save();
            $this->audit->audit('caregiver_link.ended', $link, before: ['status' => $before], after: ['status' => 'revoked', 'ended_by' => $system->id], reason: self::ERASED);
            $caregivers[(string) $link->caregiver_user_id] = true;
        }
        // Every live grant of their record and every one they held on another: links, family shares and shares with a doctor.
        $grants = AccessGrant::query()->whereNull('revoked_at')
            ->where(fn (Builder $side) => $side->where('person_id', $personId)->when($ctx->userId !== null, fn (Builder $side) => $side->orWhere(fn (Builder $held) => $held->where('grantee_type', 'user')->where('grantee_id', $ctx->userId))))
            ->orderBy('id')->get();
        foreach ($grants as $grant) {
            $this->revoke->handle($system, $grant, self::ERASED);
        }
        // The caregiver role ends with the last person cared for; the logins are locked, in this order (DeletionLocks).
        ksort($caregivers);
        foreach (array_keys($caregivers) as $userId) {
            $this->roles->handle(User::query()->findOrFail($userId));
        }

        $kept = 'ended; the record of who could act or see, plan-WP-08 decisions 31 and 33';

        return (new ErasureReport)
            ->kept('caregiver_links', DB::table('caregiver_links')->where('person_id', $personId)->when($ctx->userId !== null, fn ($side) => $side->orWhere('caregiver_user_id', $ctx->userId))->count(), $kept)
            ->kept('access_grants', DB::table('access_grants')->where('person_id', $personId)->when($ctx->userId !== null, fn ($side) => $side->orWhere('grantee_id', $ctx->userId))->count(), $kept);
    }
}
