<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\Person;

/** The invitations that wait for an answer, the profile that is not complete, and the way to the family, on the home page (PA-15, WP-26). */
final readonly class AccountHome implements HomePart
{
    public function __construct(private PersonGuard $guard, private ComputeCompleteness $completeness, private ReceivedInvitations $invitations) {}

    public function for(HomeAsk $ask): array
    {
        return [
            self::WAITS => fn (): array => [...$this->invitations($ask), ...$this->profile($ask)],
            self::WAYS => static fn (): array => $ask->viewer->can(AccountPermissions::FAMILY) ? ['family' => '/app/family'] : [],
        ];
    }

    /**
     * They belong to the login and its number, whoever is picked. How many, never from whom or about whom: a wrong number must learn
     * nothing before it says yes (plan-WP-08 decision 14).
     *
     * @return list<HomeLine>
     */
    private function invitations(HomeAsk $ask): array
    {
        $waiting = $ask->viewer->can(AccountPermissions::PROFILE) ? $this->invitations->waiting($ask->viewer) : 0;

        return $waiting === 0 ? [] : [new HomeLine('invitation', '/app/invitations', count: $waiting)];
    }

    /** @return list<HomeLine> */
    private function profile(HomeAsk $ask): array
    {
        $url = $ask->viewer->can(AccountPermissions::PROFILE) ? $this->profileUrl($ask) : null;
        $person = $url === null ? null : Person::query()->find($ask->personId);
        if ($url === null || $person === null) {
            return [];
        }
        $pct = $this->completeness->handle($person)['pct'];

        return $pct >= 100 ? [] : [new HomeLine('profile', $url, count: $pct)];
    }

    /** Where this login may fill in the profile. A caregiver needs the right to act for the person as well. */
    private function profileUrl(HomeAsk $ask): ?string
    {
        $basis = $this->guard->basisOf($ask->viewer, $ask->personId, Scope::Profile);

        return match (true) {
            $basis === PersonBasis::Own => '/app/account',
            $basis === PersonBasis::FamilyManager,
            $basis === PersonBasis::Caregiver && $this->guard->basisOf($ask->viewer, $ask->personId, Scope::ActFor) === PersonBasis::Caregiver => "/app/people/{$ask->personId}",
            default => null,
        };
    }
}
