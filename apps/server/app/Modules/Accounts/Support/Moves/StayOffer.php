<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PeopleLists;
use Carbon\CarbonImmutable;

/**
 * The offer to a young person who has just taken over their record: stay in the family as an adult (plan-WP-08 decision 38).
 * It needs no invitation, for the family is the one they were in until that moment; it is open as long as an invitation is
 * valid (lead, 23 Dec 2026), once, and only while the family still has somebody who holds it. Who leaves later needs an
 * invitation like everybody else.
 */
final readonly class StayOffer
{
    private function __construct(public FamilyGroup $group, public Person $person, public ?string $relationship, public CarbonImmutable $until) {}

    public static function of(User $user): ?self
    {
        $person = Person::query()->open()->where('user_id', $user->id)->whereNotNull('own_account_moved_at')->first();
        if ($person?->own_account_moved_at === null) {
            return null;
        }
        $until = $person->own_account_moved_at->addDays(app(SettingsService::class)->int('accounts.invite_valid_days'));
        // Written out: the query builder drops the microseconds of a Carbon value, and the two times are equal to the last one.
        $moved = $person->own_account_moved_at->format('Y-m-d H:i:s.uP');
        $left = FamilyMember::query()->where('person_id', $person->id)->where('member_role', 'dependant')->where('left_at', $moved)->first();
        if ($left === null || $until->lessThanOrEqualTo(app(Clock::class)->now())) {
            return null;
        }
        $inGroup = fn () => FamilyMember::query()->where('family_group_id', $left->family_group_id);
        $wasAdult = $inGroup()->where('person_id', $person->id)->whereIn('member_role', ['holder', 'adult'])->exists();
        if ($wasAdult || ! $inGroup()->where('member_role', 'holder')->whereNull('left_at')->exists()) {
            return null;
        }

        return new self(FamilyGroup::query()->findOrFail($left->family_group_id), $person, $left->relationship, $until);
    }

    /** @return array{familyName: string, until: string, url: string} InvitationsPageProps.stay */
    public function forPage(): array
    {
        return ['familyName' => $this->group->name, 'until' => PeopleLists::iso($this->until), 'url' => '/app/family/stay'];
    }
}
