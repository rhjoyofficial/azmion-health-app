<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The person the patient website shows as picked (plan-WP-08 decision 2): for the picker of the home page and the
 * acting-for bar only. It gives no access: every page and every save asks PersonAccess about the person of its own URL.
 * Accounts binds it; unbound, nobody is picked and there is no picker (R9: Core and Foundation use no Accounts class).
 */
interface PickedPerson
{
    /**
     * The shared prop `pickedPerson`, checked again at every request; null on every other surface, for a guest, and while
     * the viewer is in their own account. `backUrl` is a POST that ends the pick. `mayReadVault` is for the menu: the entry
     * "Health records" is not shown where that person's vault would answer 404.
     *
     * @return array{personId: string, name: string, backUrl: string|null, mayReadVault: bool}|null
     */
    public function for(Request $request): ?array;

    /** Whose page it is: the picked person, else the own one. Null for a login without a person of its own. */
    public function currentId(Request $request, User $viewer): ?string;

    /**
     * The `HomePicker` of types/auth-pages.d.ts: the viewer, the dependants they manage and the people they care for.
     *
     * @return array{people: list<array<string, mixed>>, currentId: string, addUrl: string|null}|null
     */
    public function picker(Request $request, User $viewer): ?array;
}
