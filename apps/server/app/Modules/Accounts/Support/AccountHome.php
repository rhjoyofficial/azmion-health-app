<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Ui\HomeAsk;
use App\Core\Ui\HomeLine;
use App\Core\Ui\HomePart;
use App\Modules\Accounts\Actions\Profile\ComputeCompleteness;
use App\Modules\Accounts\Models\Person;

/** The profile that is not complete, and the way to the family, on the home page (PA-15, FR-ACC-17, WP-26). */
final readonly class AccountHome implements HomePart
{
    public function __construct(private PersonGuard $guard, private ComputeCompleteness $completeness) {}

    public function for(HomeAsk $ask): array
    {
        return [
            self::WAITS => fn (): array => $this->waits($ask),
            self::WAYS => static fn (): array => $ask->viewer->can(AccountPermissions::FAMILY) ? ['family' => '/app/family'] : [],
        ];
    }

    /** @return list<HomeLine> */
    private function waits(HomeAsk $ask): array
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
