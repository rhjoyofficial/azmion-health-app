<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Middleware;

use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Vault\Support\VaultAccess;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultPages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the routes of one paper: a link or a button of an old page, on a paper that is gone meanwhile, leads to the list of the papers
 * with one sentence instead of a bare 404. Stands behind `person:vault_all`, so somebody else's records keep their 404. A deleted
 * paper, one hidden from this reader, a stranger's and an id nobody has look the same. A reader who can open the paper but may not
 * change it keeps the 404: the sentence would not be true, the paper stands in that list. An address that is typed keeps its 404, and so does a page that asks for fresh links: that page says itself
 * that the paper is no longer open.
 */
final class BackToRecords
{
    public function __construct(private readonly VaultAccess $access) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $answer = $next($request);
        if ($answer->getStatusCode() !== 404 || $request->header('X-Inertia') === null || $request->header('X-Inertia-Partial-Component') !== null) {
            return $answer;
        }

        $personId = BindPerson::person($request)->id;
        if ($this->access->items(VaultPages::user($request), $personId)->whereKey((string) $request->route('item'))->exists()) {
            return $answer;
        }

        return redirect(VaultAddress::of($personId), 303)->withErrors(['form' => Words::get('vault_errors.paper_gone')]);
    }
}
