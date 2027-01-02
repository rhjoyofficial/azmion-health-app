<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Auth\Contracts\PickedPerson;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whose records the patient website shows as picked (plan-WP-08 decision 2, PA-17). The session keeps an id and nothing
 * else; each request asks for the basis again, with basis() and never allows(), so a read of the prop marks no request as
 * acting for somebody, and a caregiver whose link ended no longer sees the name on the next page.
 */
final class PersonPicker implements PickedPerson
{
    private const string SESSION_KEY = 'accounts.picked_person';

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly PeopleLists $people,
        private readonly ConsentStatus $consents,
    ) {}

    public function for(Request $request): ?array
    {
        $viewer = $request->user();
        if (! $viewer instanceof User || ! $request->is('app', 'app/*') || ! $request->hasSession()
            || Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE)) !== Surface::PatientWeb) {
            return null;
        }
        $id = $request->session()->get(self::SESSION_KEY);
        if (! is_string($id) || ! self::pickable($this->guard->basisOf($viewer, $id, Scope::Profile))) {
            return null;
        }
        $own = Person::query()->where('user_id', $viewer->id)->value('id');

        return [
            'personId' => $id,
            'name' => (string) Person::query()->whereKey($id)->value('display_name'),
            'backUrl' => $own === null ? null : self::pickUrl((string) $own),
            // The question `person:vault_all` asks at the door of the vault; PersonAccess has the facts from the line above.
            'mayReadVault' => $this->guard->basisOf($viewer, $id, Scope::VaultAll) !== null,
        ];
    }

    public function currentId(Request $request, User $viewer): ?string
    {
        $id = $this->for($request)['personId'] ?? Person::query()->where('user_id', $viewer->id)->value('id');

        return is_string($id) ? $id : null;
    }

    public function picker(Request $request, User $viewer): ?array
    {
        $rows = $this->people->pickable($viewer);
        $own = $rows[0] ?? null;
        if ($own === null || $own['kind'] !== 'self') {
            return null;
        }
        $currentId = $this->for($request)['personId'] ?? $own['personId'];
        $dependants = array_column(array_filter($rows, fn (array $row): bool => $row['kind'] === 'dependant'), 'personId');
        $due = array_flip($this->consents->dueAmong($dependants));

        return [
            'people' => array_map(fn (array $row): array => [
                ...$row,
                'consentNeeded' => isset($due[$row['personId']]),
                'consentUrl' => isset($due[$row['personId']]) ? "/app/people/{$row['personId']}/consents/renew" : null,
                'pickUrl' => self::pickUrl($row['personId']),
            ], $rows),
            'currentId' => $currentId,
            // The page is about the family of the viewer, so there is no way to it while somebody else is looked at, or without its right.
            'addUrl' => $currentId === $own['personId'] && $viewer->can(AccountPermissions::FAMILY) ? '/app/family' : null,
        ];
    }

    /** Keeps this person as the picked one; the own person ends the pick. Somebody who only shares with me is no pick. */
    public function pick(Request $request, Person $person, PersonBasis $basis): void
    {
        if ($basis === PersonBasis::Own) {
            $request->session()->forget(self::SESSION_KEY);

            return;
        }
        if (! self::pickable($basis)) {
            throw new NotFoundHttpException;
        }
        $request->session()->put(self::SESSION_KEY, $person->id);
    }

    private static function pickable(?PersonBasis $basis): bool
    {
        return in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver], true);
    }

    private static function pickUrl(string $personId): string
    {
        return "/app/people/{$personId}/pick";
    }
}
