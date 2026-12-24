<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Sections;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use App\Modules\Accounts\Support\Erasure\FamilySuccessor;
use App\Modules\Accounts\Support\Erasure\HeldFamilies;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyNames;
use App\Modules\Accounts\Support\FamilyShares;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\RelationWord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * `accounts.family` (plan-WP-08 decisions 30 and 31): the families the person is in now, their own place in each, and
 * the other members by name and role (the relation only where the person wrote it: RelationWord), which is what the
 * family page shows them, and the invitations about the person. Never another member's birth date, phone, NID or health data; the last 3 digits of an invited number only
 * for a caregiver invitation and while it waits: the caregivers page shows them to every manager that long, and no page
 * shows the number a dependant's own account is offered to.
 */
final class FamilySection implements PersonDataSection
{
    public const string KEY = 'accounts.family';

    private const string ERASED = SentInvitations::PERSON_ERASED;

    public function __construct(
        private readonly Clock $clock,
        private readonly Families $families,
        private readonly FamilySuccessor $successors,
        private readonly HeldFamilies $held,
        private readonly LostRequests $requests,
        private readonly FamilyShares $shares,
        private readonly EndSentInvitations $invitations,
        private readonly AuditLogger $audit,
    ) {}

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
        $reader = Person::query()->findOrFail($personId)->user_id;
        $own = DB::table('family_members as m')->join('family_groups as g', 'g.id', '=', 'm.family_group_id')
            ->where('m.person_id', $personId)->whereNull('m.left_at')->orderBy('m.joined_at')->orderBy('m.id')
            ->get(['m.family_group_id', 'm.member_role', 'm.relationship', 'm.joined_at', 'g.name']);

        foreach ($own as $row) {
            $part->line('family_name', (string) $row->name, SectionPart::word('role.'.$row->member_role), $row->relationship === null ? null : SectionPart::word('relationship.'.$row->relationship),
                SectionPart::word('since'), SectionPart::day($row->joined_at));
            $others = DB::table('family_members as m')->join('persons as p', 'p.id', '=', 'm.person_id')
                ->where('m.family_group_id', $row->family_group_id)->whereNull('m.left_at')->where('m.person_id', '!=', $personId)
                ->whereNull('p.erased_at')->orderBy('p.display_name')->orderBy('p.id')
                ->selectRaw(...RelationWord::sql('m', 'p', $reader))->addSelect(['p.id', 'p.display_name', 'm.member_role'])->get();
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
        $person = Person::query()->findOrFail($personId);
        $user = $ctx->userId === null ? null : User::query()->findOrFail($ctx->userId);
        $rows = FamilyMember::query()->where('person_id', $personId)->whereNull('left_at')->orderBy('family_group_id')->get();
        foreach ($rows as $row) {
            $this->leave($row, $person, $user, $ctx);
        }

        $report = new ErasureReport;
        $report->kept('family_members', DB::table('family_members')->where('person_id', $personId)->count(), 'left; the record of who managed whom, plan-WP-08 decision 31');
        $this->rename($personId, FamilyNames::namesOf($person->display_name), $ctx);
        $report->anonymised('family_groups', DB::table('deletion_logs')->where('job_run_id', $ctx->run->jobRunId)->where('data_type', 'family_groups')->count(), ['name']);

        // Where they are invited (by login or by the number they have now) or are the person it is about; what they sent
        // holds another person's number, so it is only taken back.
        $report->deleted('account_invitations', ErasureLog::delete($ctx, 'account_invitations', <<<'SQL'
            DELETE FROM account_invitations WHERE person_id = ? OR accepted_user_id = ?
                OR phone_hash = (SELECT u.phone_hash FROM users u WHERE u.id = ?)
            RETURNING id
            SQL, [$personId, $ctx->userId, $ctx->userId]));
        if ($user !== null) {
            $this->invitations->endAll($user->id, self::ERASED);
            $report->kept('account_invitations', DB::table('account_invitations')->where('invited_by', $user->id)->count(), 'sent to another person, cancelled, plan-WP-08 decision 33 (R20)');
        }

        return $report;
    }

