<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Retention;

use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionCount;
use App\Core\DataRights\Retention\RetentionRule;
use App\Core\DataRights\Retention\RetentionStage;
use App\Core\DataRights\Retention\RetentionSwept;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Ids\SystemActor;
use App\Core\People\Contracts\HeldPeople;
use App\Models\User;
use App\Modules\Foundation\Actions\EraseFormerLogin;
use App\Modules\Foundation\Support\SecondStepLock;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Logins of staff and of partners (plan-WP-25 decision 12). Their years begin when the last role, or the last place at a partner, ended. The row
 * of the login stays, emptied, because records name it. A doctor has another rule: who signed a paper must be known for longer.
 */
final readonly class FormerLogins implements RetentionRule
{
    public const string KEY = 'foundation.former_logins';

    public const string SETTING = 'retention.operations.years';

    public function __construct(private HeldPeople $held, private SecondStepLock $lock, private EraseFormerLogin $erase) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function setting(): string
    {
        return self::SETTING;
    }

    public function stage(): RetentionStage
    {
        return RetentionStage::Login;
    }

    public function isBraked(): bool
    {
        return true;
    }

    public function count(RetentionTerm $term): RetentionCount
    {
        $row = $this->due($term)->selectRaw("count(*) AS past, count(*) FILTER (WHERE {$this->isHeld()}) AS held")->first();
        $held = (int) data_get($row, 'held');

        return new RetentionCount((int) data_get($row, 'past') - $held, $held, self::logins()->count());
    }

    /** One transaction for each: one that cannot go yet does not keep the others. */
    public function sweep(RetentionTerm $term, ErasureRun $run, ?string $after, int $limit): RetentionSwept
    {
        $logins = $this->due($term)->whereRaw("NOT {$this->isHeld()}")->when($after !== null, static fn (Builder $rest) => $rest->where('old.id', '>', $after))
            ->orderBy('old.id')->limit($limit)->pluck('old.id')->map(strval(...))->all();
        $gone = 0;
        foreach ($logins as $userId) {
            try {
                $gone += DB::transaction(fn (): int => $this->end($userId, $term, $run), 2);
            } catch (Throwable $failed) {
                report($failed);
            }
        }

        return new RetentionSwept($gone, 0, $logins === [] ? null : $logins[array_key_last($logins)]);
    }

    public function finish(RetentionTerm $term): void {}

    /** People before logins, as everywhere. Then everything is asked once more. */
    private function end(string $userId, RetentionTerm $term, ErasureRun $run): int
    {
        $this->held->lock([], [$userId]);
        $this->lock->lockUser($userId);
        if ($this->due($term)->where('old.id', $userId)->whereRaw("NOT {$this->isHeld()}")->doesntExist()) {
            return 0;
        }
        $this->erase->handle(User::query()->findOrFail($userId), $run);

        return 1;
    }

    private function due(RetentionTerm $term): Builder
    {
        $before = $term->beforeSql();

        return self::logins()->where('old.created_at', '<', $before)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM user_roles role WHERE role.user_id = old.id AND (role.revoked_at IS NULL OR role.revoked_at >= ?))', [$before])
            ->whereRaw('NOT EXISTS (SELECT 1 FROM partner_users place WHERE place.user_id = old.id AND (place.revoked_at IS NULL OR place.revoked_at >= ?))', [$before]);
    }

    /** @return literal-string */
    private function isHeld(): string
    {
        return $this->held->sql('NULL::uuid', 'old.id');
    }

    /** The system's own login has no role and writes every night. */
    private static function logins(): Builder
    {
        return DB::table('users as old')->whereRaw("old.account_kind IN ('staff', 'partner') AND old.status <> 'erased'")->where('old.id', '<>', SystemActor::ID);
    }
}
