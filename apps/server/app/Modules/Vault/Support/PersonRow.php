<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Modules\Accounts\Support\PersonAccess;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The first lock of every Action that writes a row of a person (plan-WP-18 decision 28). The order of the module is: the
 * person, the upload session, items in id order, alerts, files. The rows of a family or a login are never taken inside a
 * vault transaction: Accounts takes family, person, login, so a cycle would be possible.
 */
final class PersonRow
{
    public function __construct(private readonly PersonAccess $access) {}

    /**
     * Holds the person row until the transaction ends and forgets who was allowed before, so the caller asks VaultAccess
     * again: the person may have been erased, removed or switched off meanwhile. A write, not a FOR UPDATE: only then
     * does a second transaction above READ COMMITTED run again with fresh eyes. It names no key column, so it does not
     * block a foreign key check against the person (CLAUDE.md, 19 Dec).
     */
    public function lock(string $personId): void
    {
        if (DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]) === 0) {
            throw new NotFoundHttpException;
        }
        $this->access->forget();
    }
}