    /** The steps of LeaveFamily, after a hand-over when a holder leaves other adults behind. Nobody is told a name. */
    private function leave(FamilyMember $row, Person $person, ?User $user, ErasureContext $ctx): void
    {
        $groupId = (string) $row->family_group_id;
        $now = $this->clock->now();
        $adults = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->where('member_role', 'adult')->whereKeyNot($row->id)->exists();
        $held = $row->member_role === 'holder';
        if ($held && $adults) {
            $this->handOver($row, $person, $ctx);
        }
        $row->forceFill(['left_at' => $now, 'updated_at' => $now])->save();
        $this->audit->audit('family_member.left', $row, before: ['left_at' => null], after: ['left_at' => $now->toIso8601ZuluString('microsecond')], reason: self::ERASED);
        if ($user === null) {
            $this->families->syncRoles($groupId);

            return;
        }
        $this->families->syncRoles($groupId, $user);
        $this->requests->closeOf($user, $groupId);
        $this->shares->endInvitations($groupId, $user);
        if ($held) {
            $this->invitations->endFamilyAdults($groupId);
        }
    }

    /** As TransferHolder, and the family gets the default name of who holds it now (R20). */
    private function handOver(FamilyMember $old, Person $person, ErasureContext $ctx): void
    {
        $new = $this->successors->of((string) $old->family_group_id, $person->id)
            ?? throw new LogicException('nobody in this family can hold it: the erasure stops');
        $now = $this->clock->now();
        $old->forceFill(['member_role' => 'adult', 'can_manage_dependants' => true, 'updated_at' => $now])->save();
        $new->forceFill(['member_role' => 'holder', 'can_manage_dependants' => true, 'updated_at' => $now])->save();
        $group = FamilyGroup::query()->findOrFail($old->family_group_id);
        $holder = Person::query()->findOrFail($new->person_id);
        $login = User::query()->findOrFail($holder->user_id);
        $group->forceFill(['holder_member_id' => $new->id, 'name' => FamilyNames::madeUp($holder->display_name, (string) $login->locale), 'updated_at' => $now])->save();
        $this->audit->audit('family_group.holder_transferred', $group, before: ['holder_member_id' => $old->id], after: ['holder_member_id' => $new->id], reason: self::ERASED);
        ErasureLog::write($ctx, 'family_groups', [$group->id], 'anonymised');
        AccountNotices::sendAfterCommit($login, 'accounts.holder_transferred', ['family' => $group->refresh()->name]);
    }

    /**
     * The other families they were in: one that nobody is in any more and that they held last gets the plain name. The plain
     * or the holder's default name also goes to one whose name says theirs, and to one they once held whose name nobody
     * typed and that is not the present holder's: that may be a name they had before.
     *
     * @param  list<string>  $names
     */
    private function rename(string $personId, array $names, ErasureContext $ctx): void
    {
        $groups = FamilyGroup::query()->whereIn('id', FamilyMember::query()->select('family_group_id')->where('person_id', $personId))->orderBy('id')->get();
        $held = $this->held->of($personId);
        foreach ($groups as $group) {
            $last = FamilyMember::query()->findOrFail($group->holder_member_id);
            $dissolved = $last->left_at !== null;
            $holder = $dissolved ? null : Person::query()->findOrFail($last->person_id);
            $former = in_array($group->id, $held, true) && FamilyNames::holdsMadeUp($group->name, $holder?->display_name);
            if (! ($dissolved && $last->person_id === $personId) && ! $former && ! FamilyNames::mentions($group->name, $names)) {
                continue;
            }
            $name = $holder === null ? FamilyNames::plain() : FamilyNames::madeUp($holder->display_name, (string) User::query()->whereKey($holder->user_id)->value('locale'));
            if ($name !== $group->name) {
                $group->forceFill(['name' => $name, 'updated_at' => $this->clock->now()])->save();
                ErasureLog::write($ctx, 'family_groups', [$group->id], 'anonymised');
            }
        }
    }
}
