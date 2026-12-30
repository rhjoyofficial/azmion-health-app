<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Chat;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** A person writes to support (plan-WP-15 decisions 21 and 22). After "closed" the next message opens a new conversation. */
final class WriteMessage
{
    public function __construct(private readonly OpenThread $threads) {}

    /** @return bool a danger word was in it: the page shows the red block in the same answer. It never says that somebody was alarmed. */
    public function handle(User $writer, string $body): bool
    {
        return DB::transaction(function () use ($writer, $body): bool {
            [$thread] = $this->threads->lock($writer, 'chat');
            $this->threads->write($thread, $writer, $body);

            return array_key_exists('urgent_at', $thread->getChanges());
        }, 3);
    }
}
