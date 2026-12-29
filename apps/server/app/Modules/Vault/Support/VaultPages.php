<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Audit\AccessLogger;
use App\Models\User;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Inertia\Response;
use LogicException;

/**
 * The shared pieces of the vault pages: the page with encrypted history (it shows health records), what the reader may do
 * on it, and the access-log row of a read. The routes carry `person:vault_all`, so BindPerson knows the person and the basis.
 */
final class VaultPages
{
    /** @param array<string, mixed> $props */
    public static function patient(string $component, array $props): Response
    {
        return AuthPages::render("patient/vault/{$component}", $props);
    }

    /** @param array<string, mixed> $props */
    public static function console(string $component, array $props): Response
    {
        return AuthPages::render("console/{$component}", $props);
    }

    /**
     * The name in the bar "acting for": the person of the PAGE, never the one picked on the home page, so nobody saves a paper
     * for the wrong person. Null for the own records, and for an adult who only reads what was shared. Asks nothing again.
     */
    public static function barName(Request $request): ?string
    {
        return in_array(BindPerson::basis($request), [PersonBasis::FamilyManager, PersonBasis::Caregiver], true)
            ? BindPerson::person($request)->display_name
            : null;
    }

    /**
     * What this reader may do, for whoever builds the props: never a prop itself. A page gets an address where there is a
     * yes, and nothing where there is a no. Each Action asks for itself.
     *
     * @return array{upload: bool, change: bool, share: bool, original: bool, download: bool}
     */
    public static function rights(PersonBasis $basis): array
    {
        return [
            'upload' => VaultRight::Upload->isFor($basis),
            'change' => VaultRight::Change->isFor($basis),
            'share' => VaultRight::Share->isFor($basis),
            'original' => VaultRight::Original->isFor($basis),
            // Decision 14: whoever may add pages may save them; an adult with a family share reads in the page.
            'download' => VaultRight::Upload->isFor($basis),
        ];
    }

    /**
     * One access-log row for a read by somebody else than the person (decision 22): the item when one was opened, the
     * person row for a list or the timeline.
     */
    public static function logRead(Request $request, ?Model $subject = null): void
    {
        $basis = BindPerson::basis($request);
        if ($basis !== PersonBasis::Own) {
            $person = BindPerson::person($request);
            app(AccessLogger::class)->log($person->id, $subject ?? $person, PersonAccess::accessBasis($basis));
        }
    }

    public static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new LogicException('a vault page needs a signed-in user');
    }
}
