<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Architecture\JobStartsAliased as Another;

/**
 * Planted code for the rule "every queued class is scheduled or dispatched" (tests/Architecture/JobsAreStartedTest.php). Never run,
 * only read as text. The scan must name every class marked STARTED and none of those marked FORGOTTEN.
 */
final class JobStarts
{
    public function handle(object $bus): void
    {
        JobStartsPlain::dispatch(1)->afterCommit();
        DB::afterCommit(static fn () => JobStartsClosure::dispatchIf(true));
        dispatch(new JobStartsHelper);
        $bus->dispatch(new JobStartsBus);
        Bus::chain([new JobStartsChainOne, new JobStartsChainTwo])->dispatch();
        Queue::later(5, new JobStartsLater);
        Another::dispatchSync();
        JobStartsByItsDoor::queueFor([1]);

        // JobStartsComment::dispatch();
        $name = JobStartsNamed::class;
        $text = 'JobStartsText::dispatch()';
        $made = new JobStartsMade;
        JobStartsOtherDoor::label();
        JobStartsItself::label();
    }
}

final class JobStartsPlain implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsClosure implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsHelper implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsBus implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsChainOne implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsChainTwo implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsLater implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsAliased implements ShouldQueue // STARTED
{
    use Queueable;
}

final class JobStartsByItsDoor implements ShouldQueue // STARTED
{
    use Queueable;

    /** @param list<int> $ids */
    public static function queueFor(array $ids): void
    {
        DB::afterCommit(static fn () => self::dispatch($ids));
    }
}

final class JobStartsComment implements ShouldQueue // FORGOTTEN: a comment starts nothing
{
    use Queueable;
}

final class JobStartsNamed implements ShouldQueue // FORGOTTEN: only its name is used
{
    use Queueable;
}

final class JobStartsText implements ShouldQueue // FORGOTTEN: a text starts nothing
{
    use Queueable;
}

final class JobStartsMade implements ShouldQueue // FORGOTTEN: made, and never handed over
{
    use Queueable;
}

final class JobStartsOtherDoor implements ShouldQueue // FORGOTTEN: the method that dispatches is called by nobody
{
    use Queueable;

    public static function queueFor(int $id): void
    {
        self::dispatch($id);
    }

    public static function label(): string
    {
        return 'label';
    }
}

final class JobStartsItself implements ShouldQueue // FORGOTTEN: only its own run starts the next one
{
    use Queueable;

    public function handle(): void
    {
        self::dispatch();
    }

    public static function label(): string
    {
        return 'label';
    }
}
