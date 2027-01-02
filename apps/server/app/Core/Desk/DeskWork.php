<?php

declare(strict_types=1);

namespace App\Core\Desk;

use App\Models\User;
use Closure;

/**
 * What waits in one module, for the desk on the first page of the admin panel (plan-WP-24 decision 5). A module answers for its own work,
 * with the question of the page behind the line, and registers with: $this->app->tag([MyDeskWork::class], DeskWork::TAG);
 */
interface DeskWork
{
    public const string TAG = 'core.desk.work';

    /**
     * Only what this person may do something about. The words of a line are `staff_home.desk.<key>`. Each line is asked on its own, so one
     * that fails takes nothing with it.
     *
     * @return array<string, Closure(): ?DeskLine> key => the line, null when nothing waits
     */
    public function linesFor(User $staff): array;
}
