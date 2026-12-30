<?php

declare(strict_types=1);

namespace App\Modules\Support\Listeners;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Modules\Foundation\Events\AccountFrozenByOwner;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Support\OpenHours;
use Illuminate\Support\Facades\DB;

/** Somebody has frozen their own login and cannot sign in: the office sees it on its list (plan-WP-15 decision 23). The freeze stands whatever happens here. */
final class OpenTaskForLockedOut
{
    public function __construct(private readonly OpenSupportTask $tasks, private readonly OpenHours $hours) {}

    public function handle(AccountFrozenByOwner $event): void
    {
        BesideTheChange::write(fn (): string => $this->tasks->for(TaskKind::LockedOut, new MessageAbout('login', $event->userId),
            DB::table('persons')->where('user_id', $event->userId)->value('id'), $this->hours->nextStart(), userId: $event->userId, again: true));
    }
}
