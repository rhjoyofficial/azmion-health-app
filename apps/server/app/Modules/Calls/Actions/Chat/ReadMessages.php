<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Chat;

use App\Models\User;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\CallReads;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The lines of a consult, the oldest first, 50 at a time (plan-WP-16 decision 19). Papers lie in the same table and are not lines. */
final class ReadMessages
{
    public const int PAGE = 50;

    public function __construct(private readonly BesideTheCall $beside, private readonly CallReads $reads) {}

    /**
     * @param  string|null  $after  the last line somebody has: only what came behind it
     * @return array{0: Collection<int, CallMessage>, 1: bool} the lines, and whether more stand behind the last one
     *
     * @throws CallProblem
     */
    public function handle(User $reader, Consult $consult, CallRole $role, ?string $after = null): array
    {
        if (! $this->beside->mayRead($consult, $role)) {
            return [new Collection, false];
        }
        // Before anything is looked at, and whatever the browser says it has already.
        $this->reads->log($reader, $consult, $role);
        $since = $this->beside->since($reader, $consult, $role);
        $seen = static fn (): Builder => CallMessage::query()->where('consult_id', $consult->id)->when($since !== null, static fn (Builder $all) => $all->where('sent_at', '>=', self::text($since)));
        $lines = $seen()->whereNotNull('body_enc');
        if ($after !== null) {
            $last = $seen()->whereKey($after)->first(['id', 'sent_at']);
            if ($last === null) {
                // The same answer for a line of another consult, for one a guest may not see and for one that does not exist.
                throw new CallProblem('message_unknown', 422, 'after');
            }
            // The order of the page itself: two lines of the same microsecond are told apart by their id.
            $lines->whereRaw('(sent_at, id) > (?::timestamptz, ?::uuid)', [self::text($last->sent_at), $last->id]);
        }
        $found = $lines->orderBy('sent_at')->orderBy('id')->limit(self::PAGE + 1)->get()->toBase();

        return [$found->take(self::PAGE), $found->count() > self::PAGE];
    }

    private static function text(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
