<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Models\User;

/**
 * How much work waits behind an item of the admin menu (plan-WP-23, risk 5: the menu shows the number that waits). A module answers
 * for its own items and registers with: $this->app->tag([MyWaitingWork::class], WaitingWork::TAG);
 *
 * It is asked on every admin page, so an answer is one small count with an index of its own.
 */
interface WaitingWork
{
    public const string TAG = 'core.ui.waiting_work';

    /** @return array<string, int> key of the item in admin-nav.ts => how many wait; nothing of an item this person does not see */
    public function waitingFor(User $staff): array;
}
