<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Chat;

use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Models\CallMessage;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\BesideTheCall;
use App\Modules\Calls\Support\CallProblem;
use Illuminate\Support\Collection;

/** The lines of a consult, the oldest first, 50 at a time (plan-WP-16 decision 19). Papers lie in the same table and are not lines. */
final class ReadMessages
{
    public const int PAGE = 50;

    public function __construct(private readonly BesideTheCall $beside) {}

    /**
     * @param  string|null  $after  the last line somebody has: only what came behind it
     * @return array{0: Collection<int, CallMessage>, 1: bool} the lines, and whether more stand behind the last one
     *
     * @throws CallProblem
     */
    public function handle(Consult $consult, CallRole $role, ?string $after = null): array
    {
        if (! $this->beside->mayRead($consult, $role)) {
            return [new Collection, false];
        }
        $lines = CallMessage::query()->where('consult_id', $consult->id)->whereNotNull('body_enc');
        if ($after !== null) {
            $last = CallMessage::query()->where('consult_id', $consult->id)->whereKey($after)->first(['id', 'sent_at']);
            if ($last === null) {
                // The same answer for a line of another consult and for one that does not exist.
                throw new CallProblem('message_unknown', 422, 'after');
            }
            $lines->where('sent_at', '>', $last->sent_at->format('Y-m-d H:i:s.uP'));
        }
        $found = $lines->orderBy('sent_at')->orderBy('id')->limit(self::PAGE + 1)->get()->toBase();

        return [$found->take(self::PAGE), $found->count() > self::PAGE];
    }
}
