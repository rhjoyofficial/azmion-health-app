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
 * `accounts.family` (plan-WP-08 decisions 30 and 31): the families the person is in now, their own place in each, and
 * the other members by name, role and relationship, which is what the family page shows them, and the invitations about
 * the person. Never another member's birth date, phone, NID or health data; the last 3 digits of an invited number only
 * for a caregiver invitation and while it waits: the caregivers page shows them to every manager that long, and no page
 * shows the number a dependant's own account is offered to.
 */
final class FamilySection implements PersonDataSection
{
    public const string KEY = 'accounts.family';

    public function __construct(private readonly Clock $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['family_groups', 'family_members', 'account_invitations'];
    }

    public function export(string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $own = DB::table('family_members as m')->join('family_groups as g', 'g.id', '=', 'm.family_group_id')
            ->where('m.person_id', $personId)->whereNull('m.left_at')->orderBy('m.joined_at')->orderBy('m.id')
            ->get(['m.family_group_id', 'm.member_role', 'm.relationship', 'm.joined_at', 'g.name']);

        foreach ($own as $row) {
            $part->line('family_name', (string) $row->name, SectionPart::word('role.'.$row->member_role), $row->relationship === null ? null : SectionPart::word('relationship.'.$row->relationship),
                SectionPart::word('since'), SectionPart::day($row->joined_at));
            $others = DB::table('family_members as m')->join('persons as p', 'p.id', '=', 'm.person_id')
                ->where('m.family_group_id', $row->family_group_id)->whereNull('m.left_at')->where('m.person_id', '!=', $personId)
                ->whereNull('p.erased_at')->orderBy('p.display_name')->orderBy('p.id')
                ->get(['p.id', 'p.display_name', 'm.member_role', 'm.relationship']);
            foreach ($others as $other) {
                $part->resource([
                    'resourceType' => 'RelatedPerson',
                    'id' => (string) $other->id,
                    'patient' => ['reference' => "Patient/{$personId}"],
                    'name' => [['text' => (string) $other->display_name]],
                    'relationship' => [['text' => 'family: '.$other->member_role.($other->relationship === null ? '' : ', '.$other->relationship)]],
                ]);
                $part->line('member', (string) $other->display_name, SectionPart::word('role.'.$other->member_role), $other->relationship === null ? null : SectionPart::word('relationship.'.$other->relationship));
            }
        }

        // Invitations about the person (to care for them, to join their family, to open their own account): what was
        // asked and how it ended.
        $invitations = DB::table('account_invitations')->where('person_id', $personId)->orderBy('created_at')->orderBy('id')
            ->get(['kind', 'status', 'phone_last3', 'expires_at', 'created_at']);
        foreach ($invitations as $invitation) {
            $waits = $invitation->kind === 'caregiver' && $invitation->status === 'pending' && CarbonImmutable::parse((string) $invitation->expires_at)->greaterThan($this->clock->now());
            $part->line('invitation', SectionPart::word('kind.'.$invitation->kind), SectionPart::word('invite.'.$invitation->status), $waits ? SectionPart::word('number_ending') : null, $waits ? (string) $invitation->phone_last3 : null,
                SectionPart::day($invitation->created_at));
        }

        $bundle->put(self::KEY, $part->toArray());
    }

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        throw SectionPart::notBuilt(self::KEY);
    }
}
