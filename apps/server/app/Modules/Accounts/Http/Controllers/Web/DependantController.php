<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Family\RestoreDependant;
use App\Modules\Accounts\Http\Requests\DependantRequest;
use App\Modules\Accounts\Http\Requests\RemoveDependantRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\ConsentRows;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyLists;
use App\Modules\Accounts\Support\FamilySight;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The dependants of a family (plan-WP-08 decisions 11 and 13, PA-87): the add form with or without a group, add, remove. */
final class DependantController
{
    private const string FAMILY = '/app/family';

    public function __construct(private readonly ConsentRows $consent, private readonly SettingsService $settings, private readonly FamilySight $sight) {}

    public function create(Request $request, Families $families, FamilyLists $lists): Response|RedirectResponse
    {
        $user = AccountPages::user($request);
        $groupId = self::groupId($request);
        if ($groupId === null) {
            // The first-group form is for a viewer who holds none; with one, its own form is the right page.
            $held = $lists->heldGroup($user);

            return $held === null ? $this->form($request, null) : redirect()->to(self::FAMILY."/{$held->id}/dependants/new");
        }
        $families->manager($user, $groupId);

        return $this->form($request, FamilyGroup::query()->findOrFail($groupId));
    }

    public function store(DependantRequest $request, AddDependant $add): RedirectResponse
    {
        $add->handle(AccountPages::user($request), self::groupId($request), $request->fields(), $request->relationship(),
            $request->ticks(), $request->versions(), $request->declared(), ShownLocale::of($request), seenBy: $request->seenBy());

        return redirect()->to(self::FAMILY, 303);
    }

    public function destroy(RemoveDependantRequest $request, RemoveDependant $remove): RedirectResponse
    {
        $remove->handle(AccountPages::user($request), (string) self::groupId($request), strtolower((string) $request->route('dependant')), $request->reason());

        return redirect()->to(self::FAMILY, 303);
    }

    /** Decision 49: undo a removal, while the window is open. */
    public function restore(Request $request, RestoreDependant $restore): RedirectResponse
    {
        $restore->handle(AccountPages::user($request), (string) self::groupId($request), strtolower((string) $request->route('dependant')));

        return redirect()->to(self::FAMILY, 303);
    }

    private function form(Request $request, ?FamilyGroup $group): Response
    {
        return AccountPages::render('add-dependant', [
            'group' => $group === null ? null : ['groupId' => $group->id, 'name' => $group->name],
            'ownAccountAge' => $this->settings->int('accounts.own_account_age'),
            ...AccountPages::areaChoices(),
            'languages' => AccountPages::languages($request),
            'documents' => ConsentPages::documents($this->consent->current(...ConsentStatus::SIGN_UP_KEYS)),
            'declaration' => ConsentPages::documents($this->consent->current(AddDependant::DECLARATION))[0],
            'seenBy' => FamilySight::named($this->sight->others(AccountPages::user($request), $group?->id)),
            'actions' => [
                'submit' => $group === null ? self::FAMILY.'/dependants' : self::FAMILY."/{$group->id}/dependants",
                'back' => self::FAMILY,
            ],
        ]);
    }

    private static function groupId(Request $request): ?string
    {
        $id = $request->route('group');

        return is_string($id) ? strtolower($id) : null;
    }
}
